<?php
namespace BigbangWA;

use WHMCS\Database\Capsule as DB;

/**
 * What a message may need to say about one client: their domains and when those expire, their
 * services and when those fall due, what they owe, their balance, and the link to their own
 * portal. Conversations fill the placeholder context from here, so {domain} or {expirydate}
 * resolves to this client's real values instead of travelling to Meta as literal text.
 *
 * Deliberately NOT merged into WATemplates::contextFor defaults: the reminder automations pass
 * their own {domain}/{expirydate}/{days} for the exact item being reminded about, and the
 * defaults win in that merge. Only {portal_login}, which nothing else sets, is global.
 */
class WAFacts {

    /** Placeholder => what it resolves to, for the help text and the insert menu. */
    const KEYS = [
        '{domain}'       => 'Next domain to expire',
        '{expirydate}'   => 'That domain expiry date',
        '{days}'         => 'Days until that expiry',
        '{service}'      => 'Next service due',
        '{duedate}'      => 'That service due date',
        '{invoice}'      => 'Oldest unpaid invoice number',
        '{amount}'       => 'That invoice amount',
        '{balance}'      => 'Account credit balance',
        '{portal_login}' => 'Client portal login link',
    ];

    public static function portalUrl() {
        static $url = null;
        if ($url === null) {
            $url = rtrim((string) DB::table('tblconfiguration')->where('setting', 'SystemURL')->value('value'), '/');
        }
        return $url;
    }

    public static function loginUrl() {
        return self::portalUrl() . '/clientarea.php';
    }

    /** WHMCS stores its date format in its own notation; this is the PHP equivalent. */
    public static function dateFormat() {
        static $fmt = null;
        if ($fmt === null) {
            $whmcs = (string) DB::table('tblconfiguration')->where('setting', 'DateFormat')->value('value');
            $map = ['DD/MM/YYYY' => 'd/m/Y', 'MM/DD/YYYY' => 'm/d/Y', 'YYYY/MM/DD' => 'Y/m/d',
                    'DD.MM.YYYY' => 'd.m.Y', 'DD-MM-YYYY' => 'd-m-Y', 'YYYY-MM-DD' => 'Y-m-d'];
            $fmt = $map[$whmcs] ?? 'd/m/Y';
        }
        return $fmt;
    }

    public static function date($value) {
        $value = (string) $value;
        if ($value === '' || $value === '0000-00-00') {
            return '';
        }
        $ts = strtotime($value);
        return $ts ? date(self::dateFormat(), $ts) : $value;
    }

    /** Whole days from today until $date; negative once it has passed. */
    public static function daysUntil($date) {
        $ts = strtotime((string) $date);
        if (!$ts) {
            return null;
        }
        return (int) floor((strtotime(date('Y-m-d', $ts)) - strtotime(date('Y-m-d'))) / 86400);
    }

    /** Active domains, soonest to expire first. */
    public static function domains($clientId) {
        return DB::table('tbldomains')->where('userid', (int) $clientId)
            ->where('status', 'Active')
            ->orderBy('expirydate')
            ->get(['id', 'domain', 'expirydate', 'nextduedate', 'registrationperiod'])->all();
    }

    /** Active services, soonest due first. */
    public static function services($clientId) {
        return DB::table('tblhosting')->join('tblproducts', 'tblhosting.packageid', '=', 'tblproducts.id')
            ->where('tblhosting.userid', (int) $clientId)
            ->where('tblhosting.domainstatus', 'Active')
            ->orderBy('tblhosting.nextduedate')
            ->get(['tblhosting.id', 'tblhosting.domain', 'tblhosting.nextduedate', 'tblhosting.billingcycle',
                   'tblproducts.name as product'])->all();
    }

    /**
     * What is still owed on an invoice. WHMCS's own balance is the total less the payments
     * recorded against it.
     */
    public static function balance($invoiceId, $total) {
        $paid = (float) DB::table('tblaccounts')->where('invoiceid', (int) $invoiceId)->sum('amountin');
        return round((float) $total - $paid, 2);
    }

    /**
     * A day count as a phrase the recipient's language can actually say.
     *
     * Arabic agreement is governed by the last two digits: 1 takes the singular, 2 the dual, 3-10
     * the plural, and 11-99 the accusative singular. A template that hard-codes one of them is
     * wrong for most values, so the unit travels inside the parameter and the template says only "{{5}} ago".
     */
    public static function daysPhrase($days, $language = '') {
        $n = (int) abs($days);
        if (strtolower((string) $language) !== 'arabic') {
            if ($n === 0) {
                return 'less than a day';
            }
            return $n . ' ' . ($n === 1 ? 'day' : 'days');
        }
        $tail = $n % 100;
        if ($n === 0) {
            return 'أقلّ من يوم';
        }
        if ($n === 1) {
            return 'يوم واحد';
        }
        if ($n === 2) {
            return 'يومين';
        }
        if ($tail >= 3 && $tail <= 10) {
            return $n . ' أيام';
        }
        if ($tail >= 11 && $tail <= 99) {
            return $n . ' يوماً';
        }
        return $n . ' يوم';
    }

    /** Unpaid or overdue invoices, oldest due date first. */
    public static function invoices($clientId) {
        return DB::table('tblinvoices')->where('userid', (int) $clientId)
            ->whereIn('status', ['Unpaid', 'Overdue', 'Payment Pending'])
            ->orderBy('duedate')
            ->get(['id', 'invoicenum', 'total', 'duedate', 'status'])->all();
    }

    public static function money($amount, $currencyId) {
        $cur = DB::table('tblcurrencies')->where('id', (int) $currencyId)->first(['prefix', 'suffix']);
        $prefix = (string) ($cur->prefix ?? '');
        // a code prefix (AED, USD) reads better with a space; a symbol prefix does not
        if ($prefix !== '' && preg_match('/[A-Za-z]$/', $prefix)) {
            $prefix .= ' ';
        }
        return trim($prefix . number_format((float) $amount, 2) . ((string) ($cur->suffix ?? '')));
    }

    /**
     * The placeholder context for one client. Pass it as $opts['context'] when sending, so
     * {domain} and friends resolve. Keys with no data resolve to '' and fall back to any
     * {key|fallback} the template author wrote.
     */
    public static function context($clientId) {
        $clientId = (int) $clientId;
        if ($clientId <= 0) {
            return ['portal_login' => self::loginUrl()];
        }
        $client = DB::table('tblclients')->where('id', $clientId)->first(['currency', 'credit']);
        $domains = self::domains($clientId);
        $services = self::services($clientId);
        $invoices = self::invoices($clientId);

        $domain = $domains[0] ?? null;
        $invoice = $invoices[0] ?? null;
        // free and one-off services never fall due, and some rows carry no date at all;
        // {service}/{duedate} should name one that can actually be quoted back to the client
        $service = null;
        foreach ($services as $candidate) {
            if (self::date($candidate->nextduedate) !== ''
                && !in_array((string) $candidate->billingcycle, ['Free Account', 'One Time'], true)) {
                $service = $candidate;
                break;
            }
        }
        if (!$service) {
            $service = $services[0] ?? null;
        }
        $days = $domain ? self::daysUntil($domain->expirydate) : null;

        return [
            'domain'       => $domain ? (string) $domain->domain : '',
            'expirydate'   => $domain ? self::date($domain->expirydate) : '',
            'days'         => $days === null ? '' : (string) $days,
            'service'      => $service ? (string) $service->product : '',
            'duedate'      => $service ? self::date($service->nextduedate) : '',
            'invoice'      => $invoice ? (string) ($invoice->invoicenum ?: $invoice->id) : '',
            'amount'       => $invoice ? self::money($invoice->total, $client->currency ?? 0) : '',
            'balance'      => self::money($client->credit ?? 0, $client->currency ?? 0),
            'portal_login' => self::loginUrl(),
        ];
    }

    /**
     * The "+ insert" menu for a thread with one client: their own values as literal text, and
     * the placeholders underneath for anything written once and reused.
     */
    public static function insertGroups($clientId) {
        $groups = [];
        $clientId = (int) $clientId;
        if ($clientId > 0) {
            $items = [];
            foreach (self::domains($clientId) as $d) {
                $days = self::daysUntil($d->expirydate);
                $items[] = ['v' => (string) $d->domain, 't' => $d->domain];
                if ($d->expirydate) {
                    $items[] = ['v' => self::date($d->expirydate), 't' => self::date($d->expirydate) . ' — ' . $d->domain . ' expires'];
                    if ($days !== null) {
                        $items[] = ['v' => (string) $days, 't' => $days . ' days — until ' . $d->domain . ' expires'];
                    }
                }
            }
            foreach (self::services($clientId) as $s) {
                $items[] = ['v' => (string) $s->product, 't' => $s->product . ($s->domain ? ' — ' . $s->domain : '')];
                if ($s->nextduedate) {
                    $items[] = ['v' => self::date($s->nextduedate), 't' => self::date($s->nextduedate) . ' — ' . $s->product . ' due'];
                }
            }
            $client = DB::table('tblclients')->where('id', $clientId)->first(['currency', 'credit']);
            foreach (self::invoices($clientId) as $i) {
                $num = (string) ($i->invoicenum ?: $i->id);
                $items[] = ['v' => $num, 't' => 'Invoice ' . $num . ' — ' . self::money($i->total, $client->currency ?? 0) . ' due ' . self::date($i->duedate)];
            }
            if ($items) {
                // tblclients and tblproducts hold names HTML-encoded (AL &amp; CO); the menu must
                // insert the plain text, the way contextFor already decodes it for a send
                $groups[] = ['group' => "This client's details", 'items' => array_map(
                    fn($i) => ['v' => html_entity_decode((string) $i['v'], ENT_QUOTES, 'UTF-8'),
                               't' => html_entity_decode((string) $i['t'], ENT_QUOTES, 'UTF-8')],
                    $items
                )];
            }
        }
        $links = [['v' => self::loginUrl(), 't' => self::loginUrl()]];
        $groups[] = ['group' => 'Links', 'items' => $links];

        $ph = [];
        foreach (self::KEYS as $key => $label) {
            $ph[] = ['v' => $key, 't' => $key . ' — ' . $label];
        }
        $groups[] = ['group' => 'Resolved when sent', 'items' => $ph];
        return $groups;
    }
}
