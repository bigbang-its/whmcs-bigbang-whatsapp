<?php
namespace BigbangWA;

use WHMCS\Database\Capsule as DB;

class WAConfig {

    /** Values used until the setting has been saved. Everything that sends on its own starts off. */
    const DEFAULTS = ['stop_keyword' => 'on'];

    const SECRET_KEYS = ['access_token', 'sandbox_access_token', 'verify_token', 'app_secret', 'ai_api_key'];
    const DEFAULT_API_VERSION = 'v25.0';

    private static $cache = null;

    public static function all($fresh = false) {
        if (self::$cache === null || $fresh) {
            try {
                self::$cache = DB::table('mod_bbwa_config')->pluck('setting_value', 'setting_key')->all();
            } catch (\Exception $e) {
                return [];
            }
        }
        return self::$cache;
    }

    public static function get($key, $default = '') {
        $all = self::all();
        return isset($all[$key]) && $all[$key] !== '' ? $all[$key] : ($default !== '' ? $default : (self::DEFAULTS[$key] ?? ''));
    }

    public static function isOn($key) {
        return self::get($key) === 'on';
    }

    public static function set($key, $value) {
        DB::table('mod_bbwa_config')->updateOrInsert(['setting_key' => $key], ['setting_value' => (string) $value]);
        self::$cache = null;
    }

    /** Secrets are stored with WHMCS's own encrypt(). */
    public static function setSecret($key, $plain) {
        $plain = (string) $plain;
        if ($plain === '') {
            self::set($key, '');
            return;
        }
        self::set($key, 'enc:' . encrypt($plain));
    }

    public static function secret($key) {
        $stored = (string) self::get($key);
        if ($stored === '') {
            return '';
        }
        if (strpos($stored, 'enc:') === 0) {
            return function_exists('decrypt') ? (string) decrypt(substr($stored, 4)) : '';
        }
        return $stored;
    }

    public static function hasSecret($key) {
        return self::get($key) !== '';
    }

    /** The code put in front of local numbers: the saved setting, else the calling code of the WHMCS default country. */
    public static function defaultCountryCode() {
        $saved = preg_replace('/\D/', '', (string) self::get('default_country_code'));
        return $saved !== '' ? $saved : WAFilters::callingCode(self::defaultCountry());
    }

    public static function defaultCountry() {
        static $iso = null;
        if ($iso === null) {
            try {
                $iso = strtoupper((string) DB::table('tblconfiguration')->where('setting', 'DefaultCountry')->value('value'));
            } catch (\Throwable $e) {
                $iso = '';
            }
        }
        return $iso;
    }

    /** How the business is named to customers: the setting, else the WHMCS company name. */
    public static function company() {
        $name = trim((string) self::get('agent_name'));
        if ($name === '') {
            try {
                $name = trim(html_entity_decode((string) DB::table('tblconfiguration')->where('setting', 'CompanyName')->value('value'), ENT_QUOTES, 'UTF-8'));
            } catch (\Throwable $e) {
            }
        }
        return $name !== '' ? $name : 'our company';
    }

    public static function isSandbox() {
        return self::isOn('sandbox');
    }

    /** Credentials of the profile in use: the sandbox set while the toggle is on, production otherwise. */
    public static function profile() {
        $sandbox = self::isSandbox();
        $token = $sandbox && self::hasSecret('sandbox_access_token') ? self::secret('sandbox_access_token') : self::secret('access_token');
        return [
            'sandbox' => $sandbox,
            'waba_id' => $sandbox ? self::get('sandbox_waba_id') : self::get('waba_id'),
            'phone_number_id' => $sandbox ? self::get('sandbox_phone_number_id') : self::get('phone_number_id'),
            'access_token' => $token,
            'api_version' => self::get('api_version', self::DEFAULT_API_VERSION),
        ];
    }

    public static function isConfigured() {
        $p = self::profile();
        return $p['phone_number_id'] !== '' && $p['access_token'] !== '';
    }

    /** Numbers allowed to receive messages while the sandbox toggle is on (Meta's test number accepts 5). */
    public static function sandboxRecipients() {
        $out = [];
        foreach (preg_split('/[\s,;]+/', (string) self::get('sandbox_recipients')) as $raw) {
            $digits = preg_replace('/\D/', '', $raw);
            if ($digits !== '') {
                $out[(string) $digits] = true;
            }
        }
        return $out;
    }

    public static function webhookUrl() {
        $systemUrl = '';
        try {
            $systemUrl = (string) DB::table('tblconfiguration')->where('setting', 'SystemURL')->value('value');
        } catch (\Exception $e) {
        }
        return rtrim($systemUrl, '/') . '/modules/addons/bigbang_whatsapp/webhook.php';
    }
}
