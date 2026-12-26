<?php
namespace BigbangWA;

use WHMCS\Database\Capsule as DB;

class WADatabase {

    const SCHEMA_VERSION = 1;

    const TABLES = [
        'mod_bbwa_config' => "
            CREATE TABLE IF NOT EXISTS `mod_bbwa_config` (
                `id` INT AUTO_INCREMENT PRIMARY KEY,
                `setting_key` VARCHAR(100) NOT NULL,
                `setting_value` LONGTEXT,
                `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                UNIQUE KEY `key_idx` (`setting_key`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        'mod_bbwa_templates' => "
            CREATE TABLE IF NOT EXISTS `mod_bbwa_templates` (
                `id` INT AUTO_INCREMENT PRIMARY KEY,
                `waba_id` VARCHAR(40) NOT NULL,
                `meta_id` VARCHAR(40),
                `name` VARCHAR(191) NOT NULL,
                `language` VARCHAR(20) NOT NULL,
                `category` VARCHAR(40),
                `status` VARCHAR(40),
                `parameter_format` VARCHAR(20) DEFAULT 'POSITIONAL',
                `quality` VARCHAR(20),
                `rejected_reason` VARCHAR(191),
                `components_json` LONGTEXT,
                `synced_at` DATETIME,
                UNIQUE KEY `tpl_idx` (`waba_id`, `name`, `language`),
                KEY `status_idx` (`status`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        'mod_bbwa_campaigns' => "
            CREATE TABLE IF NOT EXISTS `mod_bbwa_campaigns` (
                `id` INT AUTO_INCREMENT PRIMARY KEY,
                `campaign_name` VARCHAR(255) NOT NULL,
                `campaign_tag` VARCHAR(50),
                `campaign_type` VARCHAR(20) NOT NULL DEFAULT 'marketing',
                `status` ENUM('draft','scheduled','sending','sent','failed','deleted') DEFAULT 'draft',
                `template_name` VARCHAR(191),
                `template_language` VARCHAR(20),
                `match_language` TINYINT DEFAULT 0,
                `params_json` LONGTEXT,
                `filter_json` LONGTEXT,
                `recipients_count` INT DEFAULT 0,
                `sent_count` INT DEFAULT 0,
                `failed_count` INT DEFAULT 0,
                `skipped_count` INT DEFAULT 0,
                `send_limit` INT DEFAULT 500,
                `schedule_time` DATETIME,
                `locked_until` DATETIME,
                `created_by` INT,
                `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                `started_at` DATETIME,
                `completed_at` DATETIME,
                `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                KEY `status_idx` (`status`),
                KEY `schedule_idx` (`schedule_time`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        'mod_bbwa_logs' => "
            CREATE TABLE IF NOT EXISTS `mod_bbwa_logs` (
                `id` BIGINT AUTO_INCREMENT PRIMARY KEY,
                `campaign_id` INT,
                `client_id` INT,
                `phone_number` VARCHAR(20),
                `recipient_name` VARCHAR(191) NULL,
                `source` VARCHAR(20) NOT NULL DEFAULT 'campaign',
                `message_kind` VARCHAR(20) NOT NULL DEFAULT 'template',
                `template_name` VARCHAR(191),
                `template_language` VARCHAR(20),
                `message_text` LONGTEXT,
                `buttons_json` TEXT NULL,
                `media_url` VARCHAR(512) NULL,
                `media_type` VARCHAR(16) NULL,
                `wamid` VARCHAR(191),
                `status` ENUM('pending','sent','delivered','read','failed','skipped') DEFAULT 'pending',
                `error_code` VARCHAR(30),
                `error_message` TEXT,
                `sandbox` TINYINT DEFAULT 0,
                `sent_at` DATETIME,
                `delivered_at` DATETIME,
                `read_at` DATETIME,
                `failed_at` DATETIME,
                `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                KEY `campaign_idx` (`campaign_id`),
                KEY `client_idx` (`client_id`),
                KEY `phone_idx` (`phone_number`),
                KEY `wamid_idx` (`wamid`),
                KEY `status_idx` (`status`),
                KEY `sent_idx` (`sent_at`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        'mod_bbwa_inbound' => "
            CREATE TABLE IF NOT EXISTS `mod_bbwa_inbound` (
                `id` BIGINT AUTO_INCREMENT PRIMARY KEY,
                `wamid` VARCHAR(191),
                `phone_number` VARCHAR(20) NOT NULL,
                `client_id` INT,
                `profile_name` VARCHAR(191),
                `message_type` VARCHAR(30),
                `message_text` LONGTEXT,
                `payload_json` LONGTEXT,
                `is_read` TINYINT DEFAULT 0,
                `received_at` DATETIME NOT NULL,
                `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                UNIQUE KEY `wamid_idx` (`wamid`),
                KEY `phone_idx` (`phone_number`, `received_at`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        'mod_bbwa_blacklist' => "
            CREATE TABLE IF NOT EXISTS `mod_bbwa_blacklist` (
                `id` INT AUTO_INCREMENT PRIMARY KEY,
                `phone_number` VARCHAR(20) NOT NULL,
                `phone_prefix` VARCHAR(10),
                `reason` VARCHAR(255),
                `added_by` INT,
                `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                UNIQUE KEY `phone_idx` (`phone_number`),
                KEY `prefix_idx` (`phone_prefix`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        'mod_bbwa_reminders' => "
            CREATE TABLE IF NOT EXISTS `mod_bbwa_reminders` (
                `id` INT AUTO_INCREMENT PRIMARY KEY,
                `reminder_type` VARCHAR(30) NOT NULL,
                `item_id` INT NOT NULL,
                `client_id` INT,
                `days_before` INT NOT NULL,
                `cycle_key` VARCHAR(20) NOT NULL DEFAULT '',
                `sent_at` DATETIME,
                UNIQUE KEY `item_idx` (`reminder_type`, `item_id`, `days_before`, `cycle_key`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        'mod_bbwa_lists' => "
            CREATE TABLE IF NOT EXISTS `mod_bbwa_lists` (
                `id` INT AUTO_INCREMENT PRIMARY KEY,
                `tag` VARCHAR(100) NOT NULL,
                `source_file` VARCHAR(255),
                `stats_json` LONGTEXT,
                `created_by` INT,
                `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                KEY `tag_idx` (`tag`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        'mod_bbwa_list_numbers' => "
            CREATE TABLE IF NOT EXISTS `mod_bbwa_list_numbers` (
                `id` INT AUTO_INCREMENT PRIMARY KEY,
                `list_id` INT NOT NULL,
                `phone_number` VARCHAR(20) NOT NULL,
                `client_id` INT NULL,
                `label` VARCHAR(255),
                `excluded` TINYINT DEFAULT 0,
                `note` VARCHAR(255),
                `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                UNIQUE KEY `list_phone` (`list_id`, `phone_number`),
                KEY `list_idx` (`list_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        'mod_bbwa_client_preferences' => "
            CREATE TABLE IF NOT EXISTS `mod_bbwa_client_preferences` (
                `id` INT AUTO_INCREMENT PRIMARY KEY,
                `client_id` INT NOT NULL,
                `wa_enabled` TINYINT DEFAULT 1,
                `invoice_wa` TINYINT DEFAULT 1,
                `renewal_wa` TINYINT DEFAULT 1,
                `support_wa` TINYINT DEFAULT 1,
                `marketing_wa` TINYINT DEFAULT 0,
                `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                UNIQUE KEY `client_idx` (`client_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        // Per-number override for the auto-reply agent: a row here forces the agent ON ('on') or
        // OFF ('off') for that one WhatsApp number, overriding the global agent_enabled switch. No
        // row means the number inherits the global switch. Keyed by phone so it also covers guests.
        'mod_bbwa_agent_prefs' => "
            CREATE TABLE IF NOT EXISTS `mod_bbwa_agent_prefs` (
                `id` INT AUTO_INCREMENT PRIMARY KEY,
                `phone` VARCHAR(32) NOT NULL,
                `mode` VARCHAR(8) NOT NULL DEFAULT 'on',
                `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                UNIQUE KEY `phone_idx` (`phone`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        // Appointments agreed over WhatsApp. starts_at is the UTC instant; the time is shown to the
        // customer in client_tz and to the owner in biz_tz. Reminders live in mod_bbwa_appt_reminders.
        'mod_bbwa_appointments' => "
            CREATE TABLE IF NOT EXISTS `mod_bbwa_appointments` (
                `id` INT AUTO_INCREMENT PRIMARY KEY,
                `phone` VARCHAR(32) NOT NULL,
                `client_id` INT NULL,
                `title` VARCHAR(191),
                `starts_at` DATETIME NOT NULL,
                `client_tz` VARCHAR(48) NOT NULL DEFAULT 'UTC',
                `biz_tz` VARCHAR(48) NOT NULL DEFAULT 'UTC',
                `status` VARCHAR(16) NOT NULL DEFAULT 'scheduled',
                `source` VARCHAR(12) NOT NULL DEFAULT 'manual',
                `notes` TEXT NULL,
                `created_by` INT NULL,
                `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                KEY `starts_idx` (`starts_at`),
                KEY `appt_phone_idx` (`phone`),
                KEY `appt_status_idx` (`status`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        // One row per reminder rung: target (client|owner) x offset (60|30|10). due_at is UTC; the
        // 5-minute cron sends any pending row whose due_at has passed, then marks it sent.
        'mod_bbwa_appt_reminders' => "
            CREATE TABLE IF NOT EXISTS `mod_bbwa_appt_reminders` (
                `id` INT AUTO_INCREMENT PRIMARY KEY,
                `appt_id` INT NOT NULL,
                `target` VARCHAR(8) NOT NULL,
                `offset_min` INT NOT NULL,
                `due_at` DATETIME NOT NULL,
                `status` VARCHAR(10) NOT NULL DEFAULT 'pending',
                `sent_at` DATETIME NULL,
                UNIQUE KEY `rung_idx` (`appt_id`, `target`, `offset_min`),
                KEY `due_idx` (`due_at`, `status`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
    ];

    // Versioned changes applied after the base tables exist: [version => [statements]]
    const MIGRATIONS = [];

    public static function createTables() {
        foreach (self::TABLES as $sql) {
            try {
                DB::statement($sql);
            } catch (\Exception $e) {
                return ['success' => false, 'error' => $e->getMessage()];
            }
        }
        self::migrate();
        return ['success' => true];
    }

    public static function isInstalled() {
        try {
            return DB::schema()->hasTable('mod_bbwa_config');
        } catch (\Exception $e) {
            return false;
        }
    }

    /**
     * WHMCS opens its MySQL connection as utf8mb3, so 4-byte characters (most emoji: 💻 📞 💰 …)
     * are replaced with "????" on write even though our columns are utf8mb4. Widen the shared
     * connection to utf8mb4 once per request so stored previews keep their emoji.
     */
    public static function useUtf8mb4() {
        static $done = false;
        if ($done) {
            return;
        }
        $done = true;
        try {
            DB::connection()->getPdo()->exec('SET NAMES utf8mb4');
        } catch (\Throwable $e) {
            // leave the connection as-is if the driver refuses
        }
    }

    public static function ensureSchema() {
        self::useUtf8mb4();
        if (!self::isInstalled()) {
            self::createTables();
            return;
        }
        $current = (int) DB::table('mod_bbwa_config')->where('setting_key', 'schema_version')->value('setting_value');
        if ($current < self::SCHEMA_VERSION) {
            self::createTables();
        }
    }

    public static function migrate() {
        $current = (int) DB::table('mod_bbwa_config')->where('setting_key', 'schema_version')->value('setting_value');
        foreach (self::MIGRATIONS as $version => $statements) {
            if ($version <= $current) {
                continue;
            }
            foreach ($statements as $sql) {
                try {
                    DB::statement($sql);
                } catch (\Exception $e) {
                    logActivity('BIGBANG WhatsApp migration v' . $version . ' failed: ' . $e->getMessage());
                }
            }
        }
        DB::table('mod_bbwa_config')->updateOrInsert(['setting_key' => 'schema_version'], ['setting_value' => (string) self::SCHEMA_VERSION]);
    }

    public static function overallStats() {
        $since = date('Y-m-d H:i:s', strtotime('-24 hours'));
        return [
            'campaigns' => DB::table('mod_bbwa_campaigns')->where('status', '!=', 'deleted')->where(function ($q) {
                $q->whereNull('campaign_tag')->orWhere('campaign_tag', '!=', 'direct');
            })->count(),
            'scheduled' => DB::table('mod_bbwa_campaigns')->where('status', 'scheduled')->count(),
            'sent' => DB::table('mod_bbwa_logs')->whereIn('status', ['sent', 'delivered', 'read'])->count(),
            'delivered' => DB::table('mod_bbwa_logs')->whereIn('status', ['delivered', 'read'])->count(),
            'read' => DB::table('mod_bbwa_logs')->where('status', 'read')->count(),
            'failed' => DB::table('mod_bbwa_logs')->where('status', 'failed')->count(),
            'inbound_24h' => DB::table('mod_bbwa_inbound')->where('received_at', '>=', $since)->count(),
            'unread' => DB::table('mod_bbwa_inbound')->where('is_read', 0)->count(),
            'blacklisted' => DB::table('mod_bbwa_blacklist')->count(),
        ];
    }
}
