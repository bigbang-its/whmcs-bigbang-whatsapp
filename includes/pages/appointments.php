<?php
use WHMCS\Database\Capsule;
use BigbangWA\WAAppointments;
use BigbangWA\WAConfig;
use BigbangWA\WALists;

/**
 * Appointments — schedule, track and remind. Appointments arrive automatically from WhatsApp
 * conversations (when the agent detects a confirmed day + time) and can be added or edited here.
 * Every appointment reminds both the customer (their local time) and the owner (business time) at
 * 60, 30 and 10 minutes before it starts.
 */
function bbwa_appointments_page($vars) {
    $base = bbwa_base_url('appointments');
    $adminId = (int) ($_SESSION['adminid'] ?? 0);
    $notice = '';

    if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['op'])) {
        check_token('WHMCS.admin.default');
        $r = null;
        switch ($_POST['op']) {
            case 'add':
            case 'edit':
                $r = bbwa_appt_save($_POST, $adminId);
                break;
            case 'cancel':
                $r = WAAppointments::setStatus((int) ($_POST['id'] ?? 0), 'cancelled');
                $r['message'] = $r['success'] ? 'Appointment cancelled — its pending reminders were stopped.' : ($r['error'] ?? '');
                break;
            case 'done':
                $r = WAAppointments::setStatus((int) ($_POST['id'] ?? 0), 'done');
                $r['message'] = $r['success'] ? 'Marked done.' : ($r['error'] ?? '');
                break;
            case 'reopen':
                $r = WAAppointments::setStatus((int) ($_POST['id'] ?? 0), 'scheduled');
                $r['message'] = $r['success'] ? 'Reopened. Edit the time to rebuild reminders.' : ($r['error'] ?? '');
                break;
            case 'delete':
                $r = WAAppointments::delete((int) ($_POST['id'] ?? 0));
                $r['message'] = 'Appointment deleted.';
                break;
            case 'toggle_enabled':
                $new = WAConfig::isOn('appt_enabled') ? 'off' : 'on';
                WAConfig::set('appt_enabled', $new);
                $r = ['success' => true, 'message' => $new === 'on'
                    ? 'Appointments feature enabled — detection and reminders are active.'
                    : 'Appointments feature disabled — detection and reminders are paused.'];
                break;
            case 'settings':
                WAConfig::set('appt_enabled', ($_POST['appt_enabled'] ?? '') === 'on' ? 'on' : 'off');
                WAConfig::set('appt_owner_number', preg_replace('/\D/', '', (string) ($_POST['appt_owner_number'] ?? '')));
                $tz = trim((string) ($_POST['appt_business_tz'] ?? ''));
                if ($tz !== '' && in_array($tz, \DateTimeZone::listIdentifiers(), true)) {
                    WAConfig::set('appt_business_tz', $tz);
                }
                WAConfig::set('appt_reminder_template', trim((string) ($_POST['appt_reminder_template'] ?? '')));
                $r = ['success' => true, 'message' => 'Settings saved.'];
                break;
        }
        if ($r) {
            $notice = bbwa_alert(!empty($r['success']), $r['message'] ?? ($r['error'] ?? ''));
        }
    }

    $editing = null;
    if (($_GET['view'] ?? '') === 'edit' && (int) ($_GET['id'] ?? 0) > 0) {
        $editing = Capsule::table('mod_bbwa_appointments')->where('id', (int) $_GET['id'])->first();
    }

    $html = $notice;
    $html .= bbwa_appt_toolbar();
    $html .= '<div class="row"><div class="col-md-4">' . bbwa_appt_form($editing) . bbwa_appt_settings_panel() . '</div>';
    $html .= '<div class="col-md-8">' . bbwa_appt_list() . '</div></div>';
    return $html;
}

/** Parse the add/edit form, convert the local wall-clock to UTC in the chosen zone, store it. */
function bbwa_appt_save(array $post, $adminId) {
    $phone = preg_replace('/\D/', '', (string) ($post['phone'] ?? ''));
    if ($phone === '') {
        return ['success' => false, 'error' => 'Enter the customer WhatsApp number.'];
    }
    $date = trim((string) ($post['date'] ?? ''));
    $time = trim((string) ($post['time'] ?? ''));
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) || !preg_match('/^\d{1,2}:\d{2}$/', $time)) {
        return ['success' => false, 'error' => 'Pick a valid date and time.'];
    }
    $clients = [];
    try {
        $clients = WALists::clientsByPhone();
    } catch (\Throwable $e) {
    }
    $clientId = isset($clients[$phone]) ? (int) $clients[$phone]->id : 0;
    $tz = trim((string) ($post['tz'] ?? '')) ?: WAAppointments::clientTz($clientId, $phone);
    $startUtc = WAAppointments::localToUtc($date . ' ' . $time, $tz);
    $title = bbwa_raw($post['title'] ?? '');
    $notes = bbwa_raw($post['notes'] ?? '');

    if (($post['op'] ?? '') === 'edit' && (int) ($post['id'] ?? 0) > 0) {
        $id = (int) $post['id'];
        Capsule::table('mod_bbwa_appointments')->where('id', $id)->update([
            'title' => mb_substr(trim($title) ?: 'Appointment', 0, 191),
            'client_tz' => $tz,
            'notes' => $notes,
            'updated_at' => date('Y-m-d H:i:s'),
        ]);
        $res = WAAppointments::reschedule($id, $startUtc);
        $res['message'] = $res['success'] ? 'Appointment updated and reminders rebuilt.' : ($res['error'] ?? '');
        return $res;
    }

    $res = WAAppointments::create($phone, $clientId, $title, $startUtc, $tz, 'manual', $adminId, $notes);
    $res['message'] = $res['success'] ? 'Appointment scheduled. Reminders set for the customer and the owner.' : ($res['error'] ?? '');
    return $res;
}

function bbwa_appt_toolbar() {
    $enabled = WAConfig::isOn('appt_enabled');
    $owner = preg_replace('/\D/', '', (string) (WAConfig::get('appt_owner_number') ?: WAConfig::get('monitor_copy_number')));
    $tpl = trim((string) WAConfig::get('appt_reminder_template'));
    $bits = [];
    $bits[] = $enabled
        ? '<span class="label label-success">Feature ON</span>'
        : '<span class="label label-default">Feature OFF</span>';
    $bits[] = $owner !== '' ? 'Owner reminders → <code>+' . bbwa_h($owner) . '</code>' : '<span class="text-danger">No owner number set</span>';
    $bits[] = 'Timezone basis: customer local · owner sees ' . bbwa_h(WAAppointments::bizTz());
    $bits[] = $tpl !== '' ? 'Template: <code>' . bbwa_h($tpl) . '</code>' : '<span class="text-muted">Sending as text (inside 24h window only)</span>';
    $token = generate_token('WHMCS.admin.default');
    $toggle = '<form method="post" style="display:inline;margin-left:12px">' . $token
        . '<input type="hidden" name="op" value="toggle_enabled">'
        . '<button class="btn btn-xs btn-' . ($enabled ? 'danger' : 'success') . '">'
        . ($enabled ? 'Disable feature' : 'Enable feature') . '</button></form>';
    return '<div class="alert alert-' . ($enabled ? 'info' : 'warning') . '" style="padding:8px 14px">⏰ ' . implode(' &nbsp;·&nbsp; ', $bits) . $toggle . '</div>';
}

function bbwa_appt_form($editing) {
    $token = generate_token('WHMCS.admin.default');
    $isEdit = (bool) $editing;
    $phone = $isEdit ? (string) $editing->phone : '';
    $title = $isEdit ? (string) $editing->title : '';
    $notes = $isEdit ? (string) $editing->notes : '';
    $tzSel = $isEdit ? (string) $editing->client_tz : WAAppointments::bizTz();
    $dateVal = '';
    $timeVal = '';
    if ($isEdit) {
        $loc = WAAppointments::renderInTz($editing->starts_at, (string) $editing->client_tz);
        $parts = explode(' ', $loc['datetime']);
        $dateVal = $parts[0] ?? '';
        $timeVal = $parts[1] ?? '';
    }
    $heading = $isEdit ? 'Edit appointment #' . (int) $editing->id : 'New appointment';
    $h = '<div class="panel panel-primary"><div class="panel-heading">' . $heading . '</div><div class="panel-body">';
    $h .= '<form method="post">' . $token . '<input type="hidden" name="op" value="' . ($isEdit ? 'edit' : 'add') . '">';
    if ($isEdit) {
        $h .= '<input type="hidden" name="id" value="' . (int) $editing->id . '">';
    }
    $h .= '<div class="form-group"><label>Customer WhatsApp number</label><input type="text" name="phone" class="form-control" value="' . bbwa_h($phone) . '" placeholder="15551234567" ' . ($isEdit ? 'readonly' : 'required') . '></div>';
    $h .= '<div class="form-group"><label>Purpose / title</label><input type="text" name="title" class="form-control" value="' . bbwa_h($title) . '" placeholder="e.g. Consultation call"></div>';
    $h .= '<div class="row"><div class="col-xs-6"><div class="form-group"><label>Date</label><input type="date" name="date" class="form-control" value="' . bbwa_h($dateVal) . '" required></div></div>';
    $h .= '<div class="col-xs-6"><div class="form-group"><label>Time</label><input type="time" name="time" class="form-control" value="' . bbwa_h($timeVal) . '" required></div></div></div>';
    $h .= '<div class="form-group"><label>Time is in</label>' . bbwa_tz_select('tz', $tzSel) . '<p class="help-block" style="margin-bottom:0">Default = the customer\'s timezone. The owner is always reminded in ' . bbwa_h(WAAppointments::bizTz()) . '.</p></div>';
    $h .= '<div class="form-group"><label>Notes (internal)</label><textarea name="notes" class="form-control" rows="2">' . bbwa_h($notes) . '</textarea></div>';
    $h .= '<button class="btn btn-primary btn-block">' . ($isEdit ? 'Save &amp; rebuild reminders' : 'Schedule appointment') . '</button>';
    if ($isEdit) {
        $h .= '<a href="' . bbwa_base_url('appointments') . '" class="btn btn-link btn-block">Cancel edit</a>';
    }
    $h .= '</form></div></div>';
    return $h;
}

function bbwa_appt_settings_panel() {
    $token = generate_token('WHMCS.admin.default');
    $enabled = WAConfig::isOn('appt_enabled');
    $owner = preg_replace('/\D/', '', (string) WAConfig::get('appt_owner_number'));
    $bizTz = WAAppointments::bizTz();
    $tpl = trim((string) WAConfig::get('appt_reminder_template'));
    $h = '<div class="panel panel-default"><div class="panel-heading">Settings</div><div class="panel-body">';
    $h .= '<form method="post">' . $token . '<input type="hidden" name="op" value="settings">';
    $h .= '<div class="checkbox"><label><input type="checkbox" name="appt_enabled" value="on"' . ($enabled ? ' checked' : '') . '> Enable appointments: send the reminders, and detect appointments from conversations when an AI key is saved</label></div>';
    $h .= '<div class="form-group"><label>Owner reminder number</label><input type="text" name="appt_owner_number" class="form-control" value="' . bbwa_h($owner) . '" placeholder="15551234567 (blank = use monitoring number)"></div>';
    $h .= '<div class="form-group"><label>Owner timezone</label>' . bbwa_tz_select('appt_business_tz', $bizTz) . '</div>';
    $h .= '<div class="form-group"><label>Reminder template (optional)</label><input type="text" name="appt_reminder_template" class="form-control" value="' . bbwa_h($tpl) . '" placeholder="e.g. appointment_reminder|en"><p class="help-block" style="margin-bottom:0">An APPROVED template lets reminders go out even outside the 24-hour window. Blank = send as text (only inside an open window).</p></div>';
    $h .= '<button class="btn btn-default btn-block">Save settings</button>';
    $h .= '</form></div></div>';
    return $h;
}

function bbwa_tz_select($name, $selected) {
    $zones = array_values(array_unique(array_merge([
        'Asia/Dubai', 'Asia/Riyadh', 'Asia/Qatar', 'Asia/Bahrain', 'Asia/Kuwait', 'Asia/Muscat',
        'Africa/Cairo', 'Asia/Amman', 'Asia/Beirut', 'Asia/Damascus', 'Asia/Baghdad', 'Asia/Hebron',
        'Africa/Khartoum', 'Africa/Tripoli', 'Africa/Casablanca', 'Africa/Algiers', 'Africa/Tunis',
        'Europe/Istanbul', 'Asia/Kolkata', 'Asia/Karachi', 'Europe/London', 'Europe/Paris', 'Europe/Berlin',
        'America/New_York', 'America/Los_Angeles', 'UTC',
    ], \DateTimeZone::listIdentifiers())));
    if ($selected !== '' && !in_array($selected, $zones, true)) {
        array_unshift($zones, $selected);
    }
    $o = '';
    foreach ($zones as $z) {
        $o .= '<option value="' . bbwa_h($z) . '"' . ($z === $selected ? ' selected' : '') . '>' . bbwa_h($z) . '</option>';
    }
    return '<select name="' . bbwa_h($name) . '" class="form-control">' . $o . '</select>';
}

function bbwa_appt_list() {
    $now = gmdate('Y-m-d H:i:s');
    $rows = Capsule::table('mod_bbwa_appointments')->orderByRaw(
        "CASE WHEN status='scheduled' AND starts_at >= '" . $now . "' THEN 0 ELSE 1 END, starts_at ASC"
    )->limit(300)->get();

    if (!count($rows)) {
        return '<div class="panel panel-default"><div class="panel-heading">Appointments</div><div class="panel-body text-muted">No appointments yet. They appear here automatically when a day and time are agreed in a WhatsApp chat, or add one on the left.</div></div>';
    }

    $clients = [];
    try {
        $clients = WALists::clientsByPhone();
    } catch (\Throwable $e) {
    }
    $token = generate_token('WHMCS.admin.default');
    $bizTz = WAAppointments::bizTz();

    $h = '<div class="panel panel-default"><div class="panel-heading">Appointments <small class="text-muted">(' . count($rows) . ')</small></div>';
    $h .= '<table class="table table-condensed table-hover" style="margin:0"><thead><tr>'
        . '<th>When (' . bbwa_h($bizTz) . ')</th><th>Customer local</th><th>Who</th><th>Purpose</th><th>Src</th><th>Reminders</th><th>Status</th><th></th></tr></thead><tbody>';
    foreach ($rows as $a) {
        $biz = WAAppointments::renderInTz($a->starts_at, $bizTz);
        $cli = WAAppointments::renderInTz($a->starts_at, (string) $a->client_tz);
        $name = isset($clients[$a->phone]) ? bbwa_h(trim(($clients[$a->phone]->firstname ?? '') . ' ' . ($clients[$a->phone]->lastname ?? ''))) : '';
        $who = ($name !== '' ? $name . '<br>' : '') . '<small class="text-muted">+' . bbwa_h($a->phone) . '</small>';
        $rem = WAAppointments::reminderSummary((int) $a->id);
        $remBadge = '<span class="label label-success">' . $rem['sent'] . ' sent</span>';
        if ($rem['pending']) {
            $remBadge .= ' <span class="label label-info">' . $rem['pending'] . ' due</span>';
        }
        if ($rem['failed']) {
            $remBadge .= ' <span class="label label-danger">' . $rem['failed'] . '</span>';
        }
        $statusMap = ['scheduled' => 'primary', 'done' => 'success', 'cancelled' => 'default'];
        $past = strtotime((string) $a->starts_at . ' UTC') < time();
        $statusLabel = '<span class="label label-' . ($statusMap[$a->status] ?? 'default') . '">' . bbwa_h($a->status) . '</span>';
        if ($a->status === 'scheduled' && $past) {
            $statusLabel .= ' <span class="label label-warning">passed</span>';
        }
        $srcBadge = $a->source === 'ai' ? '<span class="label label-info" title="Detected from the conversation">AI</span>' : '<span class="label label-default">manual</span>';

        $actions = '<div class="btn-group btn-group-xs">';
        $actions .= '<a href="' . bbwa_base_url('appointments') . '&view=edit&id=' . (int) $a->id . '" class="btn btn-default">Edit</a>';
        $actions .= '<button type="button" class="btn btn-default dropdown-toggle" data-toggle="dropdown">▾</button><ul class="dropdown-menu dropdown-menu-right">';
        if ($a->status === 'scheduled') {
            $actions .= '<li>' . bbwa_appt_act($token, 'done', (int) $a->id, 'Mark done') . '</li>';
            $actions .= '<li>' . bbwa_appt_act($token, 'cancel', (int) $a->id, 'Cancel (stop reminders)') . '</li>';
        } else {
            $actions .= '<li>' . bbwa_appt_act($token, 'reopen', (int) $a->id, 'Reopen') . '</li>';
        }
        $actions .= '<li class="divider"></li><li>' . bbwa_appt_act($token, 'delete', (int) $a->id, 'Delete', true) . '</li>';
        $actions .= '</ul></div>';

        $h .= '<tr>'
            . '<td><strong>' . bbwa_h($biz['weekday']) . '</strong><br>' . bbwa_h($biz['date']) . ' ' . bbwa_h($biz['time']) . '</td>'
            . '<td>' . bbwa_h($cli['time']) . '<br><small class="text-muted">' . bbwa_h($cli['tz']) . '</small></td>'
            . '<td>' . $who . '</td>'
            . '<td>' . bbwa_h(html_entity_decode((string) $a->title, ENT_QUOTES, 'UTF-8')) . '</td>'
            . '<td>' . $srcBadge . '</td>'
            . '<td>' . $remBadge . '</td>'
            . '<td>' . $statusLabel . '</td>'
            . '<td class="text-right">' . $actions . '</td>'
            . '</tr>';
    }
    $h .= '</tbody></table></div>';
    return $h;
}

function bbwa_appt_act($token, $op, $id, $label, $danger = false) {
    $confirm = $danger ? ' onsubmit="return confirm(\'Delete this appointment and its reminders?\')"' : '';
    return '<form method="post" style="margin:0"' . $confirm . '>' . $token
        . '<input type="hidden" name="op" value="' . $op . '"><input type="hidden" name="id" value="' . (int) $id . '">'
        . '<button class="btn btn-link btn-block" style="text-align:left;padding:3px 20px' . ($danger ? ';color:#c9302c' : '') . '">' . bbwa_h($label) . '</button></form>';
}
