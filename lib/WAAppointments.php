<?php
namespace BigbangWA;

use WHMCS\Database\Capsule as DB;

/**
 * Appointments agreed over WhatsApp — scheduled, tracked and reminded.
 *
 * An appointment is a single instant in time (stored in UTC). Its reminders are fixed offsets
 * BEFORE that instant — 60, 30 and 10 minutes — so the timezone never changes WHEN a reminder
 * fires, only how the time is shown: the customer sees their own local time, the owner sees the
 * business time zone. Both parties are reminded at each rung.
 *
 * Two ways in:
 *  - Automatic: detectFromConversation() reads the recent WhatsApp thread and, when a specific day
 *    and time have been mutually agreed, records the appointment (source 'ai'). Gated by a cheap
 *    keyword pre-filter so the model is only asked when the chat plausibly concerns scheduling.
 *  - Manual: the Appointments page in the admin lets the owner add, edit, reschedule or cancel.
 *
 * Nothing here ever throws into the webhook or the cron: every public entry point is guarded.
 */
class WAAppointments {

    // Minutes before the appointment that each reminder goes out (nearest last).
    const OFFSETS = [60, 30, 10];
    // Who is reminded at every rung.
    const TARGETS = ['client', 'owner'];
    // Do not record anything further out than this (guards against a mis-parsed year).
    const HORIZON_DAYS = 365;
    // An appointment must still be at least this many minutes away to be worth recording/reminding.
    const MIN_LEAD_MIN = 9;

    /* ---------------------------------------------------------------- config */

    public static function isEnabled() {
        return WAConfig::isOn('appt_enabled');
    }

    /** The business timezone the owner reads times in. The server's own timezone unless set on the Appointments page. */
    public static function bizTz() {
        $tz = (string) WAConfig::get('appt_business_tz');
        return self::validTz($tz) ? $tz : date_default_timezone_get();
    }

    /** The number the owner-side reminder copy goes to; falls back to the monitoring number. */
    public static function ownerNumber() {
        $n = preg_replace('/\D/', '', (string) WAConfig::get('appt_owner_number'));
        if ($n === '') {
            $n = preg_replace('/\D/', '', (string) WAConfig::get('monitor_copy_number'));
        }
        return (string) $n;
    }

    private static function validTz($tz) {
        $tz = (string) $tz;
        if ($tz === '') {
            return false;
        }
        try {
            new \DateTimeZone($tz);
            return true;
        } catch (\Throwable $e) {
            return false;
        }
    }

    /* ------------------------------------------------------------- timezones */

    private static function tzForCountry($iso) {
        $iso = strtoupper(trim((string) $iso));
        if ($iso === '') {
            return '';
        }
        $map = [
            'AE' => 'Asia/Dubai', 'SA' => 'Asia/Riyadh', 'QA' => 'Asia/Qatar', 'BH' => 'Asia/Bahrain',
            'KW' => 'Asia/Kuwait', 'OM' => 'Asia/Muscat', 'EG' => 'Africa/Cairo', 'JO' => 'Asia/Amman',
            'LB' => 'Asia/Beirut', 'SY' => 'Asia/Damascus', 'IQ' => 'Asia/Baghdad', 'YE' => 'Asia/Aden',
            'PS' => 'Asia/Hebron', 'SD' => 'Africa/Khartoum', 'LY' => 'Africa/Tripoli', 'MA' => 'Africa/Casablanca',
            'DZ' => 'Africa/Algiers', 'TN' => 'Africa/Tunis', 'TR' => 'Europe/Istanbul', 'IN' => 'Asia/Kolkata',
            'PK' => 'Asia/Karachi', 'BD' => 'Asia/Dhaka', 'ID' => 'Asia/Jakarta', 'MY' => 'Asia/Kuala_Lumpur',
            'PH' => 'Asia/Manila', 'CN' => 'Asia/Shanghai', 'SG' => 'Asia/Singapore', 'IR' => 'Asia/Tehran',
            'AF' => 'Asia/Kabul', 'GB' => 'Europe/London', 'IE' => 'Europe/Dublin', 'FR' => 'Europe/Paris',
            'DE' => 'Europe/Berlin', 'ES' => 'Europe/Madrid', 'IT' => 'Europe/Rome', 'NL' => 'Europe/Amsterdam',
            'SE' => 'Europe/Stockholm', 'CH' => 'Europe/Zurich', 'RU' => 'Europe/Moscow', 'UA' => 'Europe/Kyiv',
            'US' => 'America/New_York', 'CA' => 'America/Toronto', 'BR' => 'America/Sao_Paulo', 'MX' => 'America/Mexico_City',
            'AU' => 'Australia/Sydney', 'NZ' => 'Pacific/Auckland', 'ZA' => 'Africa/Johannesburg', 'NG' => 'Africa/Lagos',
            'KE' => 'Africa/Nairobi', 'JP' => 'Asia/Tokyo', 'KR' => 'Asia/Seoul', 'TH' => 'Asia/Bangkok', 'VN' => 'Asia/Ho_Chi_Minh',
        ];
        if (isset($map[$iso])) {
            return $map[$iso];
        }
        try {
            $zones = \DateTimeZone::listIdentifiers(\DateTimeZone::PER_COUNTRY, $iso);
            if (is_array($zones) && count($zones) === 1) {
                return $zones[0];
            }
        } catch (\Throwable $e) {
        }
        return '';
    }

    private static function tzForPhone($digits) {
        $digits = preg_replace('/\D/', '', (string) $digits);
        if ($digits === '') {
            return '';
        }
        $codes = [
            '971' => 'AE', '966' => 'SA', '974' => 'QA', '973' => 'BH', '965' => 'KW', '968' => 'OM',
            '962' => 'JO', '961' => 'LB', '963' => 'SY', '964' => 'IQ', '967' => 'YE', '970' => 'PS',
            '249' => 'SD', '218' => 'LY', '212' => 'MA', '213' => 'DZ', '216' => 'TN', '880' => 'BD',
            '353' => 'IE', '380' => 'UA', '234' => 'NG', '254' => 'KE', '20' => 'EG', '90' => 'TR',
            '91' => 'IN', '92' => 'PK', '62' => 'ID', '60' => 'MY', '63' => 'PH', '86' => 'CN',
            '65' => 'SG', '98' => 'IR', '93' => 'AF', '44' => 'GB', '33' => 'FR', '49' => 'DE',
            '34' => 'ES', '39' => 'IT', '31' => 'NL', '46' => 'SE', '41' => 'CH', '55' => 'BR',
            '52' => 'MX', '61' => 'AU', '64' => 'NZ', '27' => 'ZA', '81' => 'JP', '82' => 'KR',
            '66' => 'TH', '84' => 'VN', '7' => 'RU', '1' => 'US',
        ];
        foreach ([3, 2, 1] as $len) {
            $p = substr($digits, 0, $len);
            if (isset($codes[$p])) {
                return self::tzForCountry($codes[$p]);
            }
        }
        return '';
    }

    /** Best guess of the customer's timezone: their portal country, else their phone code, else the business timezone. */
    public static function clientTz($clientId, $phone) {
        $tz = '';
        $clientId = (int) $clientId;
        if ($clientId > 0) {
            try {
                $iso = (string) DB::table('tblclients')->where('id', $clientId)->value('country');
            } catch (\Throwable $e) {
                $iso = '';
            }
            $tz = self::tzForCountry($iso);
        }
        if ($tz === '') {
            $tz = self::tzForPhone($phone);
        }
        if (!self::validTz($tz)) {
            $tz = self::bizTz();
        }
        return $tz;
    }

    /** Interpret a local "Y-m-d H:i" wall clock in $tz and return the UTC instant 'Y-m-d H:i:s'. */
    public static function localToUtc($localYmdHi, $tz) {
        $tz = self::validTz($tz) ? $tz : self::bizTz();
        $dt = new \DateTime((string) $localYmdHi, new \DateTimeZone($tz));
        $dt->setTimezone(new \DateTimeZone('UTC'));
        return $dt->format('Y-m-d H:i:s');
    }

    private static $arWeek = ['Sun' => 'الأحد', 'Mon' => 'الإثنين', 'Tue' => 'الثلاثاء', 'Wed' => 'الأربعاء', 'Thu' => 'الخميس', 'Fri' => 'الجمعة', 'Sat' => 'السبت'];

    /** Render a stored UTC instant into $tz. Returns date/time/weekday/offset strings. */
    public static function renderInTz($utc, $tz, $lang = '') {
        $tz = self::validTz($tz) ? $tz : self::bizTz();
        $dt = new \DateTime((string) $utc, new \DateTimeZone('UTC'));
        $dt->setTimezone(new \DateTimeZone($tz));
        $ar = stripos((string) $lang, 'arab') === 0 || (string) $lang === 'arabic';
        $wd = $dt->format('D');
        $weekday = $ar ? (self::$arWeek[$wd] ?? $wd) : $dt->format('l');
        return [
            'date' => $dt->format('d/m/Y'),
            'time' => $dt->format('g:i A'),
            'weekday' => $weekday,
            'datetime' => $dt->format('Y-m-d H:i'),
            'tz' => $tz,
        ];
    }

    /* --------------------------------------------------------- create / edit */

    /**
     * Record an appointment and (re)build its reminder schedule. $startUtc is 'Y-m-d H:i:s' UTC.
     * Returns ['success'=>bool,'id'=>int,'error'=>?]. Used by both the admin page and detection.
     */
    public static function create($phone, $clientId, $title, $startUtc, $clientTz, $source, $createdBy = 0, $notes = '') {
        $phone = preg_replace('/\D/', '', (string) $phone);
        if ($phone === '') {
            return ['success' => false, 'error' => 'No phone number'];
        }
        if (!self::futureEnough($startUtc)) {
            return ['success' => false, 'error' => 'The appointment time must be in the future'];
        }
        $clientTz = self::validTz($clientTz) ? $clientTz : self::clientTz($clientId, $phone);
        $id = DB::table('mod_bbwa_appointments')->insertGetId([
            'phone' => $phone,
            'client_id' => (int) $clientId ?: null,
            'title' => mb_substr(trim((string) $title) ?: 'Appointment', 0, 191),
            'starts_at' => $startUtc,
            'client_tz' => $clientTz,
            'biz_tz' => self::bizTz(),
            'status' => 'scheduled',
            'source' => in_array($source, ['ai', 'manual'], true) ? $source : 'manual',
            'notes' => (string) $notes,
            'created_by' => (int) $createdBy ?: null,
            'created_at' => date('Y-m-d H:i:s'),
            'updated_at' => date('Y-m-d H:i:s'),
        ]);
        self::buildReminders((int) $id, $startUtc);
        return ['success' => true, 'id' => (int) $id];
    }

    /** Move an existing appointment to a new UTC instant and rebuild its pending reminders. */
    public static function reschedule($apptId, $startUtc) {
        $apptId = (int) $apptId;
        $appt = DB::table('mod_bbwa_appointments')->where('id', $apptId)->first();
        if (!$appt) {
            return ['success' => false, 'error' => 'Appointment not found'];
        }
        if (!self::futureEnough($startUtc)) {
            return ['success' => false, 'error' => 'The new time must be in the future'];
        }
        DB::table('mod_bbwa_appointments')->where('id', $apptId)->update(['starts_at' => $startUtc, 'status' => 'scheduled', 'updated_at' => date('Y-m-d H:i:s')]);
        self::buildReminders($apptId, $startUtc);
        return ['success' => true, 'id' => $apptId];
    }

    public static function setStatus($apptId, $status) {
        if (!in_array($status, ['scheduled', 'done', 'cancelled'], true)) {
            return ['success' => false, 'error' => 'Bad status'];
        }
        DB::table('mod_bbwa_appointments')->where('id', (int) $apptId)->update(['status' => $status, 'updated_at' => date('Y-m-d H:i:s')]);
        if ($status !== 'scheduled') {
            // drop any reminder that has not gone out yet
            DB::table('mod_bbwa_appt_reminders')->where('appt_id', (int) $apptId)->where('status', 'pending')->update(['status' => 'skipped']);
        }
        return ['success' => true];
    }

    public static function delete($apptId) {
        DB::table('mod_bbwa_appt_reminders')->where('appt_id', (int) $apptId)->delete();
        DB::table('mod_bbwa_appointments')->where('id', (int) $apptId)->delete();
        return ['success' => true];
    }

    private static function futureEnough($startUtc) {
        $start = strtotime((string) $startUtc . ' UTC');
        if ($start === false) {
            return false;
        }
        $now = time();
        return $start > $now && $start < $now + self::HORIZON_DAYS * 86400;
    }

    /**
     * Rebuild the reminder rows for an appointment. Offsets already in the past at build time are
     * marked 'skipped' (we never send "in 1 hour" when it is 40 minutes away); the rest are pending.
     */
    private static function buildReminders($apptId, $startUtc) {
        DB::table('mod_bbwa_appt_reminders')->where('appt_id', (int) $apptId)->where('status', 'pending')->delete();
        $start = strtotime((string) $startUtc . ' UTC');
        $ownerSet = self::ownerNumber() !== '';
        foreach (self::TARGETS as $target) {
            if ($target === 'owner' && !$ownerSet) {
                continue;
            }
            foreach (self::OFFSETS as $off) {
                $dueTs = $start - $off * 60;
                $due = gmdate('Y-m-d H:i:s', $dueTs);
                $status = $dueTs <= time() ? 'skipped' : 'pending';
                // keep the unique key intact across rebuilds: replace any stale row for this rung
                DB::table('mod_bbwa_appt_reminders')->updateOrInsert(
                    ['appt_id' => (int) $apptId, 'target' => $target, 'offset_min' => $off],
                    ['due_at' => $due, 'status' => $status, 'sent_at' => null]
                );
            }
        }
    }

    /* --------------------------------------------------------------- sending */

    /** Cron entry (every 5 minutes): send every reminder now due. Never throws. */
    public static function processDue() {
        try {
            if (!self::isEnabled() || !self::tablesReady() || WAConfig::get('sends_paused')) {
                return;
            }
            $now = gmdate('Y-m-d H:i:s');
            $rows = DB::table('mod_bbwa_appt_reminders')
                ->where('status', 'pending')->where('due_at', '<=', $now)
                ->orderBy('due_at')->limit(300)->get();
            foreach ($rows as $r) {
                $appt = DB::table('mod_bbwa_appointments')->where('id', (int) $r->appt_id)->first();
                if (!$appt || $appt->status !== 'scheduled' || strtotime((string) $appt->starts_at . ' UTC') <= time()) {
                    // appointment gone, cancelled, or already started — nothing useful to send
                    DB::table('mod_bbwa_appt_reminders')->where('id', (int) $r->id)->update(['status' => 'skipped']);
                    continue;
                }
                // claimed before sending, so overlapping cron runs cannot send it twice
                if (!DB::table('mod_bbwa_appt_reminders')->where('id', (int) $r->id)->where('status', 'pending')->update(['status' => 'sending'])) {
                    continue;
                }
                $sent = self::sendReminder($appt, (string) $r->target, (int) $r->offset_min);
                DB::table('mod_bbwa_appt_reminders')->where('id', (int) $r->id)->update([
                    'status' => $sent ? 'sent' : 'failed',
                    'sent_at' => $sent ? date('Y-m-d H:i:s') : null,
                ]);
            }
        } catch (\Throwable $e) {
            logActivity('BIGBANG WhatsApp appointments cron error: ' . $e->getMessage());
        }
    }

    private static function offsetPhrase($off, $ar) {
        if ($ar) {
            if ($off >= 60) {
                return 'ساعة';
            }
            return $off . ' دقيقة';
        }
        if ($off >= 60) {
            return '1 hour';
        }
        return $off . ' minutes';
    }

    private static function sendReminder($appt, $target, $off) {
        $title = trim(html_entity_decode((string) $appt->title, ENT_QUOTES, 'UTF-8')) ?: 'Appointment';
        if ($target === 'owner') {
            $to = self::ownerNumber();
            if ($to === '') {
                return false;
            }
            $c = self::renderInTz($appt->starts_at, self::bizTz());
            $cl = self::renderInTz($appt->starts_at, (string) $appt->client_tz);
            $lines = [
                '⏰ Appointment reminder',
                '',
                '👤 ' . self::displayName((int) $appt->client_id, (string) $appt->phone),
                '📌 ' . $title,
                '🗓 ' . $c['weekday'] . ' ' . $c['date'],
                '🕐 ' . $c['time'] . ' (' . $c['tz'] . ')',
            ];
            if ($cl['tz'] !== $c['tz']) {
                $lines[] = '🌍 ' . $cl['time'] . ' (customer time)';
            }
            $lines[] = '⏳ Starts in ' . self::offsetPhrase($off, false);
            $text = implode("\n", $lines);
            $recipient = ['id' => 0, 'phone' => $to, 'name' => 'Owner', 'language' => 'english'];
        } else {
            $to = preg_replace('/\D/', '', (string) $appt->phone);
            if ($to === '' || WAPhone::isOurs($to)) {
                return false;
            }
            $lang = self::clientLang((int) $appt->client_id);
            $ar = stripos($lang, 'arab') === 0 || $lang === 'arabic';
            $r = self::renderInTz($appt->starts_at, (string) $appt->client_tz, $lang);
            $company = WAConfig::company();
            if ($ar) {
                $text = implode("\n", [
                    '⏰ تذكير بموعدك مع ' . $company,
                    '',
                    '📌 ' . $title,
                    '🗓 ' . $r['weekday'] . ' ' . $r['date'],
                    '🕐 ' . $r['time'] . ' (بتوقيتك)',
                    '⏳ يبدأ خلال ' . self::offsetPhrase($off, true),
                    '',
                    'بانتظارك. لأي تعديل راسلنا هنا.',
                ]);
            } else {
                $text = implode("\n", [
                    '⏰ Reminder: your appointment with ' . $company,
                    '',
                    '📌 ' . $title,
                    '🗓 ' . $r['weekday'] . ' ' . $r['date'],
                    '🕐 ' . $r['time'] . ' (your time)',
                    '⏳ Starts in ' . self::offsetPhrase($off, false),
                    '',
                    'We look forward to it. Message us here to reschedule.',
                ]);
            }
            $recipient = self::clientRecipient((int) $appt->client_id, $to);
        }

        // owner copies carry another customer's details; 'monitor' keeps them out of the AI agent's context
        $source = $target === 'owner' ? 'monitor' : 'appointment';
        // Prefer an approved template when one is configured (works outside the 24h window);
        // otherwise fall back to free text, which Meta only delivers inside an open window.
        $tpl = self::reminderTemplate();
        if ($tpl) {
            $params = self::templateParams($appt, $target, $off, $title);
            $res = WAMessenger::sendTemplate($recipient, $tpl, $params, [
                'type' => 'support', 'source' => $source, 'match_language' => true,
            ]);
            if (($res['outcome'] ?? '') === 'sent') {
                return true;
            }
            // if the template send failed for a reason other than approval/window, give up quietly
        }
        $res = WAMessenger::sendText($recipient, $text, ['type' => 'support', 'source' => $source]);
        return ($res['outcome'] ?? '') === 'sent';
    }

    /** The configured, APPROVED reminder template object, or null when none is ready. */
    private static function reminderTemplate() {
        $key = trim((string) WAConfig::get('appt_reminder_template'));
        if ($key === '') {
            return null;
        }
        $tpl = WATemplates::findByKey($key);
        return ($tpl && $tpl->status === 'APPROVED') ? $tpl : null;
    }

    /**
     * Positional params for the reminder template body (3 variables, to stay under Meta's
     * variable-to-text ratio): {{1}} subject/name, {{2}} full "when" (day + date + time + zone),
     * {{3}} how soon. Everything else in the template is fixed text.
     */
    private static function templateParams($appt, $target, $off, $title) {
        if ($target === 'owner') {
            $c = self::renderInTz($appt->starts_at, self::bizTz());
            $cl = self::renderInTz($appt->starts_at, (string) $appt->client_tz);
            $when = $c['weekday'] . ' ' . $c['date'] . ' — ' . $c['time'] . ' (' . $c['tz'] . ')';
            if ($cl['tz'] !== $c['tz']) {
                $when .= ', ' . $cl['time'] . ' customer time';
            }
            return ['body' => [
                '1' => self::displayName((int) $appt->client_id, (string) $appt->phone) . ' — ' . $title,
                '2' => $when,
                '3' => self::offsetPhrase($off, false),
            ]];
        }
        $lang = self::clientLang((int) $appt->client_id);
        $ar = stripos($lang, 'arab') === 0 || $lang === 'arabic';
        $r = self::renderInTz($appt->starts_at, (string) $appt->client_tz, $lang);
        $company = WAConfig::company();
        $when = $r['weekday'] . ' ' . $r['date'] . ' — ' . $r['time'] . ($ar ? ' بتوقيتك' : ' (your time)');
        return ['body' => [
            '1' => $ar ? ('موعدك مع ' . $company . ' — ' . $title) : ('Your appointment with ' . $company . ' — ' . $title),
            '2' => $when,
            '3' => self::offsetPhrase($off, $ar),
        ]];
    }

    private static function displayName($clientId, $phone) {
        $clientId = (int) $clientId;
        if ($clientId > 0) {
            try {
                $c = DB::table('tblclients')->where('id', $clientId)->first(['firstname', 'lastname', 'companyname']);
            } catch (\Throwable $e) {
                $c = null;
            }
            if ($c) {
                $name = trim(html_entity_decode(trim((string) $c->firstname . ' ' . (string) $c->lastname), ENT_QUOTES, 'UTF-8'));
                if ((string) $c->companyname !== '') {
                    $name = $name !== '' ? $name . ' (' . html_entity_decode((string) $c->companyname, ENT_QUOTES, 'UTF-8') . ')' : html_entity_decode((string) $c->companyname, ENT_QUOTES, 'UTF-8');
                }
                if ($name !== '') {
                    return $name;
                }
            }
        }
        return '+' . $phone;
    }

    private static function clientLang($clientId) {
        $clientId = (int) $clientId;
        if ($clientId <= 0) {
            return '';
        }
        try {
            return (string) DB::table('tblclients')->where('id', $clientId)->value('language');
        } catch (\Throwable $e) {
            return '';
        }
    }

    private static function clientRecipient($clientId, $phone) {
        $clientId = (int) $clientId;
        if ($clientId > 0) {
            try {
                $c = DB::table('tblclients')->where('id', $clientId)->first(['id', 'firstname', 'lastname', 'companyname', 'email', 'language']);
            } catch (\Throwable $e) {
                $c = null;
            }
            if ($c) {
                return [
                    'id' => (int) $c->id, 'phone' => (string) $phone,
                    'firstname' => (string) $c->firstname, 'lastname' => (string) $c->lastname,
                    'company' => (string) $c->companyname, 'email' => (string) $c->email, 'language' => (string) $c->language,
                ];
            }
        }
        return ['id' => 0, 'phone' => (string) $phone];
    }

    /* ------------------------------------------------------------- detection */

    /** Called from the webhook after an inbound message is stored. Gated and never throws. */
    public static function detectFromConversation($phone, $clientId) {
        try {
            if (!self::isEnabled() || !WAAssist::isConfigured() || !self::tablesReady()) {
                return;
            }
            $phone = preg_replace('/\D/', '', (string) $phone);
            if ($phone === '' || WAPhone::isOurs($phone) || WABlacklist::isBlacklisted($phone)) {
                return;
            }
            $history = self::recentMessages($phone, 14);
            if (!$history) {
                return;
            }
            $joined = mb_strtolower(implode("\n", array_map(function ($h) { return $h['text']; }, $history)));
            if (!self::looksScheduley($joined)) {
                return;
            }
            $appt = self::extract($history, $phone, $clientId);
            if (!$appt) {
                return;
            }
            self::upsertFromDetection($phone, (int) $clientId, $appt);
        } catch (\Throwable $e) {
            logActivity('BIGBANG WhatsApp appointment detection error: ' . $e->getMessage());
        }
    }

    private static function looksScheduley($text) {
        $cues = [
            'موعد', 'اجتماع', 'لقاء', 'نلتقي', 'نتقابل', 'مكالمة', 'اتصال', 'نتصل', 'زيارة', 'ميعاد', 'توقيت',
            'الساعة', 'صباح', 'مساء', 'ظهر', 'بكرة', 'بكره', 'غدا', 'غداً', 'اليوم', 'السبت', 'الاحد', 'الأحد',
            'الاثنين', 'الإثنين', 'الثلاثاء', 'الاربعاء', 'الأربعاء', 'الخميس', 'الجمعة',
            'appointment', 'meeting', 'schedule', 'booking', 'book ', 'call ', 'zoom', 'meet', 'tomorrow', 'today',
            'monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday', 'sunday', ' am', ' pm', 'o\'clock',
        ];
        foreach ($cues as $c) {
            if (mb_strpos($text, $c) !== false) {
                return true;
            }
        }
        // a bare time like 3:30 or 15:00
        return (bool) preg_match('/\b\d{1,2}\s*[:．.]\s*\d{2}\b/u', $text);
    }

    private static function recentMessages($phone, $limit) {
        $rows = [];
        try {
            foreach (DB::table('mod_bbwa_inbound')->where('phone_number', (string) $phone)
                         ->whereNotNull('message_text')->where('message_text', '!=', '')
                         ->orderBy('received_at', 'desc')->limit($limit)->get(['message_text', 'received_at']) as $r) {
                $rows[] = ['role' => 'customer', 'text' => (string) $r->message_text, 'ts' => (string) $r->received_at];
            }
            foreach (DB::table('mod_bbwa_logs')->where('phone_number', (string) $phone)
                         ->whereIn('status', ['sent', 'delivered', 'read'])->where('source', '!=', 'monitor')
                         ->whereNotNull('message_text')->where('message_text', '!=', '')
                         ->orderBy('sent_at', 'desc')->limit($limit)->get(['message_text', 'sent_at']) as $r) {
                $rows[] = ['role' => 'us', 'text' => (string) $r->message_text, 'ts' => (string) $r->sent_at];
            }
        } catch (\Throwable $e) {
            return [];
        }
        usort($rows, function ($a, $b) { return strcmp((string) $a['ts'], (string) $b['ts']); });
        return array_slice($rows, -$limit);
    }

    /** Ask the model for a mutually-confirmed appointment. Returns null when there is none. */
    private static function extract(array $history, $phone, $clientId) {
        $clientTz = self::clientTz($clientId, $phone);
        $bizTz = self::bizTz();
        $nowClient = self::renderInTz(gmdate('Y-m-d H:i:s'), $clientTz);
        $nowBiz = self::renderInTz(gmdate('Y-m-d H:i:s'), $bizTz);
        $lines = [];
        foreach ($history as $h) {
            $who = $h['role'] === 'customer' ? 'Customer' : 'Us';
            $t = trim(preg_replace('/\s+/u', ' ', (string) $h['text']));
            if ($t !== '') {
                $lines[] = $who . ': ' . $t;
            }
        }
        $system = "You read a WhatsApp conversation between our business (\"Us\") and a customer and decide whether a SPECIFIC appointment has been MUTUALLY AGREED.\n"
            . "Now:\n- Customer local time (" . $clientTz . "): " . $nowClient['datetime'] . " (" . $nowClient['weekday'] . ")\n"
            . "- Business local time (" . $bizTz . "): " . $nowBiz['datetime'] . "\n\n"
            . "Report an appointment ONLY when BOTH sides clearly agreed on a specific day AND a specific clock time (a call, meeting or visit). "
            . "If it is still being proposed, only a day without a time, vague (\"soon\", \"next week\"), or declined, report none.\n"
            . "Resolve relative dates (\"tomorrow\", \"Sunday\", \"after 3\") against the CUSTOMER local time above.\n"
            . "Timezone: unless a party explicitly named a timezone or city, the agreed clock time is in the CUSTOMER's timezone (" . $clientTz . "). If a party named one, use that IANA zone.\n"
            . "Respond with STRICT JSON and nothing else:\n"
            . "{\"found\":true,\"date\":\"YYYY-MM-DD\",\"time\":\"HH:MM\",\"tz\":\"IANA\",\"title\":\"short purpose\",\"confidence\":0.0}\n"
            . "or {\"found\":false}. 'time' is 24-hour. Keep 'title' under 6 words in the conversation's language.";
        $user = "Conversation (oldest first):\n" . implode("\n", $lines);
        $r = WAAssist::complete($system, [['role' => 'user', 'content' => $user]], 300);
        if (empty($r['success'])) {
            return null;
        }
        $data = self::jsonFrom((string) ($r['text'] ?? ''));
        if (!is_array($data) || empty($data['found'])) {
            return null;
        }
        $date = trim((string) ($data['date'] ?? ''));
        $time = trim((string) ($data['time'] ?? ''));
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) || !preg_match('/^\d{1,2}:\d{2}$/', $time)) {
            return null;
        }
        $conf = isset($data['confidence']) ? (float) $data['confidence'] : 1.0;
        if ($conf < 0.6) {
            return null;
        }
        $tz = trim((string) ($data['tz'] ?? ''));
        if (!self::validTz($tz)) {
            $tz = $clientTz;
        }
        return [
            'start_utc' => self::localToUtc($date . ' ' . $time, $tz),
            'tz' => $tz,
            'title' => mb_substr(trim((string) ($data['title'] ?? 'Appointment')) ?: 'Appointment', 0, 191),
        ];
    }

    private static function jsonFrom($text) {
        $text = (string) $text;
        if (preg_match('/\{.*\}/s', $text, $m)) {
            $d = json_decode($m[0], true);
            if (is_array($d)) {
                return $d;
            }
        }
        return null;
    }

    /**
     * Turn a detected appointment into a stored one. One appointment per phone per customer-local
     * day: if one already exists that day we refine its time (and rebuild reminders) instead of
     * creating a duplicate — so "3pm" then "let's say 3:30" updates the same row.
     */
    private static function upsertFromDetection($phone, $clientId, array $appt) {
        if (!self::futureEnough($appt['start_utc'])) {
            return;
        }
        $tz = $appt['tz'];
        $newDay = self::renderInTz($appt['start_utc'], $tz)['date'];
        $existing = DB::table('mod_bbwa_appointments')->where('phone', $phone)->where('status', 'scheduled')->get();
        foreach ($existing as $row) {
            $rowDay = self::renderInTz($row->starts_at, (string) ($row->client_tz ?: $tz))['date'];
            if ($rowDay !== $newDay) {
                continue;
            }
            // same day already booked for this number — update the time if it moved
            if (abs(strtotime((string) $row->starts_at . ' UTC') - strtotime($appt['start_utc'] . ' UTC')) >= 60) {
                self::reschedule((int) $row->id, $appt['start_utc']);
                logActivity('BIGBANG WhatsApp: updated appointment #' . (int) $row->id . ' for +' . $phone . ' to ' . $appt['start_utc'] . ' UTC (from conversation)');
            }
            return;
        }
        $res = self::create($phone, $clientId, $appt['title'], $appt['start_utc'], $tz, 'ai');
        if (!empty($res['success'])) {
            logActivity('BIGBANG WhatsApp: new appointment #' . (int) $res['id'] . ' detected for +' . $phone
                . ' — ' . $appt['title'] . ' @ ' . $appt['start_utc'] . ' UTC (' . $tz . ')');
        }
    }

    private static function tablesReady() {
        try {
            return DB::schema()->hasTable('mod_bbwa_appointments') && DB::schema()->hasTable('mod_bbwa_appt_reminders');
        } catch (\Throwable $e) {
            return false;
        }
    }

    /* ---------------------------------------------------------------- queries */

    /** Count of reminders for an appointment, grouped sent/pending, for the admin list. */
    public static function reminderSummary($apptId) {
        $out = ['sent' => 0, 'pending' => 0, 'failed' => 0, 'skipped' => 0, 'total' => 0];
        foreach (DB::table('mod_bbwa_appt_reminders')->where('appt_id', (int) $apptId)->get(['status']) as $r) {
            $out['total']++;
            $k = (string) $r->status;
            if (isset($out[$k])) {
                $out[$k]++;
            }
        }
        return $out;
    }
}
