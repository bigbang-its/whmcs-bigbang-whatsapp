<?php
namespace BigbangWA;

use WHMCS\Database\Capsule as DB;

class WAReports {

    const STATUSES = ['sent', 'delivered', 'read', 'failed', 'skipped'];

    public static function readFilters(array $src) {
        $date = function ($v, $fallback) {
            return preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $v) ? $v : $fallback;
        };
        return [
            'from' => $date($src['from'] ?? '', date('Y-m-d', strtotime('-30 days'))),
            'to' => $date($src['to'] ?? '', date('Y-m-d')),
            'status' => in_array($src['status'] ?? '', self::STATUSES, true) ? $src['status'] : '',
            'campaign_id' => (int) ($src['campaign_id'] ?? 0),
            'template' => preg_replace('/[^A-Za-z0-9_]/', '', (string) ($src['template'] ?? '')),
            'q' => trim((string) ($src['q'] ?? '')),
        ];
    }

    public static function query(array $f) {
        $q = DB::table('mod_bbwa_logs as l')
            ->where('l.sent_at', '>=', $f['from'] . ' 00:00:00')
            ->where('l.sent_at', '<=', $f['to'] . ' 23:59:59');
        if ($f['status'] === 'delivered') {
            $q->whereIn('l.status', ['delivered', 'read']);
        } elseif ($f['status'] !== '') {
            $q->where('l.status', $f['status']);
        }
        if ($f['campaign_id']) {
            $q->where('l.campaign_id', $f['campaign_id']);
        }
        if ($f['template'] !== '') {
            $q->where('l.template_name', $f['template']);
        }
        if ($f['q'] !== '') {
            $term = $f['q'];
            $digits = preg_replace('/\D/', '', $term);
            $q->where(function ($w) use ($term, $digits) {
                $w->where('l.message_text', 'like', '%' . $term . '%')->orWhere('l.error_message', 'like', '%' . $term . '%')->orWhere('l.wamid', $term);
                if ($digits !== '') {
                    $w->orWhere('l.phone_number', 'like', '%' . $digits . '%');
                }
            });
        }
        return $q;
    }

    public static function totals(array $f) {
        $row = self::query($f)->selectRaw("
            COUNT(*) as total,
            SUM(l.status IN ('sent','delivered','read')) as accepted,
            SUM(l.status IN ('delivered','read')) as delivered,
            SUM(l.status = 'read') as was_read,
            SUM(l.status = 'failed') as failed,
            SUM(l.status = 'skipped') as skipped
        ")->first();
        $accepted = (int) ($row->accepted ?? 0);
        $delivered = (int) ($row->delivered ?? 0);
        $read = (int) ($row->was_read ?? 0);
        return [
            'total' => (int) ($row->total ?? 0),
            'accepted' => $accepted,
            'delivered' => $delivered,
            'read' => $read,
            'failed' => (int) ($row->failed ?? 0),
            'skipped' => (int) ($row->skipped ?? 0),
            'delivery_rate' => $accepted ? round($delivered / $accepted * 100, 1) : 0,
            'read_rate' => $delivered ? round($read / $delivered * 100, 1) : 0,
        ];
    }

    private static function grouped(array $f, $column) {
        return self::query($f)->selectRaw("$column as grp,
            COUNT(*) as total,
            SUM(l.status IN ('sent','delivered','read')) as accepted,
            SUM(l.status IN ('delivered','read')) as delivered,
            SUM(l.status = 'read') as was_read,
            SUM(l.status = 'failed') as failed,
            SUM(l.status = 'skipped') as skipped")
            ->groupBy('grp')->orderBy('total', 'desc')->limit(50)->get()->all();
    }

    public static function byCampaign(array $f) {
        $rows = self::grouped($f, 'l.campaign_id');
        $names = DB::table('mod_bbwa_campaigns')->whereIn('id', array_filter(array_map(fn($r) => (int) $r->grp, $rows)))->pluck('campaign_name', 'id')->all();
        foreach ($rows as $r) {
            $r->label = $r->grp ? ($names[$r->grp] ?? ('#' . $r->grp)) : 'No campaign (automation / conversations)';
        }
        return $rows;
    }

    public static function byTemplate(array $f) {
        $rows = self::grouped($f, 'l.template_name');
        foreach ($rows as $r) {
            $r->label = $r->grp ?: 'Free text (24h window)';
        }
        return $rows;
    }

    public static function errors(array $f) {
        return self::query($f)->whereIn('l.status', ['failed', 'skipped'])
            ->selectRaw('l.status, l.error_code, MAX(l.error_message) as error_message, COUNT(*) as total')
            ->groupBy('l.status', 'l.error_code')->orderBy('total', 'desc')->limit(50)->get()->all();
    }

    public static function daily(array $f) {
        return self::query($f)->selectRaw("DATE(l.sent_at) as day,
            SUM(l.status IN ('sent','delivered','read')) as accepted,
            SUM(l.status IN ('delivered','read')) as delivered,
            SUM(l.status = 'read') as was_read,
            SUM(l.status = 'failed') as failed")
            ->groupBy('day')->orderBy('day')->get()->all();
    }

    public static function messages(array $f, $page, $perPage = 100) {
        $total = self::query($f)->count();
        $rows = self::query($f)->leftJoin('tblclients as c', 'c.id', '=', 'l.client_id')
            ->select('l.*', 'c.firstname', 'c.lastname', 'c.companyname')
            ->orderBy('l.id', 'desc')->offset(($page - 1) * $perPage)->limit($perPage)->get()->all();
        return [$rows, $total];
    }

    const EXPORT_COLUMNS = ['id', 'sent_at', 'phone_number', 'recipient_name', 'client_id', 'campaign_id', 'source', 'message_kind', 'template_name', 'template_language',
        'status', 'error_code', 'error_message', 'delivered_at', 'read_at', 'failed_at', 'wamid', 'sandbox', 'message_text'];

    public static function export(array $f, $format) {
        $rows = self::query($f)->orderBy('l.id', 'desc')->limit(50000)->get(array_map(fn($c) => 'l.' . $c, self::EXPORT_COLUMNS))->all();
        $stamp = date('Ymd-Hi');
        if ($format === 'json') {
            header('Content-Type: application/json; charset=utf-8');
            header('Content-Disposition: attachment; filename="whatsapp-messages-' . $stamp . '.json"');
            echo json_encode(['filters' => $f, 'totals' => self::totals($f), 'messages' => $rows], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
            return;
        }
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="whatsapp-messages-' . $stamp . '.csv"');
        $out = fopen('php://output', 'w');
        fwrite($out, "\xEF\xBB\xBF");
        fputcsv($out, self::EXPORT_COLUMNS);
        foreach ($rows as $r) {
            $line = [];
            foreach (self::EXPORT_COLUMNS as $col) {
                // the leading + keeps Excel from turning long numbers into 9.71E+11
                $line[] = $col === 'phone_number' ? '+' . $r->$col : \bbwa_csv($r->$col);
            }
            fputcsv($out, $line);
        }
        fclose($out);
    }
}
