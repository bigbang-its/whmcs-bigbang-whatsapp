<?php
namespace BigbangWA;

use WHMCS\Database\Capsule as DB;

class WAPrefs {

    const TYPES = [
        'marketing' => 'Marketing',
        'invoice'   => 'Invoices',
        'renewal'   => 'Renewals',
        'support'   => 'Support',
    ];

    const COLUMNS = ['marketing' => 'marketing_wa', 'invoice' => 'invoice_wa', 'renewal' => 'renewal_wa', 'support' => 'support_wa'];

    public static function get($clientId) {
        $row = DB::table('mod_bbwa_client_preferences')->where('client_id', (int) $clientId)->first();
        if ($row) {
            return (array) $row;
        }
        return ['client_id' => (int) $clientId, 'wa_enabled' => 1, 'invoice_wa' => 1, 'renewal_wa' => 1, 'support_wa' => 1,
            // marketing needs the client's own opt-in unless the admin states consent was already collected
            'marketing_wa' => WAConfig::isOn('marketing_default') ? 1 : 0];
    }

    public static function save($clientId, array $flags) {
        $data = ['wa_enabled' => empty($flags['wa_enabled']) ? 0 : 1];
        foreach (self::COLUMNS as $column) {
            $data[$column] = empty($flags[$column]) ? 0 : 1;
        }
        DB::table('mod_bbwa_client_preferences')->updateOrInsert(['client_id' => (int) $clientId], $data);
    }

    /** Numbers that are not portal clients (client id 0) have no preferences and are always allowed. */
    public static function allows($clientId, $type = 'general') {
        if ((int) $clientId <= 0) {
            return true;
        }
        $prefs = self::get($clientId);
        if (empty($prefs['wa_enabled'])) {
            return false;
        }
        $column = self::COLUMNS[$type] ?? null;
        return $column ? !empty($prefs[$column]) : true;
    }
}
