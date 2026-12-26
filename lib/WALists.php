<?php
namespace BigbangWA;

use WHMCS\Database\Capsule as DB;

class WALists {

    public static function all() {
        return DB::table('mod_bbwa_lists as l')
            ->leftJoin('mod_bbwa_list_numbers as n', 'n.list_id', '=', 'l.id')
            ->select('l.*', DB::raw('COUNT(n.id) as total'), DB::raw('SUM(n.excluded = 0) as active'), DB::raw('SUM(n.excluded = 1) as excluded'))
            ->groupBy('l.id')
            ->orderBy('l.id', 'desc')
            ->get()
            ->all();
    }

    public static function get($id) {
        $list = DB::table('mod_bbwa_lists')->where('id', $id)->first();
        if ($list) {
            $list->stats = json_decode($list->stats_json ?: '{}', true) ?: [];
            $list->total = DB::table('mod_bbwa_list_numbers')->where('list_id', $id)->count();
            $list->active = DB::table('mod_bbwa_list_numbers')->where('list_id', $id)->where('excluded', 0)->count();
        }
        return $list;
    }

    public static function createFromFile($tmpPath, $originalName, $tag, $adminId = 0) {
        $defaultCode = WAConfig::defaultCountryCode();
        $parsed = WAFilters::parseNumbersFile($tmpPath, $originalName, $defaultCode);
        if (empty($parsed['success'])) {
            return $parsed;
        }

        $tag = trim($tag) ?: pathinfo($originalName, PATHINFO_FILENAME);
        $id = DB::table('mod_bbwa_lists')->insertGetId([
            'tag' => mb_substr($tag, 0, 100),
            'source_file' => mb_substr($originalName, 0, 255),
            'stats_json' => json_encode($parsed['stats'] + ['invalid_samples' => $parsed['invalid_samples'], 'reason_counts' => $parsed['reason_counts'], 'rejected' => $parsed['rejected']], JSON_UNESCAPED_UNICODE),
            'created_by' => $adminId,
        ]);
        self::insertNumbers($id, $parsed['numbers'], null, $parsed['names'] ?? []);

        return ['success' => true, 'list_id' => $id, 'stats' => $parsed['stats'], 'invalid_samples' => $parsed['invalid_samples'], 'reason_counts' => $parsed['reason_counts'], 'rejected' => $parsed['rejected']];
    }

    public static function addNumbers($listId, array $rawNumbers, $adminNote = null) {
        $defaultCode = WAConfig::defaultCountryCode();
        $clean = [];
        $invalid = 0;
        $rejected = [];
        foreach ($rawNumbers as $raw) {
            if (trim((string) $raw) === '') {
                continue;
            }
            [$phone, $reason] = WAFilters::cleanUploadedNumberWithReason($raw, $defaultCode);
            if ($phone === null) {
                $invalid++;
                $rejected[] = [$raw, $reason];
            } else {
                $clean[$phone] = true;
            }
        }
        $added = self::insertNumbers($listId, array_map('strval', array_keys($clean)), $adminNote);
        if ($rejected) {
            $list = DB::table('mod_bbwa_lists')->where('id', $listId)->first();
            $stats = json_decode($list->stats_json ?: '{}', true) ?: [];
            $stats['rejected'] = array_slice(array_merge($stats['rejected'] ?? [], array_map(fn($r) => [mb_substr((string) $r[0], 0, 60), $r[1] . ' (manual add)'], $rejected)), -5000);
            foreach ($rejected as $r) {
                $stats['reason_counts'][$r[1]] = ($stats['reason_counts'][$r[1]] ?? 0) + 1;
            }
            DB::table('mod_bbwa_lists')->where('id', $listId)->update(['stats_json' => json_encode($stats, JSON_UNESCAPED_UNICODE)]);
        }
        return ['added' => $added, 'duplicates' => count($clean) - $added, 'invalid' => $invalid, 'rejected' => $rejected];
    }

    private static function insertNumbers($listId, array $numbers, $note = null, array $names = []) {
        if (!$numbers) {
            return 0;
        }
        $existing = array_flip(DB::table('mod_bbwa_list_numbers')->where('list_id', $listId)->pluck('phone_number')->all());
        $clients = self::clientsByPhone();
        $rows = [];
        foreach ($numbers as $phone) {
            $phone = (string) $phone;
            if (isset($existing[$phone])) {
                continue;
            }
            $c = $clients[$phone] ?? null;
            $rows[] = [
                'list_id' => $listId,
                'phone_number' => $phone,
                'client_id' => $c ? (int) $c->id : null,
                'label' => $c ? trim($c->firstname . ' ' . $c->lastname . ($c->companyname ? ' — ' . $c->companyname : '')) : (isset($names[$phone]) ? mb_substr($names[$phone], 0, 255) : null),
                'note' => $note ?: (isset($names[$phone]) && !$c ? 'name from file' : null),
            ];
            $existing[$phone] = true;
        }
        foreach (array_chunk($rows, 500) as $chunk) {
            DB::table('mod_bbwa_list_numbers')->insert($chunk);
        }
        return count($rows);
    }

    public static function clientsByPhone() {
        $defaultCode = WAConfig::defaultCountryCode();
        $dedicated = WAPhone::fieldMap();
        $byAccount = [];
        $byDedicated = [];
        foreach (DB::table('tblclients')->whereRaw(WAPhone::hasNumberSql())->get(['id', 'firstname', 'lastname', 'companyname', 'email', 'phonenumber', 'country', 'status', 'language']) as $c) {
            $account = trim((string) $c->phonenumber);
            if ($account !== '') {
                $byAccount[WAFilters::normalizePhone($account, $c->country, $defaultCode)] = $c;
            }
            $wa = trim((string) ($dedicated[(int) $c->id] ?? ''));
            if ($wa !== '') {
                $byDedicated[WAFilters::normalizePhone($wa, $c->country, $defaultCode)] = $c;
            }
        }
        // an account phone keeps its own key; a dedicated number may only claim one nobody owns,
        // so nobody's WhatsApp field can take over the number another client is reached on
        return $byAccount + $byDedicated;
    }

    public static function numbers($listId, $search = '', $onlyExcluded = null) {
        $q = DB::table('mod_bbwa_list_numbers')->where('list_id', $listId)->orderBy('id');
        if ($search !== '') {
            $q->where(function ($w) use ($search) {
                $w->where('phone_number', 'like', '%' . preg_replace('/\D/', '', $search) . '%')
                  ->orWhere('label', 'like', '%' . $search . '%');
            });
        }
        if ($onlyExcluded !== null) {
            $q->where('excluded', $onlyExcluded ? 1 : 0);
        }
        return $q->get()->all();
    }

    public static function setExcluded($listId, array $ids, $excluded) {
        return DB::table('mod_bbwa_list_numbers')->where('list_id', $listId)->whereIn('id', array_map('intval', $ids))->update(['excluded' => $excluded ? 1 : 0]);
    }

    public static function updateNumber($listId, $rowId, $newRaw) {
        $defaultCode = WAConfig::defaultCountryCode();
        $phone = WAFilters::cleanUploadedNumber($newRaw, $defaultCode);
        if ($phone === null) {
            return ['success' => false, 'error' => 'Invalid number'];
        }
        $dup = DB::table('mod_bbwa_list_numbers')->where('list_id', $listId)->where('phone_number', $phone)->where('id', '!=', $rowId)->exists();
        if ($dup) {
            return ['success' => false, 'error' => 'That number is already in this list'];
        }
        $c = self::clientsByPhone()[$phone] ?? null;
        DB::table('mod_bbwa_list_numbers')->where('list_id', $listId)->where('id', $rowId)->update([
            'phone_number' => $phone,
            'client_id' => $c ? (int) $c->id : null,
            'label' => $c ? trim($c->firstname . ' ' . $c->lastname . ($c->companyname ? ' — ' . $c->companyname : '')) : null,
        ]);
        return ['success' => true, 'phone' => $phone];
    }

    public static function deleteNumbers($listId, array $ids) {
        return DB::table('mod_bbwa_list_numbers')->where('list_id', $listId)->whereIn('id', array_map('intval', $ids))->delete();
    }

    public static function recheck($listId) {
        $blacklist = array_flip(DB::table('mod_bbwa_blacklist')->pluck('phone_number')->all());
        $excluded = 0;
        foreach (DB::table('mod_bbwa_list_numbers')->where('list_id', $listId)->where('excluded', 0)->get(['id', 'phone_number']) as $row) {
            $reason = null;
            if (!WAFilters::isPlausibleNumber($row->phone_number)) {
                $reason = 're-check: not a valid mobile number';
            } elseif (isset($blacklist[$row->phone_number])) {
                $reason = 're-check: blacklisted';
            }
            if ($reason) {
                DB::table('mod_bbwa_list_numbers')->where('id', $row->id)->update(['excluded' => 1, 'note' => $reason]);
                $excluded++;
            }
        }
        return $excluded;
    }

    public static function rename($listId, $tag) {
        DB::table('mod_bbwa_lists')->where('id', $listId)->update(['tag' => mb_substr(trim($tag), 0, 100)]);
    }

    public static function delete($listId) {
        DB::table('mod_bbwa_list_numbers')->where('list_id', $listId)->delete();
        DB::table('mod_bbwa_lists')->where('id', $listId)->delete();
    }

    public static function recipients($listId, $limit = 500) {
        $blacklist = array_flip(DB::table('mod_bbwa_blacklist')->pluck('phone_number')->all());
        $clients = self::clientsByPhone();
        $out = [];
        foreach (DB::table('mod_bbwa_list_numbers')->where('list_id', $listId)->where('excluded', 0)->orderBy('id')->get() as $row) {
            if (isset($blacklist[$row->phone_number])) {
                continue;
            }
            $c = $clients[$row->phone_number] ?? null;
            $fileName = trim((string) ($row->label ?? ''));
            $fileParts = $fileName !== '' ? preg_split('/\s+/u', $fileName, 2) : ['', ''];
            $out[] = [
                'id'        => $c ? (int) $c->id : 0,
                'firstname' => $c ? $c->firstname : ($fileParts[0] ?? ''),
                'lastname'  => $c ? $c->lastname : ($fileParts[1] ?? ''),
                'name'      => $c ? trim($c->firstname . ' ' . $c->lastname) : $fileName,
                'company'   => $c->companyname ?? '',
                'email'     => $c->email ?? '',
                'language'  => $c->language ?? '',
                'phone'     => $row->phone_number,
                'status'    => $c->status ?? 'external',
            ];
            if (count($out) >= (int) $limit) {
                break;
            }
        }
        return new \Illuminate\Support\Collection($out);
    }

    /** Create an empty tag (a list with no numbers yet) that clients are then added to by search. */
    public static function create($tag, $adminId = 0) {
        $tag = trim((string) $tag);
        if ($tag === '') {
            return ['success' => false, 'error' => 'Tag name is required'];
        }
        $id = DB::table('mod_bbwa_lists')->insertGetId([
            'tag' => mb_substr($tag, 0, 100),
            'source_file' => null,
            'stats_json' => '{}',
            'created_by' => (int) $adminId,
        ]);
        return ['success' => true, 'list_id' => (int) $id];
    }

    /** Find portal clients (with a phone number) by name, email or company — for assigning to a tag. */
    public static function searchClients($query, $limit = 25) {
        $query = trim((string) $query);
        $rows = DB::table('tblclients')
            ->whereRaw(WAPhone::hasNumberSql())
            ->when($query !== '', function ($q) use ($query) {
                $like = '%' . $query . '%';
                $q->where(function ($w) use ($like) {
                    $w->where('firstname', 'like', $like)->orWhere('lastname', 'like', $like)
                      ->orWhere('companyname', 'like', $like)->orWhere('email', 'like', $like)
                      ->orWhereRaw("CONCAT(firstname,' ',lastname) LIKE ?", [$like]);
                });
            })
            ->orderBy('firstname')->limit((int) $limit)
            ->get(['id', 'firstname', 'lastname', 'companyname', 'email', 'phonenumber', 'country', 'status']);
        return $rows;
    }

    /** Add existing portal clients to a tag by their IDs; links client_id and labels them by name. */
    public static function addClients($listId, array $clientIds) {
        $ids = array_values(array_unique(array_filter(array_map('intval', $clientIds))));
        if (!$ids) {
            return ['added' => 0, 'skipped' => 0];
        }
        $defaultCode = WAConfig::defaultCountryCode();
        $clients = DB::table('tblclients')->whereIn('id', $ids)->get(['id', 'firstname', 'lastname', 'companyname', 'phonenumber', 'country']);
        $dedicated = WAPhone::fieldMap($ids);
        $existing = array_flip(DB::table('mod_bbwa_list_numbers')->where('list_id', $listId)->pluck('phone_number')->all());
        $rows = [];
        $skipped = 0;
        foreach ($clients as $c) {
            $phone = WAPhone::forClient($c, $dedicated[(int) $c->id] ?? '', $defaultCode);
            if (strlen($phone) < 8 || isset($existing[$phone])) {
                $skipped++;
                continue;
            }
            $rows[] = [
                'list_id' => $listId,
                'phone_number' => $phone,
                'client_id' => (int) $c->id,
                'label' => trim($c->firstname . ' ' . $c->lastname . ($c->companyname ? ' — ' . $c->companyname : '')),
                'note' => 'added by client search',
            ];
            $existing[$phone] = true;
        }
        foreach (array_chunk($rows, 500) as $chunk) {
            DB::table('mod_bbwa_list_numbers')->insert($chunk);
        }
        return ['added' => count($rows), 'skipped' => $skipped];
    }
}
