<?php
if (!defined("WHMCS")) {
    die("This file cannot be accessed directly");
}

require_once __DIR__ . '/autoloader.php';

use WHMCS\Database\Capsule;
use WHMCS\View\Menu\Item as MenuItem;
use BigbangWA\WAApi;
use BigbangWA\WAConfig;
use BigbangWA\WADatabase;
use BigbangWA\WAFilters;
use BigbangWA\WALists;
use BigbangWA\WAReports;
use BigbangWA\WAScheduler;

/**
 * JSON and file responses of the admin module page must be produced before WHMCS renders the admin template.
 */
add_hook('AdminAreaPage', 1, function ($vars) {
    if (($_GET['module'] ?? '') !== 'bigbang_whatsapp' || !WADatabase::isInstalled()) {
        return;
    }
    // Every branch below reads or writes module data and ends in exit(). They are reachable by
    // hanging ?module=bigbang_whatsapp on any admin URL, so the module permission is checked once
    // here rather than per branch, and only on the module's own page.
    if (bbwa_admin_script_name() !== 'addonmodules.php') {
        return;
    }
    bbwa_admin_ajax_gate();
    $action = $_GET['action'] ?? '';
    $ajax = $_POST['bbwa_op'] ?? '';

    if ($ajax === 'test_connection') {
        check_token('WHMCS.admin.default');
        header('Content-Type: application/json');
        echo json_encode((new WAApi())->testConnection() + ['sandbox' => WAConfig::isSandbox()]);
        exit;
    }

    if ($ajax === 'ai_rewrite') {
        check_token('WHMCS.admin.default');
        header('Content-Type: application/json');
        echo json_encode(\BigbangWA\WAAssist::rewrite(bbwa_raw($_POST['text'] ?? ''), (string) ($_POST['mode'] ?? 'improve')));
        exit;
    }

    if ($ajax === 'agent_toggle') {
        check_token('WHMCS.admin.default');
        header('Content-Type: application/json');
        $want = (string) ($_POST['enabled'] ?? '') === '1';
        if ($want && !WAConfig::hasSecret('ai_api_key')) {
            echo json_encode(['success' => false, 'error' => 'Set an AI API key in Settings first']);
            exit;
        }
        WAConfig::set('agent_enabled', $want ? 'on' : 'off');
        logActivity('BIGBANG WhatsApp: AI auto-reply agent turned ' . ($want ? 'ON' : 'OFF'));
        echo json_encode(['success' => true, 'enabled' => $want]);
        exit;
    }

    if ($ajax === 'agent_user_toggle') {
        check_token('WHMCS.admin.default');
        header('Content-Type: application/json');
        $phone = preg_replace('/\D/', '', (string) ($_POST['phone'] ?? ''));
        $mode = (string) ($_POST['mode'] ?? ''); // 'on' | 'off' | '' (clear => inherit global)
        if ($phone === '') {
            echo json_encode(['success' => false, 'error' => 'No phone number']);
            exit;
        }
        if (($mode === 'on') && !WAConfig::hasSecret('ai_api_key')) {
            echo json_encode(['success' => false, 'error' => 'Set an AI API key in Settings first']);
            exit;
        }
        $eff = \BigbangWA\WAAgent::setAgentMode($phone, $mode);
        logActivity('BIGBANG WhatsApp: AI agent for +' . $phone . ' set to ' . ($eff === '' ? 'DEFAULT (follow global)' : strtoupper($eff)));
        echo json_encode(['success' => true, 'mode' => $eff]);
        exit;
    }

    if ($ajax === 'mark_all_read') {
        check_token('WHMCS.admin.default');
        header('Content-Type: application/json');
        $n = Capsule::table('mod_bbwa_inbound')->where('is_read', 0)->update(['is_read' => 1]);
        logActivity('BIGBANG WhatsApp: marked ' . (int) $n . ' inbound message(s) as read');
        echo json_encode(['success' => true, 'marked' => (int) $n]);
        exit;
    }

    if ($ajax === 'inbound_ping') {
        check_token('WHMCS.admin.default');
        header('Content-Type: application/json');
        $maxId = (int) Capsule::table('mod_bbwa_inbound')->max('id');
        $unread = (int) Capsule::table('mod_bbwa_inbound')->where('is_read', 0)->count();
        $lastPhone = $maxId ? (string) Capsule::table('mod_bbwa_inbound')->where('id', $maxId)->value('phone_number') : '';
        echo json_encode(['success' => true, 'max_id' => $maxId, 'unread' => $unread, 'last_phone' => $lastPhone]);
        exit;
    }

    if ($ajax === 'threads_list') {
        check_token('WHMCS.admin.default');
        header('Content-Type: text/html; charset=utf-8');
        $num = preg_replace('/\D/', '', (string) ($_POST['number'] ?? ''));
        echo function_exists('bbwa_conversation_threads') ? bbwa_conversation_threads($num) : '';
        exit;
    }

    if ($ajax === 'thread') {
        check_token('WHMCS.admin.default');
        $num = preg_replace('/\D/', '', (string) ($_POST['number'] ?? ''));
        $uid = (int) ($_POST['userid'] ?? 0);
        header('Content-Type: text/html; charset=utf-8');
        echo ($num !== '' && function_exists('bbwa_conversation_thread')) ? bbwa_conversation_thread($num, $uid) : '';
        exit;
    }

    if ($ajax === 'send_text') {
        check_token('WHMCS.admin.default');
        header('Content-Type: application/json');
        $num = preg_replace('/\D/', '', (string) ($_POST['number'] ?? ''));
        $uid = (int) ($_POST['userid'] ?? 0);
        if ($num === '' || strlen($num) < 8) {
            echo json_encode(['success' => false, 'error' => 'Invalid number']);
            exit;
        }
        if (!WAConfig::isConfigured()) {
            echo json_encode(['success' => false, 'error' => 'WhatsApp credentials are not configured']);
            exit;
        }
        $type = array_key_exists((string) ($_POST['message_type'] ?? ''), \BigbangWA\WAPrefs::TYPES) ? (string) $_POST['message_type'] : 'support';
        $c = function_exists('bbwa_conversation_client') ? bbwa_conversation_client($num, $uid) : null;
        $recipient = ['id' => $c ? (int) $c->id : 0, 'phone' => $num, 'firstname' => $c->firstname ?? '', 'lastname' => $c->lastname ?? '',
            'company' => $c->companyname ?? '', 'email' => $c->email ?? '', 'language' => $c->language ?? ''];
        $r = \BigbangWA\WAMessenger::sendText($recipient, bbwa_raw($_POST['message'] ?? ''), ['type' => $type, 'source' => 'conversation']);
        $ok = (($r['outcome'] ?? '') === 'sent');
        $out = ['success' => $ok];
        if (!$ok) {
            $out['error'] = (($r['outcome'] ?? '') === 'skipped' ? 'Not sent: ' : 'Rejected: ') . ($r['error'] ?? '') . (!empty($r['error_code']) ? ' (' . $r['error_code'] . ')' : '');
        } elseif (function_exists('bbwa_conversation_thread')) {
            $out['html'] = bbwa_conversation_thread($num, $uid);
        }
        echo json_encode($out);
        exit;
    }

    if ($ajax === 'count' && $action === 'campaigns') {
        check_token('WHMCS.admin.default');
        header('Content-Type: application/json');
        $filters = bbwa_read_filters($_POST, $_FILES, (int) ($_POST['id'] ?? 0));
        $payload = ['count' => WAFilters::getFilteredClientsCount($filters)];
        if (!empty($filters['numbers_error'])) {
            $payload['error'] = $filters['numbers_error'];
        }
        if (!empty($filters['numbers_stats'])) {
            $payload['stats'] = $filters['numbers_stats'];
        }
        echo json_encode($payload);
        exit;
    }

    if ($action === 'blacklist' && ($_GET['op'] ?? '') === 'export') {
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="whatsapp-blacklist-' . date('Ymd-Hi') . '.csv"');
        $out = fopen('php://output', 'w');
        fputcsv($out, ['phone_number', 'reason', 'created_at']);
        foreach (Capsule::table('mod_bbwa_blacklist')->orderBy('id')->get() as $r) {
            fputcsv($out, [$r->phone_number, bbwa_csv($r->reason), $r->created_at]);
        }
        fclose($out);
        exit;
    }

    if ($action === 'lists' && ($_GET['op'] ?? '') === 'rejected_csv') {
        $list = WALists::get((int) ($_GET['id'] ?? 0));
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="not-uploaded-list-' . (int) ($_GET['id'] ?? 0) . '.csv"');
        $out = fopen('php://output', 'w');
        fwrite($out, "\xEF\xBB\xBF");
        fputcsv($out, ['value_in_file', 'reason']);
        foreach (($list->stats['rejected'] ?? []) as $r) {
            fputcsv($out, [bbwa_csv($r[0]), $r[1]]);
        }
        fclose($out);
        exit;
    }

    if ($action === 'reports' && in_array($_GET['export'] ?? '', ['csv', 'json'], true)) {
        $f = WAReports::readFilters($_GET);
        $f['q'] = bbwa_raw($f['q']);
        WAReports::export($f, $_GET['export']);
        exit;
    }

    // Stream a media message (voice note, image, video, document) through the server so it
    // plays in the Conversations panel — Meta media URLs need the access token and cannot be opened directly.
    if ($action === 'conversations' && isset($_GET['media'])) {
        bbwa_stream_media((int) $_GET['media'], ($_GET['dir'] ?? '') === 'out');
        exit;
    }
});

function bbwa_stream_media($rowId, $outbound = false) {
    $mediaId = $filename = '';
    if ($outbound) {
        $ref = (string) Capsule::table('mod_bbwa_logs')->where('id', (int) $rowId)->value('media_url');
        $mediaId = strpos($ref, 'meta:') === 0 ? substr($ref, 5) : '';
    } else {
        $row = Capsule::table('mod_bbwa_inbound')->where('id', (int) $rowId)->first(['message_type', 'payload_json']);
        $payload = $row ? (json_decode((string) $row->payload_json, true) ?: []) : [];
        $media = $row ? ($payload[(string) $row->message_type] ?? null) : null;
        $mediaId = is_array($media) ? (string) ($media['id'] ?? '') : '';
        $filename = is_array($media) ? (string) ($media['filename'] ?? '') : '';
    }
    $file = $mediaId !== '' ? (new WAApi())->downloadMedia($mediaId) : ['success' => false];
    if (empty($file['success'])) {
        http_response_code(404);
        header('Content-Type: text/plain; charset=utf-8');
        echo 'This file is no longer available from Meta.';
        return;
    }
    // Customers choose what they send. Only formats a browser cannot run as a page are shown inside
    // the admin area; everything else (HTML, SVG, ...) is handed over as a plain download.
    $mime = strtolower(trim((string) strtok($file['mime'], ';')));
    $inline = in_array($mime, ['image/jpeg', 'image/png', 'image/webp', 'image/gif', 'application/pdf', 'video/mp4', 'video/3gpp',
        'audio/ogg', 'audio/mpeg', 'audio/mp4', 'audio/aac', 'audio/amr', 'audio/opus'], true);
    $name = trim((string) preg_replace('/[^A-Za-z0-9._-]+/', '_', $filename), '._') ?: 'attachment-' . (int) $rowId;
    header('Content-Type: ' . ($inline ? $mime : 'application/octet-stream'));
    header('Content-Disposition: ' . ($inline ? 'inline' : 'attachment') . '; filename="' . $name . '"');
    header('Content-Length: ' . strlen($file['bytes']));
    header('Cache-Control: private, max-age=3600');
    header('X-Content-Type-Options: nosniff');
    if ($mime !== 'application/pdf') {
        header("Content-Security-Policy: default-src 'none'; sandbox");
    }
    echo $file['bytes'];
}

add_hook('AdminAreaClientSummaryActionLinks', 1, function ($vars) {
    if (!WADatabase::isInstalled()) {
        return [];
    }
    return ['<a href="addonmodules.php?module=bigbang_whatsapp&action=conversations&userid=' . (int) $vars['userid'] . '"><i class="fab fa-whatsapp"></i> Send WhatsApp</a>'];
});

add_hook('ClientAdd', 1, function ($vars) {
    try {
        // when the admin converts a WhatsApp conversation into a client, no welcome message is sent
        if (!empty($GLOBALS['BBWA_SKIP_WELCOME'])) {
            return;
        }
        if (WADatabase::isInstalled()) {
            WAScheduler::sendWelcome((int) ($vars['client_id'] ?? $vars['userid'] ?? 0));
        }
    } catch (\Throwable $e) {
        logActivity('BIGBANG WhatsApp welcome message failed: ' . $e->getMessage());
    }
});

add_hook('AfterCronJob', 1, function ($vars) {
    try {
        if (WADatabase::isInstalled()) {
            WAScheduler::processCampaigns();
            \BigbangWA\WAAppointments::processDue();
        }
    } catch (\Throwable $e) {
        logActivity('BIGBANG WhatsApp scheduler error: ' . $e->getMessage());
    }
});

add_hook('DailyCronJob', 1, function ($vars) {
    try {
        if (WADatabase::isInstalled()) {
            WAScheduler::processReminders();
        }
    } catch (\Throwable $e) {
        logActivity('BIGBANG WhatsApp reminders error: ' . $e->getMessage());
    }
});

function bbwa_client_menu_label() {
    $language = strtolower((string) ($_SESSION['Language'] ?? ''));
    return $language === 'arabic' ? 'تفضيلات واتساب' : 'WhatsApp Preferences';
}

add_hook('ClientAreaSecondaryNavbar', 1, function (MenuItem $secondaryNavbar) {
    if (!WADatabase::isInstalled()) {
        return;
    }
    $account = Menu::context('client') ? $secondaryNavbar->getChild('Account') : null;
    if ($account) {
        $account->addChild('WhatsApp Preferences', ['label' => bbwa_client_menu_label(), 'uri' => 'index.php?m=bigbang_whatsapp', 'icon' => 'fab fa-whatsapp', 'order' => 46]);
    }
});


/* ---------------------------------------------------------------------------------------------
 * Admin area: the client profile and the client summary.
 *
 * clientsprofile.php and clientssummary.php are ionCube encoded, so there is no template to edit
 * and no hook that places a field or a status chip. Both are therefore done against the rendered
 * page from the footer: the script looks its anchors up by name, and if WHMCS ever changes the
 * markup it simply finds nothing and the page is left exactly as WHMCS drew it.
 * ------------------------------------------------------------------------------------------- */

function bbwa_admin_script_name() {
    return basename((string) ($_SERVER['SCRIPT_NAME'] ?? ''));
}

/** The client this admin page is about, or 0. */
function bbwa_admin_client_id() {
    return (int) ($_REQUEST['userid'] ?? 0);
}

/**
 * Whether this admin's role was given access to the module (Addon Modules > Access Control). The
 * AJAX endpoints are plain POSTs to addonmodules.php and the extras are drawn on pages every admin
 * can open, so each of them asks here.
 */
function bbwa_admin_may_use() {
    static $allowed = null;
    if ($allowed === null) {
        $allowed = false;
        try {
            $adminId = (int) ($_SESSION['adminid'] ?? 0);
            if ($adminId > 0) {
                $role = (int) Capsule::table('tbladmins')->where('id', $adminId)->value('roleid');
                $perms = @unserialize((string) Capsule::table('tblconfiguration')
                    ->where('setting', 'AddonModulesPerms')->value('value'));
                $allowed = $role > 0 && is_array($perms) && isset($perms[$role]['bigbang_whatsapp']);
            }
        } catch (\Throwable $e) {
            $allowed = false;
        }
    }
    return $allowed;
}

/** Refuses a module AJAX call from a role that was not granted this module. */
function bbwa_admin_ajax_gate() {
    if (bbwa_admin_may_use()) {
        return;
    }
    http_response_code(403);
    header('Content-Type: application/json');
    echo json_encode(['success' => false, 'error' => 'Not permitted']);
    exit;
}

/**
 * Saved with the profile form, like the toggles beside it. bbwa_present marks a POST that
 * actually carried the switch, so an unticked box is told apart from a form without the control.
 */
add_hook('AdminAreaPage', 1, function ($vars) {
    if (bbwa_admin_script_name() !== 'clientsprofile.php'
        || $_SERVER['REQUEST_METHOD'] !== 'POST' || empty($_POST['bbwa_present'])
        || !bbwa_admin_may_use()) {
        return;
    }
    try {
        // the profile form carries WHMCS's own admin token; without it this would be a write
        // reachable by a POST that never came from the form
        $token = generate_token('plain');
        if ($token === '' || !hash_equals((string) $token, (string) ($_POST['token'] ?? ''))) {
            return;
        }
        $clientId = (int) ($_POST['userid'] ?? $_GET['userid'] ?? 0);
        if ($clientId <= 0 || !WADatabase::isInstalled()) {
            return;
        }
        bbwa_set_client_enabled($clientId, empty($_POST['bbwa_enabled']) ? 0 : 1);
    } catch (\Throwable $e) {
        logActivity('BIGBANG WhatsApp profile switch: ' . $e->getMessage());
    }
});

/** Writes the master switch while leaving the client's four category choices alone. */
function bbwa_set_client_enabled($clientId, $on) {
    $prefs = \BigbangWA\WAPrefs::get((int) $clientId);
    $on = $on ? 1 : 0;
    if ((int) ($prefs['wa_enabled'] ?? 1) === $on) {
        return false;
    }
    $prefs['wa_enabled'] = $on;
    \BigbangWA\WAPrefs::save((int) $clientId, $prefs);
    logActivity('WhatsApp messages ' . ($on ? 'enabled' : 'disabled') . ' for this client', (int) $clientId);
    return true;
}

/** The clients list asks here for the WhatsApp state of the rows it is showing. */
add_hook('AdminAreaPage', 2, function ($vars) {
    if (($_GET['module'] ?? '') !== 'bigbang_whatsapp' || ($_POST['bbwa_op'] ?? '') !== 'client_states') {
        return;
    }
    check_token('WHMCS.admin.default');
    bbwa_admin_ajax_gate();
    header('Content-Type: application/json');
    try {
        $ids = array_values(array_filter(array_map('intval', explode(',', (string) ($_POST['ids'] ?? '')))));
        if (!$ids || !WADatabase::isInstalled()) {
            echo json_encode(['success' => true, 'states' => new \stdClass()]);
            exit;
        }
        $ids = array_slice($ids, 0, 500);
        $off = Capsule::table('mod_bbwa_client_preferences')->whereIn('client_id', $ids)
            ->where('wa_enabled', 0)->pluck('client_id')->all();
        $off = array_flip(array_map('intval', $off));
        $numbers = \BigbangWA\WAPhone::fieldMap($ids);
        $rows = Capsule::table('tblclients')->whereIn('id', $ids)->get(['id', 'phonenumber', 'country'])->keyBy('id');
        $states = [];
        foreach ($ids as $id) {
            $row = $rows[$id] ?? null;
            $country = strtolower(trim((string) ($row->country ?? '')));
            $dedicated = $numbers[$id] ?? '';
            $effective = \BigbangWA\WAPhone::pick($dedicated, $row->phonenumber ?? '');
            $states[(string) $id] = [
                'on'      => !isset($off[$id]),
                'n'       => $dedicated,
                // our sending number on a client record: they can never hear from us
                'ours'    => $effective !== '' && \BigbangWA\WAPhone::isOurs($effective, $country),
                // the monitoring number: their messages arrive with us instead of with them
                'monitor' => $effective !== '' && \BigbangWA\WAPhone::isMonitor($effective, $country),
            ];
        }
        echo json_encode(['success' => true, 'states' => $states]);
    } catch (\Throwable $e) {
        echo json_encode(['success' => false, 'error' => $e->getMessage()]);
    }
    exit;
});

/** The summary-page chip posts here; same CSRF token as the module's other admin AJAX. */
add_hook('AdminAreaPage', 2, function ($vars) {
    if (($_GET['module'] ?? '') !== 'bigbang_whatsapp' || ($_POST['bbwa_op'] ?? '') !== 'toggle_client') {
        return;
    }
    check_token('WHMCS.admin.default');
    bbwa_admin_ajax_gate();
    header('Content-Type: application/json');
    try {
        $clientId = (int) ($_POST['client_id'] ?? 0);
        if ($clientId <= 0 || !WADatabase::isInstalled()) {
            echo json_encode(['success' => false, 'error' => 'No client']);
            exit;
        }
        $on = empty($_POST['enabled']) ? 0 : 1;
        bbwa_set_client_enabled($clientId, $on);
        echo json_encode(['success' => true, 'enabled' => $on]);
    } catch (\Throwable $e) {
        echo json_encode(['success' => false, 'error' => $e->getMessage()]);
    }
    exit;
});

add_hook('AdminAreaFooterOutput', 1, function ($vars) {
    $page = bbwa_admin_script_name();
    if (!in_array($page, ['clientsprofile.php', 'clientssummary.php', 'clients.php'], true)) {
        return '';
    }
    try {
        if (!WADatabase::isInstalled() || !bbwa_admin_may_use()) {
            return '';
        }
        if ($page === 'clients.php') {
            return bbwa_clients_column_script(json_encode([
                'token' => generate_token('plain'),
                'url' => 'addonmodules.php?module=bigbang_whatsapp&action=conversations',
            ], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT));
        }
        $clientId = bbwa_admin_client_id();
        if ($clientId <= 0) {
            return '';
        }
        $prefs = \BigbangWA\WAPrefs::get($clientId);
        $on = empty($prefs['wa_enabled']) ? 'false' : 'true';

        if ($page === 'clientssummary.php') {
            $token = generate_token('plain');
            $payload = json_encode([
                'clientId' => $clientId,
                'on' => $on === 'true',
                'token' => $token,
                'url' => 'addonmodules.php?module=bigbang_whatsapp&action=conversations',
            ], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
            return bbwa_summary_chip_script($payload);
        }

        $client = Capsule::table('tblclients')->where('id', $clientId)->first(['country']);
        $country = strtolower(trim((string) ($client->country ?? '')));
        $dedicated = \BigbangWA\WAPhone::field($clientId);
        $accountPhone = (string) Capsule::table('tblclients')->where('id', $clientId)->value('phonenumber');
        // the calling code WHMCS has actually stored on the native phone field, if any
        $phoneDial = preg_match('/^\\+(\\d+)\\./', $accountPhone, $bbwaM) ? $bbwaM[1] : '';
        $payload = json_encode([
            'fieldId' => (int) \BigbangWA\WAPhone::fieldId(),
            'on' => $on === 'true',
            'country' => $country !== '' ? $country : strtolower(WAConfig::defaultCountry()),
            'number' => $dedicated,
            'waIsOurs' => $dedicated !== '' && \BigbangWA\WAPhone::isOurs($dedicated, $country),
            'phoneIsOurs' => $accountPhone !== '' && \BigbangWA\WAPhone::isOurs($accountPhone, $country),
            'waIsMonitor' => $dedicated !== '' && \BigbangWA\WAPhone::isMonitor($dedicated, $country),
            'phoneIsMonitor' => $accountPhone !== '' && \BigbangWA\WAPhone::isMonitor($accountPhone, $country),
            'usingAccountPhone' => $dedicated === '',
            'phoneDial' => $phoneDial,
        ], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
        return bbwa_profile_script($payload);
    } catch (\Throwable $e) {
        logActivity('BIGBANG WhatsApp admin output: ' . $e->getMessage());
        return '';
    }
});

/** Client summary: a WhatsApp Yes/No beside Exempt from Tax, clickable, saving straight away. */
function bbwa_summary_chip_script($payload) {
    return <<<HTML
<script>
(function () {
    var CFG = {$payload};
    function run() {
        var bar = document.querySelector(".clientsummaryactions");
        if (!bar || document.getElementById("bbwastatus")) { return; }

        bar.appendChild(document.createTextNode(" WhatsApp: "));
        var span = document.createElement("span");
        span.id = "bbwastatus";
        span.className = "bbwa-ajaxtoggle";
        span.style.cursor = "pointer";
        span.title = "Turn automatic WhatsApp messages to this client on or off";
        bar.appendChild(span);

        var busy = false;
        function paint(on) {
            span.innerHTML = "";
            var strong = document.createElement("strong");
            strong.className = on ? "textgreen" : "textred";
            strong.textContent = on ? "Yes" : "No";
            span.appendChild(strong);
        }
        paint(CFG.on);

        span.addEventListener("click", function () {
            if (busy) { return; }
            busy = true;
            var next = !CFG.on;
            span.style.opacity = "0.5";
            var body = new URLSearchParams();
            body.append("bbwa_op", "toggle_client");
            body.append("token", CFG.token);
            body.append("client_id", String(CFG.clientId));
            body.append("enabled", next ? "1" : "0");
            fetch(CFG.url, {
                method: "POST", credentials: "same-origin",
                headers: {"Content-Type": "application/x-www-form-urlencoded"},
                body: body.toString()
            }).then(function (r) { return r.json(); }).then(function (j) {
                if (j && j.success) { CFG.on = !!j.enabled; paint(CFG.on); }
                else { alert("Could not change this: " + ((j && j.error) || "unknown error")); }
            }).catch(function (e) {
                alert("Could not change this: " + e);
            }).then(function () {
                busy = false;
                span.style.opacity = "";
            });
        });
    }
    if (document.readyState === "loading") { document.addEventListener("DOMContentLoaded", run); } else { run(); }
})();
</script>
HTML;
}

/**
 * Clients list: one more column saying whether automated WhatsApp reaches each client, and the
 * dedicated number when they have given one. Read only — the switch itself lives on the client's
 * own summary and profile, where a misclick in a 200-row list cannot reach it.
 */
function bbwa_clients_column_script($payload) {
    return <<<HTML
<script>
(function () {
    var CFG = {$payload};
    function run() {
        var tables = document.querySelectorAll("table.datatable");
        var table = null;
        for (var i = 0; i < tables.length; i++) {
            if (tables[i].rows.length > 1 && /userid=/.test(tables[i].innerHTML)) { table = tables[i]; break; }
        }
        if (!table || table.getAttribute("data-bbwa-col") === "1") { return; }
        var header = table.rows[0];
        if (!header || header.cells.length < 3) { return; }
        table.setAttribute("data-bbwa-col", "1");

        var th = document.createElement("th");
        th.textContent = "WhatsApp";
        header.appendChild(th);

        var ids = [], cells = {};
        for (var r = 1; r < table.rows.length; r++) {
            var row = table.rows[r];
            var link = row.querySelector('a[href*="userid="]');
            var m = link ? link.getAttribute("href").match(/userid=(\d+)/) : null;
            var td = document.createElement("td");
            td.style.whiteSpace = "nowrap";
            row.appendChild(td);
            if (!m) { continue; }
            ids.push(m[1]);
            cells[m[1]] = td;
            td.innerHTML = '<span class="text-muted">…</span>';
        }
        if (!ids.length) { return; }

        var body = new URLSearchParams();
        body.append("bbwa_op", "client_states");
        body.append("token", CFG.token);
        body.append("ids", ids.join(","));
        fetch(CFG.url, {
            method: "POST", credentials: "same-origin",
            headers: {"Content-Type": "application/x-www-form-urlencoded"},
            body: body.toString()
        }).then(function (r) { return r.json(); }).then(function (j) {
            if (!j || !j.success) { throw new Error((j && j.error) || "no data"); }
            Object.keys(cells).forEach(function (id) {
                var st = j.states[id];
                var td = cells[id];
                if (!st) { td.innerHTML = ""; return; }
                var html = st.on ? '<strong class="textgreen">Yes</strong>' : '<strong class="textred">No</strong>';
                if (st.n) {
                    html += ' <small class="text-muted" dir="ltr">' + String(st.n).replace(/[<>&"]/g, "") + "</small>";
                }
                if (st.ours) {
                    html += ' <span class="label label-danger" title="This record holds the number we send from, so this client can never be reached">our number</span>';
                } else if (st.monitor) {
                    html += ' <span class="label label-warning" title="This record holds the monitoring number, so this client\'s messages arrive with us instead of with them">monitor number</span>';
                }
                td.innerHTML = html;
            });
        }).catch(function () {
            Object.keys(cells).forEach(function (id) { cells[id].innerHTML = ""; });
        });
    }
    if (document.readyState === "loading") { document.addEventListener("DOMContentLoaded", run); } else { run(); }
})();
</script>
HTML;
}

/**
 * Client profile: put the WhatsApp number directly under the phone number, give it the same
 * width and the same country picker as the phone above it, and add a WhatsApp master switch to
 * the Settings row.
 */
function bbwa_profile_script($payload) {
    return <<<HTML
<script>
(function () {
    var CFG = {$payload};

    function moveNumberUnderPhone() {
        if (!CFG.fieldId) { return null; }
        var input = document.getElementById("customfield" + CFG.fieldId);
        if (!input) { return null; }
        var row = input.closest("tr");
        var phone = document.querySelector('table.form [name="phonenumber"]');
        var phoneRow = phone ? phone.closest("tr") : null;
        if (!row || !phoneRow || row.parentElement !== phoneRow.parentElement) { return input; }
        if (row.previousElementSibling !== phoneRow) {
            // rows beside the phone carry two spacer cells for the left-hand column; match them
            if (row.cells.length === 2) {
                var area = document.createElement("td");
                area.className = "fieldarea form-field-hidden-on-respond";
                row.insertBefore(area, row.cells[0]);
                var label = document.createElement("td");
                label.className = "fieldlabel form-field-hidden-on-respond";
                row.insertBefore(label, row.cells[0]);
            }
            phoneRow.insertAdjacentElement("afterend", row);
        }
        return input;
    }

    /* Same control as the phone number above it: flag, separate dial code, same preferred list.
       The field stores one plain string, so the full international number is written back into
       it on submit — what is stored stays exactly what was stored before. */
    function dressNumberField(input) {
        if (!input || input.getAttribute("data-bbwa-iti") === "1") { return; }
        var phone = document.querySelector('table.form [name="phonenumber"]');
        if (phone && phone.className) {
            // borrow the width class so the box is the size of its neighbours, not the whole cell
            var width = (phone.className.match(/input-\\d+/) || [])[0];
            if (width && input.className.indexOf(width) === -1) { input.className += " " + width; }
        }
        input.removeAttribute("size");

        var jq = window.jQuery;
        if (!jq || !jq.fn || !jq.fn.intlTelInput) { return; }
        input.setAttribute("data-bbwa-iti", "1");
        var preferred = [CFG.country, "us", "gb"].filter(function (c, i, a) { return c && a.indexOf(c) === i; });
        /* The picker is for choosing a country while typing — it must never own the stored value.
           With separateDialCode the widget strips the dial code out of the box and rebuilds it from
           the selected flag, so a number saved without a leading + would be re-homed to the client's
           billing country and written back on the next save. Keeping the dial code inside the box means
           what is posted is exactly what someone typed. autoHideDialCode must stay true, or the widget
           pre-fills an empty field with a bare dial code. */
        jq(input).intlTelInput({
            separateDialCode: false,
            allowDropdown: true,
            nationalMode: false,
            autoHideDialCode: true,
            formatOnDisplay: false,
            initialCountry: CFG.country,
            preferredCountries: preferred
        });
    }

    function addWhatsAppSwitch() {
        if (document.getElementById("bbwa_enabled")) { return; }
        var sibling = document.querySelector('table.form input.slide-toggle-mini');
        if (!sibling) { return; }
        var grid = sibling.closest(".row");
        var form = sibling.closest("form");
        if (!grid || !form) { return; }

        var col = document.createElement("div");
        col.className = "col-sm-6 col-lg-4";
        var label = document.createElement("label");
        label.className = "checkbox-inline toggle bottom-margin-5";
        label.title = "Turn automatic WhatsApp messages to this client on or off";
        var box = document.createElement("input");
        box.type = "checkbox";
        box.name = "bbwa_enabled";
        box.id = "bbwa_enabled";
        box.className = "bbwa-slide-toggle";
        box.checked = !!CFG.on;
        label.appendChild(box);
        label.appendChild(document.createTextNode(" WhatsApp Messages"));
        col.appendChild(label);
        grid.appendChild(col);

        if (!form.querySelector('[name="bbwa_present"]')) {
            var marker = document.createElement("input");
            marker.type = "hidden";
            marker.name = "bbwa_present";
            marker.value = "1";
            form.appendChild(marker);
        }

        var jq = window.jQuery;
        if (jq && jq.fn && jq.fn.bootstrapSwitch) {
            jq("#bbwa_enabled").bootstrapSwitch({
                size: "mini", onText: "ON", offText: "OFF", onColor: "primary", offColor: "default"
            });
        }
    }

    /* Said on the page rather than discovered at send time: a record holding one of our own
       numbers means every automated message comes back to us and the client never hears from us. */
    function warnAboutOurNumber(input) {
        if (!input) { return; }
        var sender = CFG.waIsOurs || (CFG.usingAccountPhone && CFG.phoneIsOurs);
        var monitor = CFG.waIsMonitor || (CFG.usingAccountPhone && CFG.phoneIsMonitor);
        if (!sender && !monitor) { return; }
        var cell = input.closest("td") || input.parentElement;
        if (!cell || cell.querySelector(".bbwa-own-warning")) { return; }
        var note = document.createElement("div");
        note.className = "bbwa-own-warning";
        note.style.cssText = "margin-top:6px;color:#a94442;font-size:12px;line-height:1.5;max-width:420px";
        if (sender) {
            note.textContent = CFG.waIsOurs
                ? "This is the number we send WhatsApp from. Messages to this client would come back to us, so nothing is sent at all — replace it with their own number."
                : "The account phone number above is the number we send WhatsApp from, and it is where messages to this client would go. Add their real number here.";
        } else {
            note.style.color = "#8a6d3b";
            note.textContent = CFG.waIsMonitor
                ? "This is our monitoring number, not the client's. Their automated WhatsApp messages are arriving with us instead of with them."
                : "The account phone number above is our monitoring number, so this client's WhatsApp messages arrive with us instead of with them. Add their own number here.";
        }
        cell.appendChild(note);

        /* The cells are vertically centred, so a two-line warning drags the label 30px below its
           own input. Pin the label to the top of the row and pad it down to the input's centre. */
        var row = cell.closest("tr");
        var labelCell = row ? row.querySelector("td.fieldlabel:not(.form-field-hidden-on-respond)") : null;
        if (labelCell) {
            var offset = input.getBoundingClientRect().top - cell.getBoundingClientRect().top;
            var lineHeight = parseFloat(getComputedStyle(labelCell).lineHeight) || 20;
            labelCell.style.verticalAlign = "top";
            labelCell.style.paddingTop = Math.max(0, Math.round(offset + (input.offsetHeight - lineHeight) / 2)) + "px";
        }
    }

    /* WHMCS dresses the native Phone Number field with its own picker, and that picker rebuilds the
       stored calling code from the client's COUNTRY rather than from the number. A client billed in
       one country whose phone belongs to another therefore loses the real code on any save of the
       profile, even an untouched one, and the reminders go to a stranger. Point the flag at the code
       the number already carries, so an untouched save round-trips byte-identical. */
    function protectNativePhone(tries) {
        var jq = window.jQuery;
        if (!CFG.phoneDial || !jq || !jq.fn || !jq.fn.intlTelInput) { return; }
        var phone = document.querySelector('table.form [name="phonenumber"]');
        if (!phone) { return; }
        var data = null;
        try { data = jq(phone).intlTelInput("getSelectedCountryData"); } catch (e) { data = null; }
        if (!data || !data.dialCode) {
            // WHMCS initialises its picker on DOM ready too; wait for it rather than racing it
            if ((tries || 0) < 40) { setTimeout(function () { protectNativePhone((tries || 0) + 1); }, 75); }
            return;
        }
        if (String(data.dialCode) === String(CFG.phoneDial)) { return; }
        var list = jq.fn.intlTelInput.getCountryData ? jq.fn.intlTelInput.getCountryData() : [];
        var iso = "", best = null;
        // the list is alphabetical, so +1 would land on Canada; the library's own priority picks the US
        for (var i = 0; i < list.length; i++) {
            if (String(list[i].dialCode) !== String(CFG.phoneDial)) { continue; }
            var p = typeof list[i].priority === "number" ? list[i].priority : 0;
            if (best === null || p < best) { best = p; iso = list[i].iso2; }
        }
        if (!iso) { return; }
        var before = phone.value;
        try { jq(phone).intlTelInput("setCountry", iso); } catch (e) { return; }
        if (phone.value !== before) { phone.value = before; }
        // WHMCS rebuilds the saved number from this hidden companion; setCountry may not fire countrychange
        var hidden = document.getElementById("populatedCountryCode" + (phone.getAttribute("name") || "phonenumber"));
        if (hidden) { hidden.value = String(CFG.phoneDial); }
    }

    function run() {
        var input = null;
        try { input = moveNumberUnderPhone(); } catch (e) {}
        try { dressNumberField(input); } catch (e) {}
        try { warnAboutOurNumber(input); } catch (e) {}
        try { addWhatsAppSwitch(); } catch (e) {}
        try { protectNativePhone(0); } catch (e) {}
    }
    if (document.readyState === "loading") { document.addEventListener("DOMContentLoaded", run); } else { run(); }
})();
</script>
HTML;
}

/* Display helpers of the Conversations page */
require_once __DIR__ . '/includes/ui/bbwa_attachments_ui.php';
require_once __DIR__ . '/includes/ui/bbwa_layout_ui.php';
require_once __DIR__ . '/includes/ui/bbwa_links_ui.php';
