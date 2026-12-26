<?php
use BigbangWA\WACampaign;
use BigbangWA\WAConfig;
use BigbangWA\WAFilters;
use BigbangWA\WALists;
use BigbangWA\WAPrefs;
use BigbangWA\WATemplates;

function bbwa_read_filters(array $src, array $files = [], $editId = 0, $persist = false) {
    $f = [];
    $mode = $src['audience_mode'] ?? 'filters';
    if ($mode === 'selected') {
        $ids = array_values(array_filter(array_map('intval', (array) ($src['include_clients'] ?? []))));
        return ['include_clients' => $ids ?: [0]];
    }
    if ($mode === 'list') {
        if (!empty($files['numbers_file']['tmp_name']) && is_uploaded_file($files['numbers_file']['tmp_name'])) {
            if ($persist) {
                $r = WALists::createFromFile($files['numbers_file']['tmp_name'], $files['numbers_file']['name'], bbwa_raw($src['list_tag'] ?? ''), (int) ($_SESSION['adminid'] ?? 0));
                if (empty($r['success'])) {
                    return ['list_id' => 0, 'numbers_error' => $r['error']];
                }
                return ['list_id' => $r['list_id'], 'numbers_stats' => $r['stats'], 'numbers_invalid' => $r['invalid_samples'], 'list_created' => true];
            }
            $parsed = WAFilters::parseNumbersFile($files['numbers_file']['tmp_name'], $files['numbers_file']['name'], WAConfig::defaultCountryCode());
            if (empty($parsed['success'])) {
                return ['numbers' => [], 'numbers_error' => $parsed['error'], 'numbers_stats' => $parsed['stats'] ?? []];
            }
            return ['numbers' => array_map('strval', $parsed['numbers']), 'numbers_stats' => $parsed['stats'], 'numbers_invalid' => $parsed['invalid_samples']];
        }
        $listId = (int) ($src['list_id'] ?? 0);
        if ($listId && WALists::get($listId)) {
            return ['list_id' => $listId];
        }
        if ($editId && ($existing = WACampaign::get($editId)) && !empty($existing->filters['list_id'])) {
            return ['list_id' => (int) $existing->filters['list_id']];
        }
        return ['list_id' => 0, 'numbers_error' => 'Choose a saved list or upload a file'];
    }

    if (!empty($src['client_status'])) {
        $f['client_status'] = array_values(array_intersect((array) $src['client_status'], ['Active', 'Inactive', 'Closed']));
    }
    foreach (['min_spend', 'max_spend'] as $k) {
        if (isset($src[$k]) && $src[$k] !== '') {
            $f[$k] = (float) $src[$k];
        }
    }
    if (!empty($src['country'])) {
        $f['country'] = array_values(array_filter(array_map('strtoupper', (array) $src['country'])));
    }
    foreach (['inactive_days', 'service_type', 'domain_expiring_days'] as $k) {
        if (!empty($src[$k])) {
            $f[$k] = (int) $src[$k];
        }
    }
    foreach (['invoice_status' => WAFilters::INVOICE_STATUSES, 'service_status' => WAFilters::SERVICE_STATUSES, 'domain_status' => WAFilters::DOMAIN_STATUSES] as $k => $allowed) {
        if (!empty($src[$k])) {
            $f[$k] = array_values(array_intersect(array_map('bbwa_raw', (array) $src[$k]), $allowed));
        }
    }
    if (!empty($src['exclude_clients'])) {
        $f['exclude_clients'] = array_values(array_filter(array_map('intval', preg_split('/[\s,]+/', (string) $src['exclude_clients']))));
    }
    return $f;
}

function bbwa_describe_filters(array $f) {
    if (!$f) {
        return 'All clients with a phone number';
    }
    if (!empty($f['list_id'])) {
        $list = WALists::get((int) $f['list_id']);
        return $list
            ? 'list <a href="' . bbwa_base_url('lists') . '&id=' . $list->id . '">' . bbwa_h($list->tag) . '</a> — ' . (int) $list->active . ' active numbers'
            : 'list #' . (int) $f['list_id'] . ' (deleted)';
    }
    $parts = [];
    if (!empty($f['include_clients'])) $parts[] = 'selected clients: ' . count($f['include_clients']);
    if (!empty($f['client_status'])) $parts[] = 'status: ' . implode('/', $f['client_status']);
    if (isset($f['min_spend'])) $parts[] = 'spend ≥ ' . $f['min_spend'];
    if (isset($f['max_spend'])) $parts[] = 'spend ≤ ' . $f['max_spend'];
    if (!empty($f['country'])) $parts[] = 'country: ' . implode(',', $f['country']);
    if (!empty($f['inactive_days'])) $parts[] = 'inactive ' . $f['inactive_days'] . 'd';
    if (!empty($f['service_status'])) $parts[] = 'service: ' . implode('/', $f['service_status']);
    if (!empty($f['domain_status'])) $parts[] = 'domain: ' . implode('/', $f['domain_status']);
    if (!empty($f['domain_expiring_days'])) $parts[] = 'domain expiring ≤ ' . $f['domain_expiring_days'] . 'd';
    if (!empty($f['invoice_status'])) $parts[] = 'invoice: ' . implode('/', $f['invoice_status']);
    if (!empty($f['service_type'])) $parts[] = 'product #' . $f['service_type'];
    if (!empty($f['exclude_clients'])) $parts[] = 'excl. ' . count($f['exclude_clients']);
    return bbwa_h(implode(' · ', $parts));
}

function bbwa_report_button($campaignId) {
    return ' <a class="btn btn-sm btn-primary" style="margin-left:12px" href="' . bbwa_base_url('campaigns') . '&view=stats&id=' . (int) $campaignId . '">Open delivery report</a>';
}

function bbwa_send_notice($campaignId, array $send) {
    if (!$send['success']) {
        return bbwa_alert(false, $send['error']);
    }
    $text = 'Campaign #' . (int) $campaignId . ': ' . $send['sent'] . ' accepted by Meta, ' . $send['failed'] . ' failed, ' . $send['skipped'] . ' skipped';
    if (!empty($send['remaining'])) {
        $text .= ' — ' . $send['remaining'] . ' still queued, the WHMCS cron continues sending in the background';
    }
    return '<div class="alert alert-' . (!empty($send['remaining']) ? 'info' : 'success') . '">' . bbwa_h($text) . bbwa_report_button($campaignId) . '</div>';
}

function bbwa_numbers_summary(array $filters) {
    if (!isset($filters['numbers_stats'])) {
        return '';
    }
    $s = $filters['numbers_stats'];
    $html = '<br><strong>File cleaned:</strong> ' . (int) $s['rows'] . ' rows read → <strong>' . (int) $s['valid'] . ' valid unique numbers</strong>'
          . '; removed ' . (int) $s['duplicates'] . ' duplicates, ' . (int) $s['invalid'] . ' invalid, ' . (int) $s['blacklisted'] . ' blacklisted.';
    if (!empty($filters['list_created']) && !empty($filters['list_id'])) {
        $html .= '<br><a class="btn btn-sm btn-info" style="margin-top:6px" href="' . bbwa_base_url('lists') . '&id=' . (int) $filters['list_id'] . '">Review the numbers and the "not uploaded" report (list #' . (int) $filters['list_id'] . ')</a>';
    }
    if (!empty($filters['numbers_invalid'])) {
        $html .= '<br><small>Invalid samples: ' . bbwa_h(implode(' · ', array_slice($filters['numbers_invalid'], 0, 10))) . '</small>';
    }
    return $html;
}

function bbwa_campaigns_page($vars) {
    $view = $_GET['view'] ?? 'list';
    $notice = '';

    if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['op'])) {
        check_token('WHMCS.admin.default');
        $op = $_POST['op'];
        $id = (int) ($_POST['id'] ?? 0);

        if ($op === 'create' || $op === 'update') {
            $editing = $op === 'update' ? $id : 0;
            [$data, $errors] = bbwa_campaign_from_post($_POST, $editing);
            $mode = $_POST['send_mode'] ?? 'draft';

            if ($editing) {
                $existing = WACampaign::get($editing);
                if (!$existing || !in_array($existing->status, WACampaign::EDITABLE, true)) {
                    $errors[] = 'This campaign can no longer be edited';
                }
            }
            if (!$errors) {
                $res = $editing ? WACampaign::update($editing, $data) : WACampaign::create($data);
                if (!$res['success']) {
                    $errors[] = $res['error'];
                }
            }
            if ($errors) {
                $old = $_POST;
                $old['template_key'] = bbwa_raw($_POST['template_key'] ?? '');
                $old['params'] = WATemplates::paramsFromPost($_POST, 'tpl');
                return '<div class="alert alert-danger">' . implode('<br>', array_map('bbwa_h', $errors)) . '</div>' . bbwa_campaign_form($old, $editing);
            }
            if ($mode === 'now') {
                $notice = bbwa_send_notice($res['campaign_id'], WACampaign::sendNow($res['campaign_id']));
            } else {
                $notice = '<div class="alert alert-success">Campaign saved (' . ($mode === 'schedule' ? 'scheduled' : 'draft') . ')' . bbwa_numbers_summary($data['filters']) . '</div>';
            }
            $view = 'list';
        } elseif ($op === 'send' && $id) {
            $notice = bbwa_send_notice($id, WACampaign::sendNow($id));
        } elseif ($op === 'delete' && $id) {
            WACampaign::delete($id);
            $notice = '<div class="alert alert-info">Campaign #' . $id . ' deleted</div>';
        } elseif ($op === 'cancel' && $id) {
            WACampaign::cancelSchedule($id);
            $notice = '<div class="alert alert-info">Schedule cancelled, campaign is a draft again</div>';
        }
    }

    switch ($view) {
        case 'new':
            $preset = !empty($_GET['list_id']) ? ['audience_mode' => 'list', 'list_id' => (int) $_GET['list_id']] : [];
            return $notice . bbwa_campaign_form($preset, 0);
        case 'edit':
            $c = WACampaign::get((int) ($_GET['id'] ?? 0));
            if (!$c || !in_array($c->status, WACampaign::EDITABLE, true)) {
                return bbwa_alert(false, 'Only draft, scheduled or failed campaigns can be edited') . bbwa_campaign_list();
            }
            return $notice . bbwa_campaign_form(WACampaign::toFormValues($c), (int) $c->id);
        case 'stats':
            return $notice . bbwa_campaign_stats((int) ($_GET['id'] ?? 0));
        default:
            return $notice . bbwa_campaign_list();
    }
}

/**
 * Stores an uploaded header media file (image or video) in the module's media/ folder and returns
 * its https URL, so a template's media header can be filled by upload instead of pasting a link.
 * JPG/PNG up to 5 MB, or MP4 video up to 16 MB.
 */
function bbwa_store_header_image(array $file) {
    $tmp = (string) ($file['tmp_name'] ?? '');
    if ($tmp === '' || !is_uploaded_file($tmp)) {
        return ['success' => false, 'error' => 'File upload failed'];
    }
    $mime = '';
    if (function_exists('finfo_open')) {
        $fi = finfo_open(FILEINFO_MIME_TYPE);
        $mime = (string) finfo_file($fi, $tmp);
        finfo_close($fi);
    } elseif (function_exists('mime_content_type')) {
        $mime = (string) mime_content_type($tmp);
    }
    // [extension, max MB, is image]
    $map = ['image/jpeg' => ['jpg', 5, true], 'image/png' => ['png', 5, true], 'video/mp4' => ['mp4', 16, false]];
    if (!isset($map[$mime])) {
        // some servers mislabel mp4 as application/octet-stream — fall back to the extension
        $byExt = ['jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png', 'mp4' => 'video/mp4'];
        $ename = strtolower(pathinfo((string) ($file['name'] ?? ''), PATHINFO_EXTENSION));
        if (isset($byExt[$ename])) {
            $mime = $byExt[$ename];
        }
    }
    if (!isset($map[$mime])) {
        return ['success' => false, 'error' => 'Only JPG, PNG or MP4 files are allowed for the header'];
    }
    [$ext, $maxMb, $isImage] = $map[$mime];
    if ((int) ($file['size'] ?? 0) > $maxMb * 1024 * 1024) {
        return ['success' => false, 'error' => 'The header file must be ' . $maxMb . ' MB or smaller'];
    }
    if ($isImage && !@getimagesize($tmp)) {
        return ['success' => false, 'error' => 'The image is not a valid JPG or PNG'];
    }
    // Meta downloads the header from here, so this one folder is public. It holds only files an admin
    // uploads for a template header; the name cannot be guessed and nothing in it can be executed.
    $dir = dirname(__DIR__, 2) . '/media';
    $name = 'hdr_' . date('Ymd') . '_' . bin2hex(random_bytes(16)) . '.' . $ext;
    if (!is_dir($dir) || !@move_uploaded_file($tmp, $dir . '/' . $name)) {
        return ['success' => false, 'error' => 'Could not save the file - make modules/addons/bigbang_whatsapp/media writable'];
    }
    @chmod($dir . '/' . $name, 0644);
    return ['success' => true, 'url' => \BigbangWA\WAFacts::portalUrl() . '/modules/addons/bigbang_whatsapp/media/' . $name];
}

function bbwa_campaign_from_post(array $src, $editId = 0) {
    $name = trim(bbwa_raw($src['campaign_name'] ?? ''));
    $mode = $src['send_mode'] ?? 'draft';
    $schedule = trim((string) ($src['schedule_time'] ?? ''));
    $template = WATemplates::findByKey(bbwa_raw($src['template_key'] ?? ''));
    $uploadError = null;
    // Header image: an uploaded file is hosted and used as the media link, so the owner can provide either a link or a file.
    if (!empty($_FILES['tpl_header_media_file']['name']) && (int) ($_FILES['tpl_header_media_file']['error'] ?? 4) === UPLOAD_ERR_OK) {
        $stored = bbwa_store_header_image($_FILES['tpl_header_media_file']);
        if ($stored['success']) {
            $src['tpl_header_media'] = $stored['url'];
        } else {
            $uploadError = $stored['error'];
        }
    }
    $params = WATemplates::paramsFromPost($src, 'tpl');
    $errors = [];
    if ($uploadError) $errors[] = $uploadError;

    if ($name === '') $errors[] = 'Campaign name is required';
    if (!$template) {
        $errors[] = 'Choose an approved template';
    } elseif ($template->status !== 'APPROVED') {
        $errors[] = 'Template "' . $template->name . '" is ' . $template->status . ', not APPROVED';
    } else {
        // dry run with a fully populated sample client: catches variables left empty in the form
        $sample = ['firstname' => 'Sample', 'lastname' => 'Client', 'company' => 'Company', 'email' => 'client@example.com'];
        $built = WATemplates::build($template, $params, WATemplates::contextFor($sample));
        if (!$built['success']) {
            $errors[] = 'Template variables: ' . $built['error'];
        }
    }
    if ($mode === 'schedule' && (!$schedule || strtotime($schedule) === false)) $errors[] = 'Schedule time is required';
    if (($src['audience_mode'] ?? 'filters') === 'selected' && empty($src['include_clients'])) $errors[] = 'Pick at least one client';

    $filters = $errors ? [] : bbwa_read_filters($src, $_FILES, $editId, true);
    if (!empty($filters['numbers_error'])) {
        $errors[] = 'Numbers list: ' . $filters['numbers_error'];
    }

    $type = array_key_exists($src['campaign_type'] ?? '', WAPrefs::TYPES) ? $src['campaign_type'] : 'marketing';
    $data = [
        'campaign_name' => mb_substr($name, 0, 255),
        'campaign_tag' => mb_substr(trim(bbwa_raw($src['campaign_tag'] ?? '')), 0, 50) ?: null,
        'campaign_type' => $type,
        'template_name' => $template->name ?? '',
        'template_language' => $template->language ?? '',
        'match_language' => !empty($src['match_language']),
        'params' => $params,
        'send_limit' => max(1, (int) ($src['send_limit'] ?? 500)),
        'filters' => $filters,
        'status' => $mode === 'schedule' ? 'scheduled' : 'draft',
        'schedule_time' => $mode === 'schedule' && $schedule ? date('Y-m-d H:i:s', strtotime($schedule)) : null,
        'created_by' => (int) ($_SESSION['adminid'] ?? 0),
    ];
    if (!$errors) {
        $data['recipients_count'] = min($data['send_limit'], WAFilters::getFilteredClientsCount($filters));
    }
    return [$data, $errors];
}

function bbwa_campaign_list() {
    $base = bbwa_base_url('campaigns');
    $token = generate_token('WHMCS.admin.default');
    $statusFilter = preg_replace('/[^a-z]/', '', (string) ($_GET['status'] ?? ''));
    $campaigns = WACampaign::listAll(200, $statusFilter ?: null);

    $html = '<p><a href="' . $base . '&view=new" class="btn btn-success">+ New campaign</a>'
          . ($statusFilter ? ' <span class="label label-info" style="font-size:12px">showing: ' . bbwa_h($statusFilter) . '</span> <a href="' . $base . '">show all</a>' : '') . '</p>';
    if (!$campaigns) {
        return $html . '<div class="alert alert-info">No campaigns yet</div>';
    }

    $html .= '<table class="table table-striped table-condensed"><thead><tr>'
          . '<th>#</th><th>Name</th><th>Template</th><th>Type</th><th>Status</th><th>Audience</th><th>Accepted</th><th>Failed</th><th>Skipped</th><th>Schedule</th><th>Created</th><th></th>'
          . '</tr></thead><tbody>';
    foreach ($campaigns as $c) {
        $form = function ($op, $label, $class, $confirm = '') use ($token, $c) {
            return '<form method="post" style="display:inline"' . ($confirm ? ' onsubmit="return confirm(\'' . $confirm . '\')"' : '') . '>' . $token
                 . '<input type="hidden" name="op" value="' . $op . '"><input type="hidden" name="id" value="' . $c->id . '"><button class="btn btn-xs btn-' . $class . '">' . $label . '</button></form> ';
        };
        $actions = '<a class="btn btn-xs btn-default" href="' . $base . '&view=stats&id=' . $c->id . '">Report</a> ';
        if (in_array($c->status, WACampaign::EDITABLE, true)) {
            $actions .= '<a class="btn btn-xs btn-info" href="' . $base . '&view=edit&id=' . $c->id . '">Edit</a> '
                      . $form('send', 'Send now', 'primary', 'Send campaign #' . $c->id . ' now to ' . (int) $c->recipients_count . ' recipients?');
        }
        if ($c->status === 'sending') {
            $actions .= $form('send', 'Continue', 'primary');
        }
        if ($c->status === 'scheduled') {
            $actions .= $form('cancel', 'Cancel', 'warning');
        }
        if ($c->status !== 'sending') {
            $actions .= $form('delete', 'Delete', 'danger', 'Delete campaign #' . $c->id . '?');
        }
        $html .= '<tr><td>' . $c->id . '</td>'
              . '<td><strong>' . bbwa_h($c->campaign_name) . '</strong>' . ($c->campaign_tag ? ' <span class="label label-default">' . bbwa_h($c->campaign_tag) . '</span>' : '')
              . '<br><small class="text-muted">' . bbwa_describe_filters(json_decode($c->filter_json ?: '[]', true) ?: []) . '</small></td>'
              . '<td><code>' . bbwa_h($c->template_name) . '</code><br><small class="text-muted">' . bbwa_h($c->template_language) . ($c->match_language ? ' · matches client language' : '') . '</small></td>'
              . '<td>' . bbwa_h($c->campaign_type) . '</td><td>' . bbwa_campaign_badge($c->status) . '</td>'
              . '<td>' . (int) $c->recipients_count . ' / limit ' . (int) $c->send_limit . '</td>'
              . '<td>' . (int) $c->sent_count . '</td><td>' . (int) $c->failed_count . '</td><td>' . (int) $c->skipped_count . '</td>'
              . '<td>' . bbwa_h($c->schedule_time ?: '—') . '</td><td>' . bbwa_h($c->created_at) . '</td>'
              . '<td style="white-space:nowrap">' . $actions . '</td></tr>';
    }
    return $html . '</tbody></table>';
}

function bbwa_all_toggle($name, $checked) {
    return '<label class="checkbox-inline" style="font-weight:600"><input type="checkbox" data-all="' . $name . '"' . ($checked ? ' checked' : '') . ' onchange="bbwaAll(this, \'' . $name . '\')"> All</label> ';
}

function bbwa_campaign_form(array $old = [], $editId = 0) {
    $opts = WAFilters::getFilterOptions();
    $templates = WATemplates::all(true);
    $v = function ($k, $d = '') use ($old) { return bbwa_h(bbwa_raw($old[$k] ?? $d)); };
    $chk = function ($k, $val) use ($old) { return in_array($val, array_map('bbwa_raw', (array) ($old[$k] ?? [])), true) ? ' checked' : ''; };
    $sel = function ($k, $val) use ($old) { return (string) ($old[$k] ?? '') === (string) $val ? ' selected' : ''; };

    $html = '';
    if (!$templates) {
        $html .= '<div class="alert alert-warning">No approved templates are cached. Open the <a href="' . bbwa_base_url('templates') . '">Templates</a> tab and press "Refresh from Meta" first.</div>';
    }
    $html .= '<form method="post" id="bbwa-campaign-form" class="form-horizontal" enctype="multipart/form-data">' . generate_token('WHMCS.admin.default')
          . '<input type="hidden" name="op" value="' . ($editId ? 'update' : 'create') . '">'
          . ($editId ? '<input type="hidden" name="id" value="' . $editId . '"><h4 style="margin:0 0 15px">Editing campaign #' . $editId . '</h4>' : '');

    $html .= '<div class="row"><div class="col-md-6">';
    $html .= '<div class="panel panel-primary"><div class="panel-heading">Message</div><div class="panel-body">';
    $html .= '<div class="form-group"><label class="col-sm-3 control-label">Name</label><div class="col-sm-9"><input type="text" name="campaign_name" class="form-control" required value="' . $v('campaign_name') . '"></div></div>';
    $html .= '<div class="form-group"><label class="col-sm-3 control-label">Tag</label><div class="col-sm-9"><input type="text" name="campaign_tag" class="form-control" placeholder="optional" value="' . $v('campaign_tag') . '"></div></div>';
    $html .= '<div class="form-group"><label class="col-sm-3 control-label">Type</label><div class="col-sm-9"><select name="campaign_type" class="form-control">';
    foreach (WAPrefs::TYPES as $key => $label) {
        $html .= '<option value="' . $key . '"' . $sel('campaign_type', $key) . '>' . $label . '</option>';
    }
    $html .= '</select><p class="help-block">Clients who switched this type off are skipped. Marketing goes only to clients who switched it on (see Settings) and to numbers in your own lists - send only to people who agreed to hear from you on WhatsApp</p></div></div>';

    $html .= '<div class="form-group"><label class="col-sm-3 control-label">Template</label><div class="col-sm-9">'
          . '<select name="template_key" id="bbwa-campaign-template" class="form-control" required>' . bbwa_template_options($templates, bbwa_raw($old['template_key'] ?? '')) . '</select>'
          . '<div class="checkbox"><label><input type="checkbox" name="match_language" value="1"' . (!empty($old['match_language']) ? ' checked' : '') . '> Match each client\'s portal language when this template also exists in Arabic / English</label></div>'
          . '</div></div>';
    $html .= '<div class="form-group"><label class="col-sm-3 control-label">Variables</label><div class="col-sm-9"><div id="bbwa-campaign-vars"></div>'
          . '<p class="help-block">Placeholders: <code>' . implode('</code> <code>', WATemplates::PLACEHOLDERS) . '</code>. Add a fallback for numbers without a name: <code>{firstname|Customer}</code>. A recipient whose variable ends up empty is skipped, not sent a broken message.</p></div></div>';
    $html .= '</div></div>';

    $html .= '<div class="panel panel-default"><div class="panel-heading">Delivery</div><div class="panel-body">';
    $html .= '<div class="form-group"><label class="col-sm-3 control-label">Send limit</label><div class="col-sm-9"><input type="number" name="send_limit" class="form-control" min="1" value="' . $v('send_limit', 500) . '"><p class="help-block">Maximum recipients for this campaign. Mind the messaging limit of your number (250 / 1K / 10K / 100K unique recipients per 24 hours).</p></div></div>';
    $html .= '<div class="form-group"><label class="col-sm-3 control-label">When</label><div class="col-sm-9">';
    foreach (['draft' => 'Save draft', 'schedule' => 'Schedule', 'now' => 'Send now'] as $key => $label) {
        $html .= '<label class="radio-inline"><input type="radio" name="send_mode" value="' . $key . '"' . (($old['send_mode'] ?? 'draft') === $key ? ' checked' : '') . '> ' . $label . '</label>';
    }
    $html .= '<input type="datetime-local" name="schedule_time" class="form-control" style="margin-top:8px" value="' . $v('schedule_time') . '">'
          . '<p class="help-block">Scheduled campaigns go out with the WHMCS cron (every 5 minutes). Large audiences continue in the background.</p></div></div>';
    $html .= '</div></div></div>';

    $html .= '<div class="col-md-6">';
    $mode = $old['audience_mode'] ?? 'filters';
    $selectedIds = array_map('intval', (array) ($old['include_clients'] ?? []));
    $html .= '<div class="panel panel-success"><div class="panel-heading">Audience</div><div class="panel-body">';
    foreach (['filters' => 'By filters', 'selected' => 'Specific clients', 'list' => 'Numbers list / file'] as $key => $label) {
        $html .= '<label class="radio-inline"><input type="radio" name="audience_mode" value="' . $key . '"' . ($mode === $key ? ' checked' : '') . ' onchange="bbwaMode()"> ' . $label . '</label> ';
    }
    $selectedList = (int) ($old['list_id'] ?? 0);
    $html .= '<div id="bbwa-file" style="margin-top:12px"><div class="form-group" style="margin:0 0 10px"><label>Saved list</label><select name="list_id" class="form-control"><option value="0">— upload a new file below —</option>';
    foreach (WALists::all() as $l) {
        $html .= '<option value="' . $l->id . '"' . ($l->id == $selectedList ? ' selected' : '') . '>#' . $l->id . ' ' . bbwa_h($l->tag) . ' — ' . (int) $l->active . ' active numbers (' . bbwa_h($l->created_at) . ')</option>';
    }
    $html .= '</select><p class="help-block">Lists are managed under the <a href="' . bbwa_base_url('lists') . '">Lists</a> tab: review every number, exclude, edit, add, or reuse the list any time.</p></div>'
          . '<div class="form-group" style="margin:0"><label>…or upload a new file</label>'
          . '<input type="text" name="list_tag" class="form-control" placeholder="Tag for the new list, e.g. Expo leads" style="margin-bottom:6px">'
          . '<input type="file" name="numbers_file" accept=".xlsx,.csv,.txt">'
          . '<p class="help-block">Excel (.xlsx), CSV or text. Cleaned automatically on upload (formats normalised; duplicates, invalid and blacklisted removed; names captured from the neighbouring cell; portal clients matched). The file becomes a saved list you can review before sending.</p></div></div>';
    $html .= '<div id="bbwa-selected" style="margin-top:12px">'
          . '<input type="text" class="form-control" placeholder="Search name, company or number" oninput="bbwaFilterClients(this.value)" style="margin-bottom:6px">'
          . '<select name="include_clients[]" id="bbwa-client-select" class="form-control" multiple size="10">';
    foreach (WAFilters::clientChoices() as $c) {
        $html .= '<option value="' . $c['id'] . '"' . (in_array($c['id'], $selectedIds, true) ? ' selected' : '') . '>' . bbwa_h($c['label']) . '</option>';
    }
    $html .= '</select><p class="help-block">Hold Ctrl/Cmd to pick several. <span id="bbwa-selected-count"></span></p></div>';
    $html .= '</div></div>';

    $html .= '<div class="panel panel-info" id="bbwa-filters"><div class="panel-heading">Audience filters</div><div class="panel-body">';
    $html .= '<div class="form-group"><label class="col-sm-4 control-label">Client status</label><div class="col-sm-8">'
          . bbwa_all_toggle('client_status[]', !empty($old['client_status']) && count((array) $old['client_status']) === count($opts['statuses']));
    foreach ($opts['statuses'] as $key => $label) {
        $html .= '<label class="checkbox-inline"><input type="checkbox" name="client_status[]" value="' . $key . '"' . $chk('client_status', $key) . '> ' . $label . '</label>';
    }
    $html .= '<p class="help-block">None ticked = every status</p></div></div>';
    $html .= '<div class="form-group"><label class="col-sm-4 control-label">Paid total</label><div class="col-sm-4"><input type="number" step="0.01" name="min_spend" class="form-control" placeholder="min" value="' . $v('min_spend') . '"></div><div class="col-sm-4"><input type="number" step="0.01" name="max_spend" class="form-control" placeholder="max" value="' . $v('max_spend') . '"></div></div>';
    $html .= '<div class="form-group"><label class="col-sm-4 control-label">Country</label><div class="col-sm-8"><select name="country[]" class="form-control" multiple size="6">';
    foreach ($opts['countries'] as $code => $label) {
        $html .= '<option value="' . bbwa_h($code) . '"' . (in_array($code, (array) ($old['country'] ?? []), true) ? ' selected' : '') . '>' . bbwa_h($label) . '</option>';
    }
    $html .= '</select><p class="help-block">Leave empty for all</p></div></div>';

    $select = function ($name, $label, array $choices, $help = '') use ($sel) {
        $h = '<div class="form-group"><label class="col-sm-4 control-label">' . $label . '</label><div class="col-sm-8"><select name="' . $name . '" class="form-control"><option value="">— any —</option>';
        foreach ($choices as $value => $text) {
            $h .= '<option value="' . bbwa_h($value) . '"' . $sel($name, $value) . '>' . bbwa_h($text) . '</option>';
        }
        return $h . '</select>' . ($help ? '<p class="help-block">' . $help . '</p>' : '') . '</div></div>';
    };
    $html .= $select('inactive_days', 'Inactive for', $opts['inactive_periods'], 'No paid invoice and no ticket in that period');
    $html .= $select('domain_expiring_days', 'Domain expiring within', $opts['expiry_windows']);
    $html .= $select('service_type', 'Has product', $opts['service_types']);

    foreach (['service_status' => ['Service status', $opts['service_statuses'], 'service'], 'domain_status' => ['Domain status', $opts['domain_statuses'], 'domain'], 'invoice_status' => ['Invoice status', $opts['invoice_statuses'], 'invoice']] as $name => [$label, $statuses, $noun]) {
        $html .= '<div class="form-group"><label class="col-sm-4 control-label">' . $label . '</label><div class="col-sm-8">'
              . bbwa_all_toggle($name . '[]', !empty($old[$name]) && count((array) $old[$name]) === count($statuses));
        foreach ($statuses as $status) {
            $html .= '<label class="checkbox-inline"><input type="checkbox" name="' . $name . '[]" value="' . bbwa_h($status) . '"' . $chk($name, $status) . '> ' . $status . '</label>';
        }
        $html .= '<p class="help-block">Client has at least one ' . $noun . ' in a selected status</p></div></div>';
    }
    $html .= '<div class="form-group"><label class="col-sm-4 control-label">Exclude client IDs</label><div class="col-sm-8"><input type="text" name="exclude_clients" class="form-control" placeholder="12, 45, 78" value="' . $v('exclude_clients') . '"></div></div>';
    $html .= '</div></div>';

    $html .= '<div class="text-center" style="margin-bottom:14px"><button type="button" class="btn btn-default" onclick="bbwaCountAudience()">Count audience</button> <strong id="bbwa-audience" style="margin-left:10px"></strong></div>';
    $html .= '</div></div>';

    $html .= '<div class="text-center" style="margin:10px 0 25px"><button type="submit" class="btn btn-primary btn-lg" onclick="return bbwaConfirm()">' . ($editId ? 'Save changes' : 'Save campaign') . '</button> <a href="' . bbwa_base_url('campaigns') . '" class="btn btn-link">Cancel</a></div></form>';

    $saved = json_encode(($old['params'] ?? []) ?: new stdClass(), JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
    $html .= bbwa_template_script($templates) . '<script>
    bbwaTemplateForm("bbwa-campaign-template", "bbwa-campaign-vars", "tpl", ' . $saved . ');
    function bbwaCountAudience() {
        var f = document.getElementById("bbwa-campaign-form"), out = document.getElementById("bbwa-audience");
        var fd = new FormData(f); fd.set("bbwa_op", "count"); fd.delete("op");
        out.textContent = "…";
        fetch(window.location.href, {method: "POST", body: fd, credentials: "same-origin"})
            .then(function (r) { return r.json(); })
            .then(function (j) {
                if (j.error) { out.textContent = "✗ " + j.error; return; }
                var t = j.count + " recipients";
                if (j.stats) { t += " — file: " + j.stats.rows + " rows, " + j.stats.duplicates + " duplicates, " + j.stats.invalid + " invalid, " + j.stats.blacklisted + " blacklisted removed"; }
                out.textContent = t;
            })
            .catch(function () { out.textContent = "error"; });
    }
    function bbwaAll(box, name) { document.querySelectorAll("input[name=\"" + name + "\"]").forEach(function (i) { i.checked = box.checked; }); }
    document.querySelectorAll("#bbwa-filters input[name$=\"_status[]\"]").forEach(function (i) {
        i.addEventListener("change", function () {
            var boxes = document.querySelectorAll("input[name=\"" + i.name + "\"]"), all = document.querySelector("input[data-all=\"" + i.name + "\"]");
            if (all) { all.checked = [].every.call(boxes, function (b) { return b.checked; }); }
        });
    });
    function bbwaMode() {
        var mode = document.querySelector("input[name=audience_mode]:checked").value;
        document.getElementById("bbwa-filters").style.display = mode === "filters" ? "" : "none";
        document.getElementById("bbwa-selected").style.display = mode === "selected" ? "" : "none";
        document.getElementById("bbwa-file").style.display = mode === "list" ? "" : "none";
    }
    function bbwaFilterClients(q) {
        q = q.toLowerCase();
        var opts = document.getElementById("bbwa-client-select").options;
        for (var i = 0; i < opts.length; i++) { opts[i].hidden = q !== "" && opts[i].text.toLowerCase().indexOf(q) === -1 && !opts[i].selected; }
    }
    document.getElementById("bbwa-client-select").addEventListener("change", function () {
        document.getElementById("bbwa-selected-count").textContent = this.selectedOptions.length + " selected";
    });
    function bbwaConfirm() {
        var mode = document.querySelector("input[name=send_mode]:checked").value;
        return mode !== "now" || confirm("Send this campaign NOW to the whole audience?");
    }
    bbwaMode();
    </script>';

    return $html;
}

function bbwa_campaign_stats($id) {
    $base = bbwa_base_url('campaigns');
    $c = WACampaign::get($id);
    if (!$c || $c->status === 'deleted') {
        return bbwa_alert(false, 'Campaign not found');
    }
    $stats = WACampaign::getStats($id);
    $statusFilter = preg_replace('/[^a-z]/', '', (string) ($_GET['status'] ?? ''));
    $logs = WACampaign::getLogs($id, $statusFilter ?: null);

    $html = '<p><a href="' . $base . '" class="btn btn-default btn-sm">← Campaigns</a> '
          . '<a href="' . bbwa_base_url('reports') . '&campaign_id=' . $id . '&from=2000-01-01" class="btn btn-default btn-sm">Open in Reports (search &amp; export)</a></p>';
    $html .= '<h3 style="margin-top:0">#' . $c->id . ' ' . bbwa_h($c->campaign_name) . ' ' . bbwa_campaign_badge($c->status) . '</h3>';
    $html .= '<p class="text-muted">' . bbwa_h($c->campaign_type) . ' · template <code>' . bbwa_h($c->template_name) . '</code> (' . bbwa_h($c->template_language) . ') · audience ' . (int) $c->recipients_count . ' · limit ' . (int) $c->send_limit
          . ' · created ' . bbwa_h($c->created_at) . ($c->completed_at ? ' · completed ' . bbwa_h($c->completed_at) : '') . '<br>' . bbwa_describe_filters($c->filters) . '</p>';
    if ($c->status === 'sending') {
        $left = max(0, (int) $c->recipients_count - $stats['total']);
        $html .= '<div class="alert alert-info">Still sending — about ' . $left . ' recipients queued. The WHMCS cron continues automatically; reload this page to follow the progress.</div>';
    }

    $cards = [
        ['Processed', $stats['total'], 'default'], ['Accepted by Meta', $stats['accepted'], 'info'], ['Delivered', $stats['delivered'], 'primary'], ['Read', $stats['read'], 'success'],
        ['Failed', $stats['failed'], 'danger'], ['Skipped', $stats['skipped'], 'warning'],
    ];
    $html .= '<div class="row">';
    foreach ($cards as [$label, $value, $color]) {
        $html .= '<div class="col-xs-6 col-md-2"><div class="panel panel-' . $color . '"><div class="panel-body text-center"><div style="font-size:24px;font-weight:600">' . $value . '</div><small>' . $label . '</small></div></div></div>';
    }
    $html .= '</div><p>Delivery rate <strong>' . $stats['delivery_rate'] . '%</strong> of accepted · Read rate <strong>' . $stats['read_rate'] . '%</strong> of delivered'
          . ' <small class="text-muted">— delivered / read arrive through the webhook; read receipts depend on the recipient\'s privacy settings</small></p>';

    $errors = WACampaign::errorBreakdown($id);
    if ($errors) {
        $html .= '<div class="panel panel-warning"><div class="panel-heading">Failed and skipped — by reason</div><table class="table table-condensed" style="margin:0"><thead><tr><th>Status</th><th>Code</th><th>Reason</th><th>Messages</th></tr></thead><tbody>';
        foreach ($errors as $e) {
            $html .= '<tr><td>' . bbwa_log_badge($e->status) . '</td><td><code>' . bbwa_h($e->error_code) . '</code></td><td>' . bbwa_h($e->error_message) . '</td><td>' . (int) $e->total . '</td></tr>';
        }
        $html .= '</tbody></table></div>';
    }

    $html .= '<div class="btn-group" style="margin-bottom:10px">';
    foreach (['' => 'All', 'sent' => 'Accepted only', 'delivered' => 'Delivered', 'read' => 'Read', 'failed' => 'Failed', 'skipped' => 'Skipped'] as $key => $label) {
        $html .= '<a class="btn btn-sm btn-' . ($statusFilter === $key ? 'primary' : 'default') . '" href="' . $base . '&view=stats&id=' . $id . '&status=' . $key . '">' . $label . '</a>';
    }
    $html .= '</div>';
    if (!$logs) {
        return $html . '<div class="alert alert-info">No messages logged' . ($statusFilter ? ' with this status' : ' yet') . '</div>';
    }

    $html .= '<table class="table table-condensed table-striped"><thead><tr><th>Recipient</th><th>Number</th><th>Status</th><th>Sent</th><th>Delivered</th><th>Read</th><th>Error</th></tr></thead><tbody>';
    foreach ($logs as $l) {
        $name = trim(($l->firstname ?? '') . ' ' . ($l->lastname ?? ''));
        $who = $l->client_id ? '<a href="clientssummary.php?userid=' . (int) $l->client_id . '">' . bbwa_h($name ?: '#' . $l->client_id) . '</a>' . ($l->companyname ? '<br><small>' . bbwa_h($l->companyname) . '</small>' : '') : ($l->recipient_name ? bbwa_h($l->recipient_name) . ' <small class="text-muted">from list</small>' : '<span class="text-muted">not a client</span>');
        $html .= '<tr><td>' . $who . '</td>'
              . '<td><a href="' . bbwa_base_url('conversations') . '&number=' . bbwa_h($l->phone_number) . '"><code>' . bbwa_h($l->phone_number) . '</code></a></td><td>' . bbwa_log_badge($l->status) . '</td>'
              . '<td><small>' . bbwa_h($l->sent_at) . '</small></td><td><small>' . bbwa_h($l->delivered_at ?: '—') . '</small></td><td><small>' . bbwa_h($l->read_at ?: '—') . '</small></td>'
              . '<td>' . ($l->error_code ? '<code>' . bbwa_h($l->error_code) . '</code> ' : '') . '<small>' . bbwa_h($l->error_message ?? '') . '</small></td></tr>';
    }
    return $html . '</tbody></table>' . (count($logs) >= 500 ? '<p class="text-muted">Showing the latest 500 — use Reports for the full list and export.</p>' : '');
}
