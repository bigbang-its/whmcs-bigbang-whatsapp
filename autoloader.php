<?php
if (!defined("WHMCS")) {
    die("This file cannot be accessed directly");
}

// Guarded so that a plain require of this file from two places cannot fatal: a top-level function
// declaration binds at compile time, so only a conditional declaration is safe to include twice.
if (!defined("BBWA_AUTOLOADER")) {
    define("BBWA_AUTOLOADER", 1);

spl_autoload_register(function ($class) {
    if (stripos($class, 'BigbangWA\\') === 0) {
        $file = __DIR__ . '/lib/' . substr($class, strlen('BigbangWA\\')) . '.php';
        if (file_exists($file)) {
            require_once $file;
        }
    }
});

function bbwa_base_url($action = '') {
    return 'addonmodules.php?module=bigbang_whatsapp' . ($action ? '&action=' . $action : '');
}

function bbwa_alert($ok, $text) {
    return '<div class="alert alert-' . ($ok ? 'success' : 'danger') . '">' . bbwa_h($text) . '</div>';
}

/** WHMCS stores client names already HTML-encoded (&amp;), so existing entities are not encoded a second time. */
function bbwa_h($value) {
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8', false);
}

/** WHMCS HTML-encodes every request value on the way in; undo it for text that is stored or sent to Meta. */
function bbwa_raw($value) {
    $value = (string) $value;
    return class_exists('\\WHMCS\\Input\\Sanitize') ? \WHMCS\Input\Sanitize::decode($value) : html_entity_decode($value, ENT_QUOTES, 'UTF-8');
}

/** Text written by customers must not start a formula when the CSV is opened in a spreadsheet. */
function bbwa_csv($value) {
    $value = (string) $value;
    return $value !== '' && strpos("=+-@\t\r", $value[0]) !== false ? "'" . $value : $value;
}

function bbwa_campaign_badge($status) {
    $map = ['draft' => 'default', 'scheduled' => 'info', 'sending' => 'warning', 'sent' => 'success', 'failed' => 'danger', 'deleted' => 'default'];
    return '<span class="label label-' . ($map[$status] ?? 'default') . '">' . bbwa_h($status) . '</span>';
}

function bbwa_log_badge($status) {
    $map = ['pending' => 'default', 'sent' => 'info', 'delivered' => 'primary', 'read' => 'success', 'failed' => 'danger', 'skipped' => 'warning'];
    return '<span class="label label-' . ($map[$status] ?? 'default') . '">' . bbwa_h($status) . '</span>';
}

function bbwa_template_badge($status) {
    $map = ['APPROVED' => 'success', 'PENDING' => 'warning', 'REJECTED' => 'danger', 'PAUSED' => 'warning', 'DISABLED' => 'default', 'IN_APPEAL' => 'info'];
    return '<span class="label label-' . ($map[$status] ?? 'default') . '">' . bbwa_h($status) . '</span>';
}

}

require_once __DIR__ . '/lib/WADatabase.php';
require_once __DIR__ . '/lib/WAConfig.php';
require_once __DIR__ . '/lib/WAApi.php';
require_once __DIR__ . '/lib/WAFilters.php';
require_once __DIR__ . '/lib/WALists.php';
require_once __DIR__ . '/lib/WABlacklist.php';
require_once __DIR__ . '/lib/WAPrefs.php';
require_once __DIR__ . '/lib/WAPhone.php';
require_once __DIR__ . '/lib/WAFacts.php';
require_once __DIR__ . '/lib/WATemplates.php';
require_once __DIR__ . '/lib/WAMessenger.php';
require_once __DIR__ . '/lib/WACampaign.php';
require_once __DIR__ . '/lib/WAScheduler.php';
require_once __DIR__ . '/lib/WAWebhook.php';
require_once __DIR__ . '/lib/WAReports.php';
require_once __DIR__ . '/includes/pages/settings.php';
require_once __DIR__ . '/includes/pages/templates.php';
require_once __DIR__ . '/includes/pages/campaigns.php';
require_once __DIR__ . '/includes/pages/lists.php';
require_once __DIR__ . '/includes/pages/conversations.php';
require_once __DIR__ . '/includes/pages/blacklist.php';
require_once __DIR__ . '/includes/pages/reports.php';
require_once __DIR__ . '/includes/pages/appointments.php';
