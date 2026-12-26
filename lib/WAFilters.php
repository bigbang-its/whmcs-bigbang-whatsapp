<?php
namespace BigbangWA;

use WHMCS\Database\Capsule as DB;

class WAFilters {

    const DIAL_CODES = [
        'AE' => '971', 'SA' => '966', 'EG' => '20', 'KW' => '965', 'QA' => '974', 'BH' => '973', 'OM' => '968',
        'JO' => '962', 'LB' => '961', 'SY' => '963', 'PS' => '970', 'IQ' => '964', 'YE' => '967', 'TR' => '90',
        'US' => '1', 'CA' => '1', 'GB' => '44', 'FR' => '33', 'DE' => '49', 'SE' => '46', 'IN' => '91', 'PK' => '92',
    ];

    /** Calling code of an ISO country, from WHMCS's own country list; '' when unknown. */
    public static function callingCode($iso) {
        static $map = null;
        $iso = strtoupper(trim((string) $iso));
        if (isset(self::DIAL_CODES[$iso])) {
            return self::DIAL_CODES[$iso];
        }
        if ($map === null) {
            $map = [];
            try {
                foreach ((new \WHMCS\Utility\Country())->getCountries() as $code => $row) {
                    $map[strtoupper((string) $code)] = preg_replace('/\D/', '', (string) ($row['callingCode'] ?? ''));
                }
            } catch (\Throwable $e) {
            }
        }
        return $map[$iso] ?? '';
    }

    const COUNTRY_NAMES = [
        'AE' => 'United Arab Emirates', 'SA' => 'Saudi Arabia', 'EG' => 'Egypt', 'KW' => 'Kuwait', 'QA' => 'Qatar', 'BH' => 'Bahrain',
        'OM' => 'Oman', 'JO' => 'Jordan', 'LB' => 'Lebanon', 'SY' => 'Syria', 'PS' => 'Palestine', 'IQ' => 'Iraq',
        'YE' => 'Yemen', 'TR' => 'Türkiye', 'US' => 'United States', 'CA' => 'Canada', 'GB' => 'United Kingdom',
        'FR' => 'France', 'DE' => 'Germany', 'SE' => 'Sweden', 'IN' => 'India', 'PK' => 'Pakistan',
    ];

    const SERVICE_STATUSES = ['Pending', 'Active', 'Suspended', 'Terminated', 'Cancelled', 'Fraud', 'Completed'];
    const INVOICE_STATUSES = ['Draft', 'Unpaid', 'Payment Pending', 'Paid', 'Cancelled', 'Refunded', 'Collections'];
    const DOMAIN_STATUSES = ['Pending', 'Pending Registration', 'Pending Transfer', 'Active', 'Grace', 'Redemption', 'Expired', 'Cancelled', 'Fraud', 'Transferred Away'];

    public static function buildQuery(array $filters = []) {
        $query = DB::table('tblclients')
            ->select('id', 'email', 'phonenumber', 'firstname', 'lastname', 'companyname', 'status', 'country', 'language');

        if (!empty($filters['client_status'])) {
            $query->whereIn('status', (array) $filters['client_status']);
        }

        $paidTotal = '(SELECT COALESCE(SUM(total), 0) FROM tblinvoices WHERE userid = tblclients.id AND status = "Paid")';
        if (isset($filters['min_spend']) && $filters['min_spend'] !== '') {
            $query->whereRaw("$paidTotal >= ?", [(float) $filters['min_spend']]);
        }
        if (isset($filters['max_spend']) && $filters['max_spend'] !== '') {
            $query->whereRaw("$paidTotal <= ?", [(float) $filters['max_spend']]);
        }

        if (!empty($filters['country'])) {
            $query->whereIn('country', (array) $filters['country']);
        }

        if (!empty($filters['inactive_days'])) {
            $since = date('Y-m-d', strtotime('-' . (int) $filters['inactive_days'] . ' days'));
            $query->whereRaw('NOT EXISTS (SELECT 1 FROM tblinvoices WHERE userid = tblclients.id AND status = "Paid" AND datepaid >= ?)', [$since]);
            $query->whereRaw('NOT EXISTS (SELECT 1 FROM tbltickets WHERE userid = tblclients.id AND date >= ?)', [$since]);
        }

        if (!empty($filters['service_status'])) {
            $statuses = array_values(array_intersect((array) $filters['service_status'], self::SERVICE_STATUSES));
            if ($statuses) {
                $query->whereRaw('EXISTS (SELECT 1 FROM tblhosting WHERE userid = tblclients.id AND domainstatus IN (' . implode(',', array_fill(0, count($statuses), '?')) . '))', $statuses);
            }
        }

        if (!empty($filters['domain_status'])) {
            $statuses = array_values(array_intersect((array) $filters['domain_status'], self::DOMAIN_STATUSES));
            if ($statuses) {
                $query->whereRaw('EXISTS (SELECT 1 FROM tbldomains WHERE userid = tblclients.id AND status IN (' . implode(',', array_fill(0, count($statuses), '?')) . '))', $statuses);
            }
        }

        if (!empty($filters['domain_expiring_days'])) {
            $query->whereRaw('EXISTS (SELECT 1 FROM tbldomains WHERE userid = tblclients.id AND status = "Active" AND expirydate BETWEEN CURDATE() AND DATE_ADD(CURDATE(), INTERVAL ? DAY))', [(int) $filters['domain_expiring_days']]);
        }

        if (!empty($filters['has_unpaid_invoices']) && empty($filters['invoice_status'])) {
            $filters['invoice_status'] = ['Unpaid'];
        }
        if (!empty($filters['invoice_status'])) {
            $statuses = array_values(array_intersect((array) $filters['invoice_status'], self::INVOICE_STATUSES));
            if ($statuses) {
                $query->whereRaw('EXISTS (SELECT 1 FROM tblinvoices WHERE userid = tblclients.id AND status IN (' . implode(',', array_fill(0, count($statuses), '?')) . '))', $statuses);
            }
        }

        if (!empty($filters['service_type'])) {
            $query->whereRaw('EXISTS (SELECT 1 FROM tblhosting WHERE userid = tblclients.id AND packageid = ? AND domainstatus = "Active")', [(int) $filters['service_type']]);
        }

        if (!empty($filters['include_clients'])) {
            $query->whereIn('id', array_map('intval', (array) $filters['include_clients']));
        }

        if (!empty($filters['exclude_clients'])) {
            $query->whereNotIn('id', array_map('intval', (array) $filters['exclude_clients']));
        }

        // a client reachable only on a dedicated WhatsApp number must stay in the audience
        return $query->whereRaw(WAPhone::hasNumberSql());
    }

    public static function getFilterOptions() {
        $codes = DB::table('tblclients')->whereNotNull('country')->where('country', '!=', '')
            ->select('country')->distinct()->orderBy('country')->pluck('country')->all();
        $countries = [];
        foreach ($codes as $code) {
            $countries[$code] = $code . (isset(self::COUNTRY_NAMES[$code]) ? ' — ' . self::COUNTRY_NAMES[$code] : '');
        }

        return [
            'statuses' => ['Active' => 'Active', 'Inactive' => 'Inactive', 'Closed' => 'Closed'],
            'countries' => $countries,
            'service_statuses' => self::SERVICE_STATUSES,
            'invoice_statuses' => self::INVOICE_STATUSES,
            'domain_statuses' => self::DOMAIN_STATUSES,
            'service_types' => DB::table('tblproducts')->orderBy('name')->pluck('name', 'id')->all(),
            'inactive_periods' => [30 => '30 days', 90 => '90 days', 180 => '6 months', 365 => '1 year'],
            'expiry_windows' => [7 => '7 days', 15 => '15 days', 30 => '30 days', 60 => '60 days'],
        ];
    }

    public static function clientChoices() {
        $dedicated = WAPhone::fieldMap();
        return DB::table('tblclients')
            ->whereRaw(WAPhone::hasNumberSql())
            ->orderBy('firstname')->orderBy('lastname')
            ->get(['id', 'firstname', 'lastname', 'companyname', 'phonenumber', 'status'])
            ->map(function ($c) use ($dedicated) {
                $name = trim($c->firstname . ' ' . $c->lastname);
                $wa = $dedicated[(int) $c->id] ?? '';
                $shown = $wa !== '' ? $wa . ' (WhatsApp)' : $c->phonenumber;
                return [
                    'id' => (int) $c->id,
                    'label' => '#' . $c->id . ' ' . $name . ($c->companyname ? ' — ' . $c->companyname : '') . ' · ' . $shown . ($c->status !== 'Active' ? ' (' . $c->status . ')' : ''),
                ];
            })
            ->all();
    }

    public static function normalizePhone($phone, $country = null, $defaultCode = null) {
        $digits = preg_replace('/\D/', '', (string) $phone);
        if ($digits === '') {
            return '';
        }
        $digits = ltrim($digits, '0');

        // WHMCS stores "+49.1701234567": a leading plus means the calling code is already there
        $international = strpos(ltrim((string) $phone), '+') === 0 || strpos(ltrim((string) $phone), '00') === 0;
        $code = self::callingCode($country) ?: (string) $defaultCode;
        if (!$international && $code !== '' && strlen($digits) <= 10 && strpos($digits, $code) !== 0) {
            $digits = $code . $digits;
        }

        return $digits;
    }

    /**
     * Reads an uploaded .xlsx / .csv / .txt file and returns clean, unique, non-blacklisted numbers.
     */
    public static function parseNumbersFile($path, $originalName, $defaultCode = '') {
        $ext = strtolower(pathinfo($originalName, PATHINFO_EXTENSION));
        $rows = [];

        if ($ext === 'xlsx') {
            $rows = self::readXlsxRows($path);
            if ($rows === null) {
                return ['success' => false, 'error' => 'Could not read the Excel file (is it a real .xlsx?)'];
            }
        } elseif (in_array($ext, ['csv', 'txt', 'xls'])) {
            $raw = file_get_contents($path);
            if ($raw === false) {
                return ['success' => false, 'error' => 'Could not read the file'];
            }
            if ($ext === 'xls' && strncmp($raw, "\xD0\xCF\x11\xE0", 4) === 0) {
                return ['success' => false, 'error' => 'Legacy .xls (binary) is not supported — save the sheet as .xlsx or .csv'];
            }
            $raw = preg_replace('/^\xEF\xBB\xBF/', '', $raw);
            $delimiter = substr_count($raw, ';') > substr_count($raw, ',') ? ';' : (substr_count($raw, "\t") > substr_count($raw, ',') ? "\t" : ',');
            foreach (preg_split('/\r\n|\r|\n/', $raw) as $line) {
                if (trim($line) === '') {
                    continue;
                }
                $rows[] = str_getcsv($line, $delimiter);
            }
        } else {
            return ['success' => false, 'error' => 'Unsupported file type — upload .xlsx, .csv or .txt'];
        }

        $blacklist = array_flip(DB::table('mod_bbwa_blacklist')->pluck('phone_number')->all());
        $stats = ['rows' => 0, 'valid' => 0, 'duplicates' => 0, 'invalid' => 0, 'blacklisted' => 0, 'with_name' => 0, 'header_rows' => 0];
        $seen = [];
        $numbers = [];
        $names = [];
        $invalidSamples = [];
        $rejected = [];
        $reasonCounts = [];
        $reject = function ($value, $reason) use (&$rejected, &$reasonCounts) {
            $reasonCounts[$reason] = ($reasonCounts[$reason] ?? 0) + 1;
            if (count($rejected) < 5000) {
                $rejected[] = [mb_substr($value, 0, 60), $reason];
            }
        };

        foreach ($rows as $cells) {
            $cells = array_values(array_filter(array_map(fn($c) => trim((string) $c), (array) $cells), fn($c) => $c !== '' && strtoupper($c) !== 'NULL'));
            if (!$cells) {
                continue;
            }
            $stats['rows']++;

            $phonesInRow = [];
            $failures = [];
            $textCells = [];
            foreach ($cells as $cell) {
                [$phone, $reason] = self::cleanUploadedNumberWithReason($cell, $defaultCode);
                if ($phone !== null) {
                    $phonesInRow[] = [$cell, $phone];
                } elseif (strlen(preg_replace('/\D/', '', $cell)) >= 5) {
                    $failures[] = [$cell, $reason];
                } else {
                    $textCells[] = $cell;
                }
            }

            if (!$phonesInRow) {
                if ($failures) {
                    foreach ($failures as [$cell, $reason]) {
                        $stats['invalid']++;
                        $reject($cell, $reason);
                        if (count($invalidSamples) < 10) {
                            $invalidSamples[] = $cell;
                        }
                    }
                } elseif (self::looksLikeHeader($cells)) {
                    $stats['header_rows']++;
                } else {
                    $stats['invalid']++;
                    $reject(implode(' | ', array_slice($cells, 0, 3)), 'row has no phone number');
                }
                continue;
            }

            $name = self::pickName($textCells);

            foreach ($phonesInRow as [$cell, $phone]) {
                if (isset($seen[$phone])) {
                    $stats['duplicates']++;
                    $reject($cell, 'duplicate of ' . $phone);
                    continue;
                }
                $seen[$phone] = true;
                if (isset($blacklist[$phone])) {
                    $stats['blacklisted']++;
                    $reject($cell, 'blacklisted');
                    continue;
                }
                $numbers[] = $phone;
                if ($name !== null) {
                    $names[$phone] = $name;
                    $stats['with_name']++;
                }
                $stats['valid']++;
            }
        }
        arsort($reasonCounts);

        if (!$numbers) {
            return ['success' => false, 'error' => 'No valid phone numbers found in the file', 'stats' => $stats, 'invalid_samples' => $invalidSamples, 'rejected' => $rejected, 'reason_counts' => $reasonCounts];
        }

        return ['success' => true, 'numbers' => $numbers, 'names' => $names, 'stats' => $stats, 'invalid_samples' => $invalidSamples, 'rejected' => $rejected, 'reason_counts' => $reasonCounts];
    }

    const HEADER_WORDS = ['name', 'phone', 'mobile', 'number', 'tel', 'client', 'customer', 'email', 'company', 'from', 'to', 'status', 'date', 'time', 'call', 'id',
        'الاسم', 'اسم', 'الهاتف', 'هاتف', 'الجوال', 'جوال', 'الرقم', 'رقم', 'موبايل', 'العميل', 'الشركة', 'البريد', 'التاريخ'];

    private static function looksLikeHeader(array $cells) {
        foreach ($cells as $cell) {
            $w = mb_strtolower(trim($cell));
            foreach (self::HEADER_WORDS as $h) {
                if ($w === $h || strpos($w, $h) !== false) {
                    return true;
                }
            }
        }
        return false;
    }

    /** Picks the cell most likely to be a person/company name from the non-phone cells of a row. */
    private static function pickName(array $textCells) {
        foreach ($textCells as $cell) {
            if (mb_strlen($cell) < 2 || mb_strlen($cell) > 80) {
                continue;
            }
            if (strpos($cell, '@') !== false || preg_match('#https?://|www\.#i', $cell)) {
                continue;
            }
            if (!preg_match('/[\p{L}]/u', $cell) || preg_match('/\d{4,}/', $cell)) {
                continue;
            }
            $w = mb_strtolower($cell);
            if (in_array($w, self::HEADER_WORDS, true) || in_array($w, ['true', 'false', 'yes', 'no', 'active', 'inactive', 'inbound', 'outbound', 'answered', 'missed'], true)) {
                continue;
            }
            return preg_replace('/\s+/u', ' ', $cell);
        }
        return null;
    }

    // ITU E.164 country calling codes (1–3 digits)
    const COUNTRY_CODES = ['1','7','20','27','30','31','32','33','34','36','39','40','41','43','44','45','46','47','48','49','51','52','53','54','55','56','57','58','60','61','62','63','64','65','66','81','82','84','86','90','91','92','93','94','95','98',
        '211','212','213','216','218','220','221','222','223','224','225','226','227','228','229','230','231','232','233','234','235','236','237','238','239','240','241','242','243','244','245','246','247','248','249','250','251','252','253','254','255','256','257','258','260','261','262','263','264','265','266','267','268','269',
        '290','291','297','298','299','350','351','352','353','354','355','356','357','358','359','370','371','372','373','374','375','376','377','378','379','380','381','382','383','385','386','387','389','420','421','423','500','501','502','503','504','505','506','507','508','509','590','591','592','593','594','595','596','597','598','599',
        '670','672','673','674','675','676','677','678','679','680','681','682','683','685','686','687','688','689','690','691','692','850','852','853','855','856','870','880','886','960','961','962','963','964','965','966','967','968','970','971','972','973','974','975','976','977','992','993','994','995','996','998'];

    public static function countryCodeOf($digits) {
        foreach ([3, 2, 1] as $len) {
            $code = substr($digits, 0, $len);
            if (in_array($code, self::COUNTRY_CODES, true)) {
                return $code;
            }
        }
        return null;
    }

    public static function isPlausibleNumber($digits) {
        return self::rejectReason($digits) === null;
    }

    /** Returns null when the number is a plausible mobile, otherwise a short human reason. */
    public static function rejectReason($digits) {
        $len = strlen($digits);
        if (preg_match('/^(\d)\1{6,}$/', $digits)) {
            return 'repeated digits';
        }
        if ($len < 10) {
            return 'too short';
        }
        if ($len > 15) {
            return 'too long';
        }
        $code = self::countryCodeOf($digits);
        if ($code === null) {
            return 'unknown country code';
        }
        $national = substr($digits, strlen($code));
        if (isset(self::MOBILE_RULES[$code])) {
            if (!preg_match(self::MOBILE_RULES[$code], $national)) {
                $expected = self::expectedLength($code);
                if ($expected && strlen($national) !== $expected) {
                    return "wrong length for +$code (expected " . ($expected + strlen($code)) . ' digits)';
                }
                return "landline or not a mobile for +$code";
            }
            return null;
        }
        if (strlen($national) < 7 || strlen($national) > 12) {
            return "wrong length for +$code";
        }
        return null;
    }

    private static function expectedLength($code) {
        $fixed = ['971' => 9, '966' => 9, '965' => 8, '974' => 8, '973' => 8, '968' => 8, '962' => 9, '963' => 9, '964' => 10, '970' => 9, '967' => 9,
            '20' => 10, '212' => 9, '213' => 9, '216' => 8, '218' => 9, '249' => 9, '90' => 10, '7' => 10, '1' => 10, '44' => 10, '33' => 9,
            '39' => 0, '34' => 9, '31' => 9, '32' => 9, '46' => 9, '47' => 8, '45' => 8, '91' => 10, '92' => 10, '880' => 10, '94' => 9,
            '63' => 10, '65' => 8, '61' => 9, '86' => 11, '81' => 10, '234' => 10, '254' => 9, '27' => 9];
        return $fixed[$code] ?? 0;
    }

    // National mobile-number shapes for the countries we send to most
    const MOBILE_RULES = [
        '971' => '/^5\d{8}$/', '966' => '/^5\d{8}$/', '965' => '/^[569]\d{7}$/', '974' => '/^[3567]\d{7}$/', '973' => '/^[36]\d{7}$/', '968' => '/^[79]\d{7}$/',
        '962' => '/^7\d{8}$/', '961' => '/^(3|7\d|8\d)\d{6}$/', '963' => '/^9\d{8}$/', '964' => '/^7\d{9}$/', '970' => '/^5\d{8}$/', '967' => '/^7\d{8}$/',
        '20' => '/^1\d{9}$/', '212' => '/^[67]\d{8}$/', '213' => '/^[5-7]\d{8}$/', '216' => '/^[2-59]\d{7}$/', '218' => '/^9\d{8}$/', '249' => '/^9\d{8}$/',
        '90' => '/^5\d{9}$/', '7' => '/^9\d{9}$/', '1' => '/^[2-9]\d{2}[2-9]\d{6}$/', '44' => '/^7\d{9}$/', '33' => '/^[67]\d{8}$/', '49' => '/^1[5-7]\d{8,9}$/',
        '39' => '/^3\d{8,9}$/', '34' => '/^[67]\d{8}$/', '31' => '/^6\d{8}$/', '32' => '/^4\d{8}$/', '46' => '/^7\d{8}$/', '47' => '/^[49]\d{7}$/', '45' => '/^\d{8}$/',
        '91' => '/^[6-9]\d{9}$/', '92' => '/^3\d{9}$/', '880' => '/^1\d{9}$/', '94' => '/^7\d{8}$/', '60' => '/^1\d{8,9}$/', '62' => '/^8\d{8,10}$/', '63' => '/^9\d{9}$/',
        '65' => '/^[89]\d{7}$/', '61' => '/^4\d{8}$/', '86' => '/^1\d{10}$/', '81' => '/^[789]0\d{8}$/', '82' => '/^1\d{8,9}$/', '234' => '/^[789]\d{9}$/', '254' => '/^[17]\d{8}$/', '27' => '/^[678]\d{8}$/',
    ];

    public static function cleanUploadedNumber($cell, $defaultCode) {
        return self::cleanUploadedNumberWithReason($cell, $defaultCode)[0];
    }

    /** @return array [normalised number or null, reject reason or null] */
    public static function cleanUploadedNumberWithReason($cell, $defaultCode) {
        $cell = trim((string) $cell);
        $international = $cell !== '' && ($cell[0] === '+' || strpos($cell, '00') === 0);
        if (preg_match('/^\s*[0-9.]+E\+?\d+\s*$/i', $cell)) {
            $cell = sprintf('%.0f', (float) $cell);
        }
        if (preg_match('/:|\d{4}-\d{2}-\d{2}|\d{1,2}\/\d{1,2}\/\d{2,4}/', $cell)) {
            return [null, 'date or time'];
        }
        if (preg_match('/\d+\.\d{2}$/', $cell)) {
            return [null, 'amount / decimal'];
        }
        if (preg_match('/[A-Za-z@]/', $cell)) {
            return [null, 'text, not a number'];
        }
        $digits = preg_replace('/\D/', '', $cell);
        if ($digits === '') {
            return [null, 'no digits'];
        }
        if (strpos($digits, '00') === 0) {
            $digits = substr($digits, 2);
        } elseif ($international) {
            // keep as-is: "+" means the country code is already there
        } elseif ($digits[0] === '0') {
            $digits = $defaultCode . ltrim($digits, '0');
        } elseif ($defaultCode !== '' && strlen($digits) <= 10 && strpos($digits, $defaultCode) !== 0) {
            $digits = $defaultCode . $digits;
        }
        $reason = self::rejectReason($digits);
        return $reason === null ? [$digits, null] : [null, $reason];
    }

    /** @return array|null rows of cell strings, in sheet order */
    private static function readXlsxRows($path) {
        if (!class_exists('ZipArchive')) {
            return null;
        }
        $zip = new \ZipArchive();
        if ($zip->open($path) !== true) {
            return null;
        }
        // a small archive can unpack to gigabytes: refuse before reading anything out of it
        $unpacked = 0;
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $unpacked += (int) ($zip->statIndex($i)['size'] ?? 0);
        }
        if ($unpacked > 100 * 1024 * 1024) {
            $zip->close();
            return null;
        }
        $shared = [];
        $sharedXml = $zip->getFromName('xl/sharedStrings.xml');
        if ($sharedXml !== false && preg_match_all('#<si>(.*?)</si>#s', $sharedXml, $m)) {
            foreach ($m[1] as $si) {
                $shared[] = html_entity_decode(strip_tags(preg_replace('#<rPh>.*?</rPh>#s', '', $si)), ENT_QUOTES | ENT_XML1, 'UTF-8');
            }
        }
        $rows = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = (string) $zip->getNameIndex($i);
            if (!preg_match('#^xl/worksheets/sheet\d+\.xml$#', $name)) {
                continue;
            }
            $xml = $zip->getFromIndex($i);
            if ($xml === false || !preg_match_all('#<row\b[^>]*>(.*?)</row>#s', $xml, $rm)) {
                continue;
            }
            foreach ($rm[1] as $rowXml) {
                $cells = [];
                if (preg_match_all('#<c\b([^>]*)>(.*?)</c>#s', $rowXml, $cm, PREG_SET_ORDER)) {
                    foreach ($cm as $c) {
                        $attrs = $c[1];
                        $inner = $c[2];
                        if (preg_match('#t="s"#', $attrs) && preg_match('#<v>(\d+)</v>#', $inner, $v)) {
                            $cells[] = $shared[(int) $v[1]] ?? '';
                        } elseif (preg_match('#t="inlineStr"#', $attrs) && preg_match('#<t[^>]*>(.*?)</t>#s', $inner, $v)) {
                            $cells[] = html_entity_decode($v[1], ENT_QUOTES | ENT_XML1, 'UTF-8');
                        } elseif (preg_match('#<v>(.*?)</v>#s', $inner, $v)) {
                            $cells[] = $v[1];
                        }
                    }
                }
                $rows[] = $cells;
            }
        }
        $zip->close();
        return $rows;
    }

    private static function uploadedNumberRecipients(array $filters, $limit) {
        $blacklist = array_flip(DB::table('mod_bbwa_blacklist')->pluck('phone_number')->all());
        $defaultCode = WAConfig::defaultCountryCode();

        $dedicated = WAPhone::fieldMap();
        $byAccount = [];
        $byDedicated = [];
        foreach (DB::table('tblclients')->whereRaw(WAPhone::hasNumberSql())->get(['id', 'firstname', 'lastname', 'companyname', 'email', 'phonenumber', 'country', 'status', 'language']) as $c) {
            $account = trim((string) $c->phonenumber);
            if ($account !== '') {
                $byAccount[self::normalizePhone($account, $c->country, $defaultCode)] = $c;
            }
            $wa = trim((string) ($dedicated[(int) $c->id] ?? ''));
            if ($wa !== '') {
                $byDedicated[self::normalizePhone($wa, $c->country, $defaultCode)] = $c;
            }
        }
        // an account phone keeps its own key; a dedicated number may only claim a free one
        $byPhone = $byAccount + $byDedicated;

        $out = [];
        foreach (array_unique(array_map('strval', $filters['numbers'])) as $phone) {
            if (isset($blacklist[$phone])) {
                continue;
            }
            $c = $byPhone[$phone] ?? null;
            $out[] = [
                'id'        => $c ? (int) $c->id : 0,
                'firstname' => $c->firstname ?? '',
                'lastname'  => $c->lastname ?? '',
                'name'      => $c ? trim($c->firstname . ' ' . $c->lastname) : '',
                'company'   => $c->companyname ?? '',
                'email'     => $c->email ?? '',
                'language'  => $c->language ?? '',
                'phone'     => $phone,
                'status'    => $c->status ?? 'external',
            ];
            if (count($out) >= (int) $limit) {
                break;
            }
        }
        return new \Illuminate\Support\Collection($out);
    }

    public static function getFilteredClients(array $filters = [], $limit = 500) {
        if (!empty($filters['list_id'])) {
            return WALists::recipients((int) $filters['list_id'], $limit);
        }
        if (!empty($filters['numbers']) && is_array($filters['numbers'])) {
            return self::uploadedNumberRecipients($filters, $limit);
        }

        $defaultCode = WAConfig::defaultCountryCode();
        $blacklist = array_flip(DB::table('mod_bbwa_blacklist')->pluck('phone_number')->all());

        $dedicated = WAPhone::fieldMap();

        return self::buildQuery($filters)
            ->orderBy('id')
            ->get()
            ->map(function ($client) use ($defaultCode, $dedicated) {
                return [
                    'id'        => (int) $client->id,
                    'firstname' => $client->firstname,
                    'lastname'  => $client->lastname,
                    'name'      => trim("{$client->firstname} {$client->lastname}"),
                    'company'   => $client->companyname,
                    'email'     => $client->email,
                    'language'  => $client->language,
                    'phone'     => WAPhone::forClient($client, $dedicated[(int) $client->id] ?? '', $defaultCode),
                    'status'    => $client->status,
                ];
            })
            ->filter(function ($client) use ($blacklist) {
                return strlen($client['phone']) >= 7 && !isset($blacklist[$client['phone']]);
            })
            ->take((int) $limit)
            ->values();
    }

    public static function getFilteredClientsCount(array $filters = []) {
        return self::getFilteredClients($filters, 1000000)->count();
    }
}
