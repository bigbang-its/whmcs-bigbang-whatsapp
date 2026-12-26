<?php
namespace BigbangWA;

use WHMCS\Database\Capsule as DB;

/**
 * Resolves which number a WhatsApp message goes to.
 *
 * Clients may keep a dedicated WhatsApp number in a WHMCS client custom field, separate from the
 * account phone number — a landline cannot receive WhatsApp, and some clients prefer a second
 * mobile. The dedicated number wins when it is filled in; the account phone is the fallback, so
 * nothing changes for the clients who never set one.
 */
class WAPhone {

    /** Any client custom field whose name mentions WhatsApp counts, so renaming it does not break this. */
    const FIELD_MATCH = "%whatsapp%";

    private static $fieldId = null;

    /** Id of the client custom field holding the dedicated number, or 0 when it does not exist. */
    public static function fieldId() {
        if (self::$fieldId === null) {
            try {
                self::$fieldId = (int) DB::table("tblcustomfields")
                    ->where("type", "client")->where("fieldtype", "text")
                    ->whereRaw("LOWER(fieldname) LIKE ?", [self::FIELD_MATCH])
                    ->orderBy("id")->value("id");
            } catch (\Throwable $e) {
                self::$fieldId = 0;
            }
        }
        return self::$fieldId;
    }

    /** The dedicated number of one client as typed, or an empty string. */
    public static function field($clientId) {
        $map = self::fieldMap([(int) $clientId]);
        return $map[(int) $clientId] ?? "";
    }

    /**
     * client id => dedicated number, for the ids given. Pass null for every client that has one;
     * audience builds need the whole map at once rather than a query per client.
     */
    public static function fieldMap(?array $clientIds = null) {
        $fieldId = self::fieldId();
        if (!$fieldId) {
            return [];
        }
        if ($clientIds !== null && !$clientIds) {
            return [];
        }
        $query = DB::table("tblcustomfieldsvalues")->where("fieldid", $fieldId);
        if ($clientIds !== null) {
            $query->whereIn("relid", array_map("intval", $clientIds));
        }
        $map = [];
        foreach ($query->get(["relid", "value"]) as $row) {
            $value = trim((string) $row->value);
            if ($value !== "") {
                $map[(int) $row->relid] = $value;
            }
        }
        return $map;
    }

    /** The dedicated number when set, otherwise the account phone — both unnormalised. */
    public static function pick($dedicated, $accountPhone) {
        $dedicated = trim((string) $dedicated);
        return $dedicated !== "" ? $dedicated : trim((string) $accountPhone);
    }

    /**
     * Normalised msisdn for a client row carrying id/phonenumber/country.
     * $dedicated is passed in when the caller already holds the map, and looked up otherwise.
     */
    public static function forClient($client, $dedicated = null, $defaultCode = null) {
        $client = (object) $client;
        $id = (int) ($client->id ?? $client->client_id ?? 0);
        if ($dedicated === null) {
            $dedicated = $id ? self::field($id) : "";
        }
        $raw = self::pick($dedicated, $client->phonenumber ?? "");
        if ($raw === "") {
            return "";
        }
        return WAFilters::normalizePhone($raw, $client->country ?? null, $defaultCode ?: WAConfig::defaultCountryCode());
    }

    /**
     * The number we send FROM — the approved WhatsApp sender registered with Meta, and nothing
     * else. A client record carrying it means we would be messaging ourselves while the client
     * never hears from us, so sending to it is refused outright.
     *
     * The monitoring number is deliberately NOT here: it is a real person's phone, that person
     * is a client of ours too, and blocking it would stop their own messages from ever arriving.
     * A record holding it is still worth pointing out — see isMonitor() — but only as a warning.
     */
    public static function ourNumbers() {
        static $ours = null;
        if ($ours === null) {
            $ours = [];
            // both senders at once. Choosing by the sandbox toggle emptied the set whenever the
            // key for the active profile had never been written, and the whole warning vanished
            // without a trace; either number is ours whichever profile happens to be live.
            foreach (['own_display_number', 'sandbox_own_display_number'] as $key) {
                $digits = preg_replace('/\D/', '', (string) WAConfig::get($key));
                if ($digits !== '') {
                    $ours[$digits] = true;
                }
            }
            // other numbers of the business: a client record holding one would send the reminder to the office
            foreach (preg_split('/[\s,;]+/', (string) WAConfig::get('company_numbers')) as $extra) {
                $digits = preg_replace('/\D/', '', (string) $extra);
                if ($digits !== '') {
                    $ours[$digits] = true;
                }
            }
        }
        return $ours;
    }

    private static function matches($number, $country, array $set) {
        if (!$set) {
            return false;
        }
        $digits = preg_replace('/\D/', '', (string) $number);
        if ($digits === '') {
            return false;
        }
        return isset($set[$digits])
            || isset($set[WAFilters::normalizePhone($number, $country, WAConfig::defaultCountryCode())]);
    }

    /** True when this is the number we send from — never a way to reach a client. */
    public static function isOurs($number, $country = null) {
        return self::matches($number, $country, self::ourNumbers());
    }

    /**
     * True when this is the number the monitoring copies go to. Sending is still allowed, because
     * it belongs to a real person; but a CLIENT record carrying it means that client's automated
     * messages are quietly going to us instead, which is worth saying out loud on the page.
     */
    public static function isMonitor($number, $country = null) {
        static $set = null;
        if ($set === null) {
            $set = [];
            $digits = preg_replace('/\D/', '', (string) WAConfig::get('monitor_copy_number'));
            if ($digits !== '') {
                $set[$digits] = true;
            }
        }
        return self::matches($number, $country, $set);
    }

    /**
     * SQL fragment that is true for a client row reachable on WhatsApp by either number.
     * Replaces a bare phonenumber <>  test so a client with only a dedicated number is included.
     */
    public static function hasNumberSql($clientsTable = "tblclients") {
        $bare = "COALESCE(" . $clientsTable . ".phonenumber, \x27\x27) <> \x27\x27";
        $fieldId = self::fieldId();
        if (!$fieldId) {
            return "(" . $bare . ")";
        }
        return "(" . $bare . " OR EXISTS (SELECT 1 FROM tblcustomfieldsvalues bbwa_cfv"
            . " WHERE bbwa_cfv.fieldid = " . $fieldId
            . " AND bbwa_cfv.relid = " . $clientsTable . ".id"
            . " AND COALESCE(bbwa_cfv.value, \x27\x27) <> \x27\x27))";
    }
}
