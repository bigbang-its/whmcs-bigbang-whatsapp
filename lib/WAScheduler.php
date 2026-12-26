<?php
namespace BigbangWA;

use WHMCS\Database\Capsule as DB;

class WAScheduler {

    // Nearest deadline first: with one reminder per client per day, the most urgent must win.
    const REMINDER_DAYS = [1, 3, 15, 30];
    // Renewal reminders (domains + services) go out on this ladder before the due date.
    const RENEWAL_REMINDER_DAYS = [1, 3, 7, 15, 30, 60];
    // Overdue invoice reminders: days AFTER the due date (freshest first, one rung per day).
    const OVERDUE_REMINDER_DAYS = [1, 3, 7, 14, 30];

    /**
     * At most this many automated reminders reach one client in a day, across invoices, domains
     * and services together. Without it a client with three things falling due on the same day
     * gets three WhatsApp messages at once. 0 removes the cap.
     */
    const DAILY_CAP_PER_CLIENT = 1;

    // automation key => [label, preference type, extra placeholders offered in the settings form]
    const AUTOMATIONS = [
        'welcome' => ['Welcome message on new client signup', 'support', []],
        'invoice' => ['Invoice due reminders (30/15/3/1 days)', 'invoice', ['{service}', '{invoice}', '{amount}', '{duedate}', '{days}']],
        'overdue' => ['Overdue invoice reminders (1/3/7/14/30 days after due)', 'invoice', ['{service}', '{invoice}', '{amount}', '{duedate}', '{days}']],
        'domain'  => ['Domain expiry reminders (60/30/15/7/3/1 days)', 'renewal', ['{domain}', '{expirydate}', '{days}']],
        'service' => ['Service expiry reminders (60/30/15/7/3/1 days)', 'renewal', ['{service}', '{domain}', '{duedate}', '{days}']],
    ];

    /** Due scheduled campaigns start, and campaigns still in "sending" continue. */
    public static function processCampaigns($budgetSeconds = 200) {
        if (WAConfig::get('sends_paused')) {
            return;
        }
        $deadline = time() + $budgetSeconds;
        $ids = DB::table('mod_bbwa_campaigns')
            ->where(function ($q) {
                $q->where(function ($s) {
                    $s->where('status', 'scheduled')->whereNotNull('schedule_time')->where('schedule_time', '<=', date('Y-m-d H:i:s'));
                })->orWhere('status', 'sending');
            })
            ->orderBy('id')->pluck('id')->all();

        foreach ($ids as $id) {
            $left = $deadline - time();
            if ($left < 15) {
                break;
            }
            $r = WACampaign::sendNow($id, $left - 10);
            if (!$r['success']) {
                // a scheduled campaign that cannot start must not retry forever
                $updated = DB::table('mod_bbwa_campaigns')->where('id', $id)->where('status', 'scheduled')->update(['status' => 'failed']);
                if ($updated) {
                    logActivity("BIGBANG WhatsApp: scheduled campaign #{$id} could not start — " . $r['error']);
                }
            }
        }
    }

    private static function automation($key) {
        if (!WAConfig::isOn('auto_' . $key) || !WAConfig::isConfigured()) {
            return null;
        }
        $template = WATemplates::findByKey(WAConfig::get('auto_' . $key . '_template'));
        if (!$template || $template->status !== 'APPROVED') {
            return null;
        }
        return [$template, json_decode(WAConfig::get('auto_' . $key . '_params', '{}'), true) ?: []];
    }

    private static function recipientFrom($client, $phone = null) {
        return [
            'id' => (int) $client->client_id,
            'phone' => $phone !== null ? $phone : self::phoneOf($client),
            'firstname' => $client->firstname,
            'lastname' => $client->lastname,
            'company' => $client->companyname,
            'email' => $client->email,
            'language' => $client->language,
        ];
    }

    /**
     * Every automated message resolves its destination here: the client's dedicated WhatsApp
     * number when they have filled one in, otherwise the account phone number.
     */
    private static function phoneOf($client) {
        $id = (int) ($client->client_id ?? 0);
        return WAPhone::forClient(
            (object) ['id' => $id, 'phonenumber' => $client->phonenumber ?? '', 'country' => $client->country ?? null],
            $id ? WAPhone::field($id) : '',
            WAConfig::defaultCountryCode()
        );
    }

    /**
     * Meta is telling us this particular number cannot receive the message — not that the message
     * or the account is wrong. The client's other number may still reach them.
     * 131026 message undeliverable · 1013 recipient is not a WhatsApp user.
     */
    private static function numberUnreachable(array $r) {
        $code = (string) ($r['error_code'] ?? '');
        return strpos($code, '131026') === 0 || strpos($code, '1013') === 0;
    }

    /** The other number on this client's record, normalised, or '' when there is only one. */
    private static function altPhoneOf($client, $used) {
        $id = (int) ($client->client_id ?? 0);
        $code = WAConfig::defaultCountryCode();
        $candidates = [];
        if ($id) {
            $candidates[] = WAPhone::field($id);
        }
        $candidates[] = $client->phonenumber ?? '';
        foreach ($candidates as $raw) {
            if (trim((string) $raw) === '') {
                continue;
            }
            $n = WAFilters::normalizePhone($raw, $client->country ?? null, $code);
            if ($n !== '' && $n !== $used && strlen($n) >= 7 && !WAPhone::isOurs($n)) {
                return $n;
            }
        }
        return '';
    }

    /**
     * One automated send, with a single retry on the client's other number when Meta says the
     * first one cannot receive WhatsApp — the landline case the dedicated field exists for,
     * seen from the other side. Nothing extra is spent when the first number works.
     */
    private static function sendWithFallback($client, array $auto, array $opts) {
        $primary = self::phoneOf($client);
        $r = WAMessenger::sendTemplate(self::recipientFrom($client, $primary), $auto[0], $auto[1], $opts);
        if ($r['outcome'] === 'sent' || !self::numberUnreachable($r)) {
            return $r;
        }
        $alt = self::altPhoneOf($client, $primary);
        if ($alt === '') {
            return $r;
        }
        logActivity(sprintf('BIGBANG WhatsApp: %s could not receive the message (%s) — trying %s',
            $primary, (string) ($r['error_code'] ?? '?'), $alt), (int) $client->client_id);
        return WAMessenger::sendTemplate(self::recipientFrom($client, $alt), $auto[0], $auto[1], $opts);
    }

    const CLIENT_COLUMNS = ['tblclients.id as client_id', 'tblclients.firstname', 'tblclients.lastname', 'tblclients.companyname', 'tblclients.email',
        'tblclients.phonenumber', 'tblclients.country', 'tblclients.language', 'tblclients.currency'];

    private static function portalHost() {
        return (string) preg_replace('#^https?://#i', '', WAFacts::portalUrl());
    }

    public static function sendWelcome($clientId) {
        if (WAConfig::get('sends_paused')) {
            return;
        }
        $auto = self::automation('welcome');
        if (!$auto) {
            return;
        }
        $client = DB::table('tblclients')->where('id', (int) $clientId)->first(self::CLIENT_COLUMNS);
        if (!$client || self::phoneOf($client) === '') {
            return;
        }
        $portal = self::portalHost();
        $r = self::sendWithFallback($client, $auto, ['type' => 'support', 'source' => 'welcome', 'match_language' => true, 'context' => ['portal' => $portal]]);
        if (($r['outcome'] ?? '') === 'sent') {
            self::monitorCopy($client, $auto, 'support', ['portal' => $portal]);
        }
    }

    /** client id => reminders already delivered today, counted once per cron run. */
    private static $sentToday = null;

    private static function sentTodayCount($clientId) {
        if (self::$sentToday === null) {
            self::$sentToday = DB::table('mod_bbwa_reminders')
                ->whereRaw('DATE(sent_at) = ?', [date('Y-m-d')])
                ->groupBy('client_id')
                ->pluck(DB::raw('COUNT(*)'), 'client_id')->all();
        }
        return (int) (self::$sentToday[(int) $clientId] ?? 0);
    }

    private static function noteSentToday($clientId) {
        self::sentTodayCount($clientId);
        self::$sentToday[(int) $clientId] = self::sentTodayCount($clientId) + 1;
    }

    public static function processReminders() {
        if (WAConfig::get('sends_paused')) {
            logActivity('BIGBANG WhatsApp: automated reminders skipped — sending is paused');
            return;
        }
        self::$sentToday = null;
        // One rung at a time across all three sources. Running a whole ladder before the next one
        // would let an invoice 30 days out spend the client's single daily slot while a domain
        // expiring tomorrow is held — and a held rung never comes back, the ladder has no day 0.
        foreach (self::RENEWAL_REMINDER_DAYS as $days) {
            if (in_array($days, self::REMINDER_DAYS, true)) {
                self::invoiceReminders($days);
            }
            self::domainReminders($days);
            self::serviceReminders($days);
        }
        // Overdue invoices: a separate ladder counted in days AFTER the due date. Runs after the
        // upcoming reminders so a notice about something already late does not spend a client's one
        // daily slot ahead of a reminder for something still payable on time.
        foreach (self::OVERDUE_REMINDER_DAYS as $days) {
            self::overdueReminders($days);
        }
    }

    private static function remind($type, $itemId, $days, $client, array $auto, $prefType, array $context, $cycle = null) {
        $cycle = $cycle !== null ? (string) $cycle : '';
        if (DB::table('mod_bbwa_reminders')->where('reminder_type', $type)->where('item_id', $itemId)->where('days_before', $days)->where('cycle_key', $cycle)->exists()) {
            return;
        }
        $clientId = (int) $client->client_id;
        if (self::DAILY_CAP_PER_CLIENT > 0 && self::sentTodayCount($clientId) >= self::DAILY_CAP_PER_CLIENT) {
            // never silently: the ladder will not come back to this exact day, so say what was held
            logActivity(sprintf(
                'BIGBANG WhatsApp: held the %s reminder (%s days, item #%d) — this client already had %d message(s) today',
                $type, $days, (int) $itemId, self::sentTodayCount($clientId)
            ), $clientId);
            return;
        }
        // the unit travels inside the parameter, not in the template text, because Arabic agreement
        // changes with the number; the phrase follows the language the message is really sent in
        $forceLang = strpos((string) $type, 'invoice') === 0 ? (string) WAConfig::get('invoice_language') : '';
        $sendLang = $forceLang !== '' ? $forceLang : (string) ($client->language ?? '');
        $fullContext = $context + [
            'days' => (string) $days,
            'days_phrase' => WAFacts::daysPhrase($days, $sendLang),
            'portal' => self::portalHost(),
        ];
        // claimed before sending, so an overlapping cron run can never send the same reminder twice
        $key = ['reminder_type' => $type, 'item_id' => $itemId, 'days_before' => $days, 'cycle_key' => $cycle];
        try {
            DB::table('mod_bbwa_reminders')->insert($key + ['client_id' => $clientId, 'sent_at' => date('Y-m-d H:i:s')]);
        } catch (\Exception $e) {
            return;
        }
        $r = self::sendWithFallback($client, $auto, [
            'type' => $prefType,
            'source' => $type . '_reminder',
            'match_language' => true,
            'force_language' => $forceLang,
            'context' => $fullContext,
        ]);
        if ($r['outcome'] === 'sent') {
            self::noteSentToday($clientId);
            self::monitorCopy($client, $auto, $prefType, $fullContext, $forceLang);
        } else {
            DB::table('mod_bbwa_reminders')->where($key)->delete();
        }
    }

    /**
     * A copy of every automated message is also delivered to the monitoring number
     * when one is set (WAConfig 'monitor_copy_number'). It carries the client's own data and
     * language so it mirrors exactly what the client received. Never sent to the client's own
     * number, and blank disables it.
     */
    private static function monitorCopy($client, array $auto, $prefType, array $context, $forceLang = '') {
        $num = preg_replace('/\D/', '', (string) WAConfig::get('monitor_copy_number'));
        if ($num === '') {
            return;
        }
        $clientPhone = self::phoneOf($client);
        if ($num === $clientPhone) {
            return;
        }
        $rec = self::recipientFrom($client);
        $rec['id'] = 0;
        $rec['phone'] = $num;
        WAMessenger::sendTemplate($rec, $auto[0], $auto[1], [
            'type' => 'support',
            'source' => 'monitor',
            'match_language' => true,
            'force_language' => $forceLang,
            'context' => $context,
        ]);
    }

    private static function money($amount, $currencyId) {
        return WAFacts::money($amount, $currencyId);
    }

    private static function invoiceReminders($days) {
        if (!($auto = self::automation('invoice'))) {
            return;
        }
        {
            $rows = DB::table('tblinvoices')->join('tblclients', 'tblinvoices.userid', '=', 'tblclients.id')
                ->where('tblinvoices.status', 'Unpaid')
                ->whereRaw('DATE(tblinvoices.duedate) = ?', [date('Y-m-d', strtotime("+{$days} days"))])
                ->whereRaw(WAPhone::hasNumberSql())
                ->get(array_merge(self::CLIENT_COLUMNS, ['tblinvoices.id', 'tblinvoices.invoicenum', 'tblinvoices.total', 'tblinvoices.duedate']));
            foreach ($rows as $inv) {
                self::remind('invoice', (int) $inv->id, $days, $inv, $auto, 'invoice', [
                    'invoice' => (string) ($inv->invoicenum ?: $inv->id),
                    // for a template whose URL button points at viewinvoice.php?id= — the internal
                    // id, which differs from the printed number on some invoices
                    'invoice_id' => (string) $inv->id,
                    // a short, human service name taken from the invoice's own line items
                    'service' => self::invoiceService((int) $inv->id),
                    'amount' => self::money(WAFacts::balance((int) $inv->id, $inv->total), $inv->currency),
                    'duedate' => WAFacts::date($inv->duedate),
                ], date('Y-m-d', strtotime((string) $inv->duedate)));
            }
        }
    }

    private static function overdueReminders($days) {
        if (!($auto = self::automation('overdue'))) {
            return;
        }
        {
            $rows = DB::table('tblinvoices')->join('tblclients', 'tblinvoices.userid', '=', 'tblclients.id')
                ->where('tblinvoices.status', 'Unpaid')
                ->whereRaw('DATE(tblinvoices.duedate) = ?', [date('Y-m-d', strtotime("-{$days} days"))])
                ->whereRaw(WAPhone::hasNumberSql())
                ->get(array_merge(self::CLIENT_COLUMNS, ['tblinvoices.id', 'tblinvoices.invoicenum', 'tblinvoices.total', 'tblinvoices.duedate']));
            foreach ($rows as $inv) {
                self::remind('invoice_overdue', (int) $inv->id, $days, $inv, $auto, 'invoice', [
                    'invoice' => (string) ($inv->invoicenum ?: $inv->id),
                    'invoice_id' => (string) $inv->id,
                    'service' => self::invoiceService((int) $inv->id),
                    'amount' => self::money(WAFacts::balance((int) $inv->id, $inv->total), $inv->currency),
                    'duedate' => WAFacts::date($inv->duedate),
                ], date('Y-m-d', strtotime((string) $inv->duedate)));
            }
        }
    }

    /**
     * A short, human service name for an invoice, taken from its line items. An invoice can carry
     * several items (and fee/discount lines), so we take the first real service line, strip the
     * "N x " quantity, the trailing "@ price", the date range and any detail lines, and when more
     * than one distinct service is billed we append "+N". Never empty — falls back gracefully.
     */
    private static function invoiceService($invoiceId) {
        try {
            $items = DB::table('tblinvoiceitems')->where('invoiceid', (int) $invoiceId)
                ->orderBy('id')->pluck('description')->all();
        } catch (\Throwable $e) {
            return 'your service';
        }
        $clean = [];
        $firstRaw = '';
        foreach ($items as $d) {
            $d = trim(html_entity_decode((string) $d, ENT_QUOTES, 'UTF-8'));
            if ($d === '') {
                continue;
            }
            $d = trim(preg_split('/\r?\n/', $d)[0]);           // first line only (drop detail block)
            if ($firstRaw === '') {
                $firstRaw = $d;
            }
            $d = preg_replace('/^\s*\d+\s*x\s*/i', '', $d);      // "1 x Web Hosting" -> "Web Hosting"
            $d = preg_replace('/\s*@\s*-?[\d,.]+\s*$/', '', $d); // drop trailing "@ 1500.00"
            $d = preg_replace('/\s*\([^()]*\d{2}\/\d{2}\/\d{4}[^()]*\)\s*$/', '', $d); // drop date range
            $d = trim($d);
            if ($d === '' || preg_match('/\b(setup fees?|discount|credit note?|promo)\b/i', $d)) {
                continue; // fee/discount/credit lines are not the service, wherever the words appear
            }
            $clean[$d] = true;
        }
        $names = array_keys($clean);
        if (!$names) {
            return $firstRaw !== '' ? $firstRaw : 'your service';
        }
        $primary = $names[0];
        if (count($names) > 1) {
            $primary .= ' +' . (count($names) - 1);
        }
        if (function_exists('mb_strlen') && mb_strlen($primary) > 60) {
            $primary = mb_substr($primary, 0, 57) . '…';
        }
        return $primary;
    }

    private static function domainReminders($days) {
        if (!($auto = self::automation('domain'))) {
            return;
        }
        {
            $rows = DB::table('tbldomains')->join('tblclients', 'tbldomains.userid', '=', 'tblclients.id')
                ->where('tbldomains.status', 'Active')
                ->where('tbldomains.donotrenew', 0)
                ->whereRaw('DATE(tbldomains.expirydate) = ?', [date('Y-m-d', strtotime("+{$days} days"))])
                ->whereRaw(WAPhone::hasNumberSql())
                ->get(array_merge(self::CLIENT_COLUMNS, ['tbldomains.id', 'tbldomains.domain', 'tbldomains.expirydate']));
            foreach ($rows as $dom) {
                self::remind('domain', (int) $dom->id, $days, $dom, $auto, 'renewal', ['domain_id' => (string) $dom->id, 'domain' => (string) $dom->domain, 'expirydate' => WAFacts::date($dom->expirydate)], date('Y-m-d', strtotime((string) $dom->expirydate)));
            }
        }
    }

    private static function serviceReminders($days) {
        if (!($auto = self::automation('service'))) {
            return;
        }
        {
            $rows = DB::table('tblhosting')->join('tblclients', 'tblhosting.userid', '=', 'tblclients.id')->join('tblproducts', 'tblhosting.packageid', '=', 'tblproducts.id')
                ->where('tblhosting.domainstatus', 'Active')
                ->whereNotIn('tblhosting.billingcycle', ['Free Account', 'One Time'])
                ->whereRaw('DATE(tblhosting.nextduedate) = ?', [date('Y-m-d', strtotime("+{$days} days"))])
                ->whereRaw(WAPhone::hasNumberSql())
                ->get(array_merge(self::CLIENT_COLUMNS, ['tblhosting.id', 'tblhosting.domain', 'tblhosting.nextduedate', 'tblproducts.name as product']));
            foreach ($rows as $svc) {
                self::remind('service', (int) $svc->id, $days, $svc, $auto, 'renewal', [
                    // for a template whose URL button points at clientarea.php?action=productdetails&id=
                    'service_id' => (string) $svc->id,
                    'service' => (string) $svc->product,
                    'domain' => (string) ($svc->domain ?: $svc->product),
                    'duedate' => WAFacts::date($svc->nextduedate),
                ], date('Y-m-d', strtotime((string) $svc->nextduedate)));
            }
        }
    }
}
