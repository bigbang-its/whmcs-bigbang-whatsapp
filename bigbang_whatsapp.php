<?php
/**
 * BIGBANG WhatsApp Module for WHMCS
 * Template campaigns, conversations, reminders, delivery reports and client preferences
 * on the official Meta WhatsApp Business Platform (Cloud API).
 *
 * @version 1.0.0
 * @author BIGBANG ITS
 */

if (!defined("WHMCS")) {
    die("This file cannot be accessed directly");
}

require_once __DIR__ . '/autoloader.php';

use BigbangWA\WADatabase;
use BigbangWA\WAConfig;
use BigbangWA\WACampaign;
use WHMCS\Database\Capsule;

function bigbang_whatsapp_config() {
    return [
        "name" => "BIGBANG WhatsApp",
        "description" => "WhatsApp Business Platform (Meta Cloud API): conversations, template campaigns, reminders and delivery reports",
        "version" => "1.0.0",
        "author" => "BIGBANG ITS",
        "language" => "english",
        "fields" => [],
    ];
}

function bigbang_whatsapp_activate() {
    try {
        $result = WADatabase::createTables();
        if (empty($result["success"])) {
            return ["status" => "error", "description" => $result["error"] ?? "Table creation failed"];
        }
        return ["status" => "success", "description" => "BIGBANG WhatsApp activated. Enter the Meta credentials under Addons → BIGBANG WhatsApp → Settings."];
    } catch (\Exception $e) {
        return ["status" => "error", "description" => $e->getMessage()];
    }
}

function bigbang_whatsapp_upgrade($vars) {
    WADatabase::createTables();
}

function bigbang_whatsapp_deactivate() {
    return ["status" => "success", "description" => "BIGBANG WhatsApp deactivated. Tables and settings were kept."];
}

function bbwa_nav($active) {
    $unread = 0;
    try {
        $unread = Capsule::table('mod_bbwa_inbound')->where('is_read', 0)->count();
    } catch (\Exception $e) {
    }
    $items = [
        'dashboard'     => 'Dashboard',
        'campaigns'     => 'Campaigns',
        'conversations' => 'Conversations' . ($unread ? ' <span class="badge" style="background:#25d366">' . $unread . '</span>' : ''),
        'appointments'  => 'Appointments',
        'templates'     => 'Templates',
        'lists'         => 'Lists',
        'blacklist'     => 'Blacklist',
        'reports'       => 'Reports',
        'settings'      => 'Settings',
    ];
    $html = '<ul class="nav nav-tabs" style="margin-bottom:18px">';
    foreach ($items as $key => $label) {
        $html .= '<li' . ($active === $key ? ' class="active"' : '') . '><a href="' . bbwa_base_url($key) . '">' . $label . '</a></li>';
    }
    $html .= '</ul>';
    if (WAConfig::get('sends_paused')) {
        $html .= '<div class="alert alert-danger" style="padding:8px 14px"><strong>Automatic sending is paused.</strong> Meta reported a problem with the WhatsApp Business account. Check it in Meta, then resume under <a href="' . bbwa_base_url('settings') . '">Settings</a>.</div>';
    }
    if (WAConfig::hasSecret('access_token') && !WAConfig::hasSecret('app_secret')) {
        $html .= '<div class="alert alert-warning" style="padding:8px 14px"><strong>The app secret is missing.</strong> Until it is saved under <a href="' . bbwa_base_url('settings') . '">Settings</a>, replies and delivery statuses from Meta are refused.</div>';
    }
    if (WAConfig::isSandbox()) {
        $html .= '<div class="alert alert-warning" style="padding:8px 14px"><strong>Sandbox is on.</strong> Messages go out through the sandbox number and only to the sandbox recipients list — <a href="' . bbwa_base_url('settings') . '">Settings</a></div>';
    }
    return $html;
}

function bigbang_whatsapp_output($vars) {
    WADatabase::ensureSchema();

    $pages = [
        'campaigns'     => 'bbwa_campaigns_page',
        'conversations' => 'bbwa_conversations_page',
        'appointments'  => 'bbwa_appointments_page',
        'templates'     => 'bbwa_templates_page',
        'lists'         => 'bbwa_lists_page',
        'blacklist'     => 'bbwa_blacklist_page',
        'reports'       => 'bbwa_reports_page',
        'settings'      => 'bbwa_settings_page',
    ];
    $action = preg_replace('/[^a-z]/', '', (string) ($_GET['action'] ?? 'dashboard'));
    if (isset($pages[$action])) {
        $body = $pages[$action]($vars);
        echo bbwa_nav($action) . $body;
        return;
    }
    echo bbwa_nav('dashboard') . bbwa_dashboard_page($vars);
}

function bbwa_dashboard_page($vars) {
    $stats = WADatabase::overallStats();
    $upcoming = 0; $nextAppts = [];
    try {
        $nowUtc = gmdate('Y-m-d H:i:s');
        $apptQ = Capsule::table('mod_bbwa_appointments')->where('status', 'scheduled')->where('starts_at', '>=', $nowUtc);
        $upcoming = (clone $apptQ)->count();
        $nextAppts = $apptQ->orderBy('starts_at')->limit(5)->get();
    } catch (\Throwable $e) {
    }
    $html = '';
    if (!WAConfig::isConfigured()) {
        $html .= '<div class="alert alert-warning">Meta credentials are not set yet — <a href="' . bbwa_base_url('settings') . '">Settings</a></div>';
    }

    $rate = function ($part, $whole) { return $whole ? ' <small class="text-muted">' . round($part / $whole * 100) . '%</small>' : ''; };
    $cards = [
        ['Campaigns', $stats['campaigns'], 'primary', bbwa_base_url('campaigns')],
        ['Accepted by Meta', $stats['sent'], 'info', bbwa_base_url('reports')],
        ['Delivered', $stats['delivered'] . $rate($stats['delivered'], $stats['sent']), 'success', bbwa_base_url('reports') . '&status=delivered'],
        ['Read', $stats['read'] . $rate($stats['read'], $stats['delivered']), 'success', bbwa_base_url('reports') . '&status=read'],
        ['Failed', $stats['failed'], 'danger', bbwa_base_url('reports') . '&status=failed'],
        ['Inbound (24h)', $stats['inbound_24h'], 'default', bbwa_base_url('conversations')],
        ['Upcoming appts', $upcoming, 'warning', bbwa_base_url('appointments')],
    ];
    $html .= '<div class="row">';
    foreach ($cards as [$label, $value, $color, $link]) {
        $html .= '<div class="col-xs-6 col-md-2"><a href="' . $link . '" style="text-decoration:none;color:inherit"><div class="panel panel-' . $color . '"><div class="panel-body text-center">'
              . '<div style="font-size:26px;font-weight:600">' . $value . '</div><small>' . $label . ' ›</small></div></div></a></div>';
    }
    $html .= '</div>';

    $html .= '<div class="panel panel-default"><div class="panel-heading">Quick actions</div><div class="panel-body">'
          . '<a href="' . bbwa_base_url('campaigns') . '&view=new" class="btn btn-success">+ New campaign</a> '
          . '<a href="' . bbwa_base_url('conversations') . '" class="btn btn-info">Send to one number</a> '
          . '<a href="' . bbwa_base_url('templates') . '" class="btn btn-default">Templates</a> '
          . '<a href="' . bbwa_base_url('lists') . '" class="btn btn-default">Lists</a> '
          . '<a href="' . bbwa_base_url('reports') . '" class="btn btn-default">Reports</a> '
          . '<span class="text-muted" style="margin-left:12px">Scheduled: ' . (int) $stats['scheduled'] . ' · Blacklisted: ' . (int) $stats['blacklisted'] . '</span>'
          . '</div></div>';

    if ($nextAppts && count($nextAppts)) {
        $bizTz = \BigbangWA\WAAppointments::bizTz();
        $html .= '<div class="panel panel-default"><div class="panel-heading">Upcoming appointments <a href="' . bbwa_base_url('appointments') . '" class="pull-right" style="font-size:12px;font-weight:normal">View all</a></div>';
        $html .= '<table class="table table-condensed table-striped" style="margin:0"><thead><tr><th>When (' . bbwa_h($bizTz) . ')</th><th>Customer time</th><th>Who</th><th>Purpose</th></tr></thead><tbody>';
        foreach ($nextAppts as $a) {
            $b = \BigbangWA\WAAppointments::renderInTz($a->starts_at, $bizTz);
            $c = \BigbangWA\WAAppointments::renderInTz($a->starts_at, (string) $a->client_tz);
            $html .= '<tr><td><strong>' . bbwa_h($b['weekday']) . '</strong> ' . bbwa_h($b['date'] . ' ' . $b['time']) . '</td>'
                . '<td>' . bbwa_h($c['time']) . ' <small class="text-muted">' . bbwa_h($c['tz']) . '</small></td>'
                . '<td><small>+' . bbwa_h($a->phone) . '</small></td>'
                . '<td>' . bbwa_h(html_entity_decode((string) $a->title, ENT_QUOTES, 'UTF-8')) . '</td></tr>';
        }
        $html .= '</tbody></table></div>';
    }

    $recent = WACampaign::listAll(8);
    $html .= '<div class="panel panel-default"><div class="panel-heading">Recent campaigns</div>';
    if (!$recent) {
        $html .= '<div class="panel-body text-muted">No campaigns yet</div>';
    } else {
        $html .= '<table class="table table-condensed table-striped" style="margin:0"><thead><tr><th>#</th><th>Name</th><th>Template</th><th>Status</th><th>Recipients</th><th>Accepted</th><th>Failed</th><th>Created</th></tr></thead><tbody>';
        foreach ($recent as $c) {
            $html .= '<tr><td>' . $c->id . '</td><td><a href="' . bbwa_base_url('campaigns') . '&view=stats&id=' . $c->id . '">' . bbwa_h($c->campaign_name) . '</a></td>'
                  . '<td><code>' . bbwa_h($c->template_name) . '</code> <small class="text-muted">' . bbwa_h($c->template_language) . '</small></td><td>' . bbwa_campaign_badge($c->status) . '</td>'
                  . '<td>' . (int) $c->recipients_count . '</td><td>' . (int) $c->sent_count . '</td><td>' . (int) $c->failed_count . '</td><td>' . bbwa_h(bbwa_local_time($c->created_at)) . '</td></tr>';
        }
        $html .= '</tbody></table>';
    }
    return $html . '</div>';
}

/**
 * Client area page: index.php?m=bigbang_whatsapp - the client's own notification choices.
 * Works with any theme; the template sits in this folder.
 */
function bigbang_whatsapp_clientarea($vars) {
    $arabic = strtolower((string) ($_SESSION['Language'] ?? '')) === 'arabic';
    $title = $arabic ? 'تفضيلات واتساب' : 'WhatsApp Preferences';
    $clientId = (int) ($_SESSION['uid'] ?? 0);
    $page = [
        'pagetitle' => $title,
        'breadcrumb' => ['index.php?m=bigbang_whatsapp' => $title],
        'templatefile' => 'preferences',
        'requirelogin' => true,
        'forcessl' => true,
        'vars' => [],
    ];
    if ($clientId <= 0 || !WADatabase::isInstalled()) {
        return $page;
    }
    $saved = false;
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        check_token('WHMCS.default');
        // With the master switch off the category boxes are only dimmed, so the choices are kept as stored.
        $prev = \BigbangWA\WAPrefs::get($clientId);
        $on = isset($_POST['wa_enabled']);
        $flags = ['wa_enabled' => $on];
        foreach (\BigbangWA\WAPrefs::COLUMNS as $column) {
            $flags[$column] = $on ? isset($_POST[$column]) : !empty($prev[$column]);
        }
        \BigbangWA\WAPrefs::save($clientId, $flags);
        $saved = true;
    }
    $client = Capsule::table('tblclients')->where('id', $clientId)->first(['phonenumber', 'country']);
    $dedicated = \BigbangWA\WAPhone::field($clientId);
    $number = \BigbangWA\WAPhone::pick($dedicated, (string) ($client->phonenumber ?? ''));
    $page['vars'] = [
        'bbwa_ar' => $arabic,
        'bbwa_saved' => $saved,
        'bbwa_prefs' => \BigbangWA\WAPrefs::get($clientId),
        'bbwa_number' => htmlspecialchars($number, ENT_QUOTES, 'UTF-8', false),
        'bbwa_unreachable' => $number !== '' && \BigbangWA\WAPhone::isOurs($number, strtolower(trim((string) ($client->country ?? '')))),
        'bbwa_token' => generate_token('plain'),
    ];
    return $page;
}
