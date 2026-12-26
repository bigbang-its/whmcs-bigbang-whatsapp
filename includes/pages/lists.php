<?php
use WHMCS\Database\Capsule;
use BigbangWA\WALists;

function bbwa_lists_page($vars) {
    $base = bbwa_base_url('lists');
    $adminId = (int) ($_SESSION['adminid'] ?? 0);
    $notice = '';
    $listId = (int) ($_GET['id'] ?? $_POST['list_id'] ?? 0);

    if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['op'])) {
        check_token('WHMCS.admin.default');
        switch ($_POST['op']) {
            case 'upload':
                if (empty($_FILES['numbers_file']['tmp_name']) || !is_uploaded_file($_FILES['numbers_file']['tmp_name'])) {
                    $notice = bbwa_alert(false, 'Choose a file to upload');
                    break;
                }
                $r = WALists::createFromFile($_FILES['numbers_file']['tmp_name'], $_FILES['numbers_file']['name'], bbwa_raw($_POST['tag'] ?? ''), $adminId);
                if (empty($r['success'])) {
                    $notice = bbwa_alert(false, $r['error']);
                } else {
                    $listId = $r['list_id'];
                    $notice = '<div class="alert alert-success">List #' . $listId . ' created' . bbwa_numbers_summary(['numbers_stats' => $r['stats'], 'numbers_invalid' => $r['invalid_samples']]) . '<br>Review the numbers below, exclude or fix any, then use it in a campaign.</div>';
                }
                break;
            case 'add':
                $r = WALists::addNumbers($listId, preg_split('/[\s,;]+/', (string) ($_POST['numbers'] ?? '')), 'added manually');
                $notice = '<div class="alert alert-' . ($r['added'] ? 'success' : 'warning') . '">Added ' . $r['added'] . ' numbers (' . $r['duplicates'] . ' already present, ' . $r['invalid'] . ' rejected)';
                foreach ($r['rejected'] as [$value, $reason]) {
                    $notice .= '<br><small>✗ <code>' . bbwa_h($value) . '</code> — ' . bbwa_h($reason) . '</small>';
                }
                $notice .= '</div>';
                break;
            case 'exclude':
            case 'include':
                $n = WALists::setExcluded($listId, (array) ($_POST['ids'] ?? []), $_POST['op'] === 'exclude');
                $notice = bbwa_alert(true, $n . ' numbers ' . ($_POST['op'] === 'exclude' ? 'excluded from sending' : 'included again'));
                break;
            case 'delete_numbers':
                $n = WALists::deleteNumbers($listId, (array) ($_POST['ids'] ?? []));
                $notice = bbwa_alert(true, $n . ' numbers deleted');
                break;
            case 'edit':
                $r = WALists::updateNumber($listId, (int) ($_POST['row_id'] ?? 0), $_POST['new_number'] ?? '');
                $notice = bbwa_alert($r['success'], $r['success'] ? 'Number updated to ' . $r['phone'] : $r['error']);
                break;
            case 'recheck':
                $n = WALists::recheck($listId);
                $notice = bbwa_alert(true, 'Re-check complete: ' . $n . ' numbers excluded (see the Note column)');
                break;
            case 'rename':
                WALists::rename($listId, bbwa_raw($_POST['tag'] ?? ''));
                $notice = bbwa_alert(true, 'Tag updated');
                break;
            case 'create_empty':
                $r = WALists::create(bbwa_raw($_POST['tag'] ?? ''), $adminId);
                if (empty($r['success'])) {
                    $notice = bbwa_alert(false, $r['error']);
                } else {
                    $listId = $r['list_id'];
                    $notice = bbwa_alert(true, 'Tag created — search and add existing clients to it below.');
                }
                break;
            case 'add_clients':
                $r = WALists::addClients($listId, (array) ($_POST['client_ids'] ?? []));
                $notice = bbwa_alert($r['added'] > 0, 'Added ' . $r['added'] . ' client(s) to the tag' . ($r['skipped'] ? ' (' . $r['skipped'] . ' skipped — already in the tag or no valid number)' : ''));
                break;
            case 'delete_list':
                WALists::delete($listId);
                $notice = bbwa_alert(true, 'List #' . $listId . ' deleted');
                $listId = 0;
                break;
        }
    }

    return $notice . ($listId ? bbwa_list_detail($listId) : bbwa_lists_index());
}

function bbwa_lists_index() {
    $base = bbwa_base_url('lists');
    $token = generate_token('WHMCS.admin.default');
    $lists = WALists::all();

    $html = '<div class="row"><div class="col-md-4">';
    $html .= '<div class="panel panel-primary"><div class="panel-heading">Upload a numbers file</div><div class="panel-body">'
          . '<form method="post" enctype="multipart/form-data">' . $token . '<input type="hidden" name="op" value="upload">'
          . '<div class="form-group"><label>Tag (name of this list)</label><input type="text" name="tag" class="form-control" placeholder="e.g. Expo leads" required></div>'
          . '<div class="form-group"><label>File</label><input type="file" name="numbers_file" accept=".xlsx,.csv,.txt" required>'
          . '<p class="help-block">Excel (.xlsx), CSV or text — one number per cell/line. Cleaned automatically on upload: formats normalised, duplicates / invalid / blacklisted removed, portal clients matched.</p></div>'
          . '<button class="btn btn-primary btn-block">Upload &amp; clean</button></form></div></div>';
    $html .= '<div class="panel panel-success"><div class="panel-heading">Create a tag from clients</div><div class="panel-body">'
          . '<form method="post">' . $token . '<input type="hidden" name="op" value="create_empty">'
          . '<div class="form-group"><label>Tag name</label><input type="text" name="tag" class="form-control" placeholder="e.g. VIP, hosting clients" required></div>'
          . '<button class="btn btn-success btn-block">Create empty tag</button>'
          . '<p class="help-block" style="margin-bottom:0">Create the tag, then open it and add existing portal clients by searching their name or email — a campaign can then target that tag\'s members only.</p></form></div></div>';
    $html .= '</div><div class="col-md-8">';

    $html .= '<div class="panel panel-default"><div class="panel-heading">Saved lists <span class="badge">' . count($lists) . '</span></div>';
    if (!$lists) {
        $html .= '<div class="panel-body text-muted">No lists yet — upload a file to create one.</div>';
    } else {
        $html .= '<table class="table table-striped table-condensed" style="margin:0"><thead><tr><th>#</th><th>Tag</th><th>Source file</th><th>Numbers</th><th>Excluded</th><th>Last sent</th><th>Created</th><th></th></tr></thead><tbody>';
        foreach ($lists as $l) {
            $last = Capsule::table('mod_bbwa_campaigns')->whereRaw('JSON_EXTRACT(filter_json, "$.list_id") = ?', [(int) $l->id])->where('status', 'sent')->orderBy('completed_at', 'desc')->first(['id', 'completed_at']);
            $html .= '<tr><td>' . $l->id . '</td><td><a href="' . $base . '&id=' . $l->id . '"><strong>' . bbwa_h($l->tag) . '</strong></a></td>'
                  . '<td><small>' . bbwa_h($l->source_file ?? '') . '</small></td>'
                  . '<td>' . (int) $l->active . ' active / ' . (int) $l->total . '</td><td>' . (int) $l->excluded . '</td>'
                  . '<td>' . ($last ? '<a href="' . bbwa_base_url('campaigns') . '&view=stats&id=' . $last->id . '">' . bbwa_h($last->completed_at) . '</a>' : '—') . '</td>'
                  . '<td>' . bbwa_h($l->created_at) . '</td>'
                  . '<td style="white-space:nowrap"><a class="btn btn-xs btn-default" href="' . $base . '&id=' . $l->id . '">Review</a> '
                  . '<a class="btn btn-xs btn-success" href="' . bbwa_base_url('campaigns') . '&view=new&list_id=' . $l->id . '">New campaign</a></td></tr>';
        }
        $html .= '</tbody></table>';
    }
    $html .= '</div></div></div>';
    return $html;
}

function bbwa_list_detail($listId) {
    $base = bbwa_base_url('lists');
    $token = generate_token('WHMCS.admin.default');
    $list = WALists::get($listId);
    if (!$list) {
        return '<div class="alert alert-danger">List not found</div>' . bbwa_lists_index();
    }

    $q = trim($_GET['q'] ?? '');
    $rows = WALists::numbers($listId, $q);

    $lastStatus = [];
    if ($rows) {
        $phones = array_map(fn($r) => $r->phone_number, $rows);
        foreach (array_chunk($phones, 500) as $chunk) {
            foreach (Capsule::table('mod_bbwa_logs')->whereIn('phone_number', $chunk)->orderBy('id', 'desc')->get(['phone_number', 'status', 'sent_at', 'error_code', 'error_message', 'campaign_id']) as $log) {
                if (!isset($lastStatus[$log->phone_number])) {
                    $lastStatus[$log->phone_number] = $log;
                }
            }
        }
    }

    $sort = in_array($_GET['sort'] ?? '', ['number', 'client', 'sending', 'last', 'note', 'added']) ? $_GET['sort'] : 'added';
    $dir = ($_GET['dir'] ?? 'asc') === 'desc' ? 'desc' : 'asc';
    $keyOf = function ($r) use ($sort, $lastStatus) {
        switch ($sort) {
            case 'number':  return $r->phone_number;
            case 'client':  return ($r->label ? '0' : '1') . mb_strtolower($r->label ?? '');
            case 'sending': return $r->excluded ? 1 : 0;
            case 'last':    return $lastStatus[$r->phone_number]->sent_at ?? '';
            case 'note':    return mb_strtolower($r->note ?? '');
            default:        return (int) $r->id;
        }
    };
    usort($rows, function ($a, $b) use ($keyOf, $dir) {
        $c = $keyOf($a) <=> $keyOf($b);
        return $dir === 'desc' ? -$c : $c;
    });
    $sortLink = function ($key, $label) use ($base, $listId, $q, $sort, $dir) {
        $next = ($sort === $key && $dir === 'asc') ? 'desc' : 'asc';
        $arrow = $sort === $key ? ($dir === 'asc' ? ' ▲' : ' ▼') : '';
        return '<a href="' . $base . '&id=' . $listId . '&sort=' . $key . '&dir=' . $next . ($q !== '' ? '&q=' . urlencode($q) : '') . '" style="color:inherit">' . $label . $arrow . '</a>';
    };

    $perPage = 100;
    $totalRows = count($rows);
    $pages = max(1, (int) ceil($totalRows / $perPage));
    $page = min($pages, max(1, (int) ($_GET['page'] ?? 1)));
    $rows = array_slice($rows, ($page - 1) * $perPage, $perPage);
    $pager = '';
    if ($pages > 1) {
        $pageUrl = fn($p) => $base . '&id=' . $listId . '&sort=' . $sort . '&dir=' . $dir . ($q !== '' ? '&q=' . urlencode($q) : '') . '&page=' . $p;
        $pager .= '<div class="panel-body" style="padding:8px 15px"><span class="text-muted">Showing ' . (($page - 1) * $perPage + 1) . '–' . min($totalRows, $page * $perPage) . ' of ' . $totalRows . '</span> &nbsp; ';
        $pager .= '<a class="btn btn-xs btn-default" href="' . $pageUrl(max(1, $page - 1)) . '"' . ($page === 1 ? ' disabled' : '') . '>‹ Prev</a> ';
        $window = range(max(1, $page - 4), min($pages, $page + 4));
        if ($window[0] > 1) {
            $pager .= '<a class="btn btn-xs btn-default" href="' . $pageUrl(1) . '">1</a> … ';
        }
        foreach ($window as $p) {
            $pager .= '<a class="btn btn-xs btn-' . ($p === $page ? 'primary' : 'default') . '" href="' . $pageUrl($p) . '">' . $p . '</a> ';
        }
        if (end($window) < $pages) {
            $pager .= '… <a class="btn btn-xs btn-default" href="' . $pageUrl($pages) . '">' . $pages . '</a> ';
        }
        $pager .= '<a class="btn btn-xs btn-default" href="' . $pageUrl(min($pages, $page + 1)) . '"' . ($page === $pages ? ' disabled' : '') . '>Next ›</a></div>';
    }

    $s = $list->stats;
    $html = '<p><a href="' . $base . '" class="btn btn-default btn-sm">← Lists</a> '
          . '<a href="' . bbwa_base_url('campaigns') . '&view=new&list_id=' . $listId . '" class="btn btn-success btn-sm">New campaign with this list</a></p>';
    $html .= '<div class="row"><div class="col-md-7"><h3 style="margin-top:0">' . bbwa_h($list->tag) . ' <small>list #' . $listId . '</small></h3>'
          . '<p class="text-muted">Source: ' . bbwa_h($list->source_file ?? '—') . ' · uploaded ' . bbwa_h($list->created_at)
          . (isset($s['rows']) ? '<br>Cleaning on upload: ' . (int) $s['rows'] . ' rows → ' . (int) $s['valid'] . ' valid; removed ' . (int) $s['duplicates'] . ' duplicates, ' . (int) $s['invalid'] . ' invalid, ' . (int) $s['blacklisted'] . ' blacklisted' : '')
          . '<br><strong>' . (int) $list->active . '</strong> numbers will receive the next campaign (' . ((int) $list->total - (int) $list->active) . ' excluded)</p></div>';
    $html .= '<div class="col-md-5">'
          . '<form method="post" class="form-inline" style="margin-bottom:8px">' . $token . '<input type="hidden" name="op" value="rename"><input type="hidden" name="list_id" value="' . $listId . '">'
          . '<input type="text" name="tag" class="form-control" value="' . bbwa_h($list->tag) . '"> <button class="btn btn-default">Rename tag</button></form>'
          . '<form method="post" style="display:inline">' . $token . '<input type="hidden" name="op" value="recheck"><input type="hidden" name="list_id" value="' . $listId . '"><button class="btn btn-info btn-sm" title="Re-validate every active number with the current rules and exclude the ones that fail">Re-check numbers</button></form> '
          . '<form method="post" style="display:inline" onsubmit="return confirm(\'Delete this whole list?\')">' . $token . '<input type="hidden" name="op" value="delete_list"><input type="hidden" name="list_id" value="' . $listId . '"><button class="btn btn-danger btn-sm">Delete list</button></form>'
          . '</div></div>';

    $html .= bbwa_rejected_report($listId, $s);

    $html .= '<div class="panel panel-default"><div class="panel-heading">Add numbers</div><div class="panel-body"><form method="post" class="form-inline">' . $token . '<input type="hidden" name="op" value="add"><input type="hidden" name="list_id" value="' . $listId . '">'
          . '<input type="text" name="numbers" class="form-control" style="width:60%" placeholder="15551234567, +44 7700 900123"> <button class="btn btn-default">Add (cleaned automatically)</button></form></div></div>';

    $cq = trim((string) ($_GET['cq'] ?? ''));
    $html .= '<div class="panel panel-success"><div class="panel-heading">Add clients to this tag</div><div class="panel-body">'
          . '<form method="get" class="form-inline" style="margin-bottom:8px"><input type="hidden" name="module" value="bigbang_whatsapp"><input type="hidden" name="action" value="lists"><input type="hidden" name="id" value="' . $listId . '">'
          . '<input type="text" name="cq" class="form-control" style="width:55%" placeholder="Search clients by name, email or company" value="' . bbwa_h($cq) . '"> <button class="btn btn-primary">Search clients</button>'
          . ($cq !== '' ? ' <a href="' . $base . '&id=' . $listId . '">clear</a>' : '') . '</form>';
    if ($cq !== '') {
        $found = WALists::searchClients($cq, 50);
        if (!count($found)) {
            $html .= '<p class="text-muted" style="margin-bottom:0">No clients with a phone number match “' . bbwa_h($cq) . '”.</p>';
        } else {
            $html .= '<form method="post">' . $token . '<input type="hidden" name="op" value="add_clients"><input type="hidden" name="list_id" value="' . $listId . '">'
                  . '<table class="table table-condensed table-hover" style="margin-bottom:8px"><thead><tr>'
                  . '<th style="width:28px"><input type="checkbox" onclick="var ck=this.checked;document.querySelectorAll(\'.bbwa-cl\').forEach(function(c){c.checked=ck})"></th>'
                  . '<th>Client</th><th>Company</th><th>Email</th><th>Phone</th></tr></thead><tbody>';
            $foundIds = [];
            foreach ($found as $cl) { $foundIds[] = (int) $cl->id; }
            $dedicatedNumbers = \BigbangWA\WAPhone::fieldMap($foundIds);
            foreach ($found as $cl) {
                // show the number the message would actually go to, not just the account phone
                $wa = $dedicatedNumbers[(int) $cl->id] ?? '';
                $shown = $wa !== '' ? $wa . ' (WhatsApp)' : $cl->phonenumber;
                $html .= '<tr><td><input type="checkbox" class="bbwa-cl" name="client_ids[]" value="' . (int) $cl->id . '"></td>'
                      . '<td>#' . (int) $cl->id . ' ' . bbwa_h(trim($cl->firstname . ' ' . $cl->lastname)) . '</td>'
                      . '<td>' . bbwa_h($cl->companyname) . '</td><td><small>' . bbwa_h($cl->email) . '</small></td>'
                      . '<td><small>' . bbwa_h($shown) . '</small></td></tr>';
            }
            $html .= '</tbody></table><button class="btn btn-success btn-sm">Add selected clients to this tag</button> '
                  . '<span class="text-muted"><small>' . count($found) . ' match(es) shown — refine the search for more</small></span></form>';
        }
    } else {
        $html .= '<p class="text-muted" style="margin-bottom:0">Search your portal clients and tick the ones to add — each is linked by name and will receive this tag’s campaigns.</p>';
    }
    $html .= '</div></div>';

    $html .= '<form method="get" class="form-inline" style="margin-bottom:8px;text-align:right"><input type="hidden" name="module" value="bigbang_whatsapp"><input type="hidden" name="action" value="lists"><input type="hidden" name="id" value="' . $listId . '">'
          . '<input type="text" name="q" class="form-control input-sm" placeholder="Search number or name" value="' . bbwa_h($q) . '"> <button class="btn btn-default btn-sm">Search</button>' . ($q !== '' ? ' <a href="' . $base . '&id=' . $listId . '">clear</a>' : '') . '</form>';
    $html .= '<form method="post" id="bbwa-list-form">' . $token . '<input type="hidden" name="list_id" value="' . $listId . '"><input type="hidden" name="op" id="bbwa-list-op" value="">';
    $html .= '<div class="panel panel-default"><div class="panel-heading">Numbers <span class="badge">' . $totalRows . '</span> <small class="text-muted">click a column to sort · 100 per page</small></div>';
    $html .= '<div class="panel-body" style="padding:8px 15px">With selected: '
          . '<button type="button" class="btn btn-xs btn-warning" onclick="bbwaListOp(\'exclude\')">Exclude</button> '
          . '<button type="button" class="btn btn-xs btn-success" onclick="bbwaListOp(\'include\')">Include</button> '
          . '<button type="button" class="btn btn-xs btn-danger" onclick="if(confirm(\'Delete selected numbers?\')) bbwaListOp(\'delete_numbers\')">Delete</button>'
          . ' <span class="text-muted" style="margin-left:10px">Excluded numbers stay in the list but are skipped when sending.</span></div>' . $pager;

    if (!$rows) {
        $html .= '<div class="panel-body text-muted">No numbers' . ($q !== '' ? ' match' : '') . '.</div>';
    } else {
        $html .= '<table class="table table-condensed table-striped" style="margin:0"><thead><tr><th><input type="checkbox" onclick="document.querySelectorAll(\'#bbwa-list-form input[name=\\\'ids[]\\\']\').forEach(c => c.checked = this.checked)"></th><th>' . $sortLink('number', 'Number') . '</th><th>' . $sortLink('client', 'Name / Client') . '</th><th>' . $sortLink('sending', 'Sending') . '</th><th>' . $sortLink('last', 'Last WhatsApp') . '</th><th>' . $sortLink('note', 'Note') . '</th><th>' . $sortLink('added', 'Added') . '</th></tr></thead><tbody>';
        foreach ($rows as $r) {
            $log = $lastStatus[$r->phone_number] ?? null;
            $lastCell = '—';
            if ($log) {
                $lastCell = bbwa_log_badge($log->status) . ' <small>' . bbwa_h($log->sent_at) . '</small>'
                          . ($log->error_message ? '<br><small class="text-danger">' . bbwa_h(($log->error_code ? $log->error_code . ': ' : '') . $log->error_message) . '</small>' : '');
            }
            $html .= '<tr' . ($r->excluded ? ' class="text-muted" style="opacity:.6"' : '') . '>'
                  . '<td><input type="checkbox" name="ids[]" value="' . $r->id . '"></td>'
                  . '<td><code id="bbwa-num-' . $r->id . '">' . bbwa_h($r->phone_number) . '</code></td>'
                  . '<td>' . ($r->client_id
                        ? '<a href="clientssummary.php?userid=' . (int) $r->client_id . '">' . bbwa_h($r->label) . '</a> <small class="text-muted">client</small>'
                        : ($r->label ? bbwa_h($r->label) . ' <small class="text-muted">from file</small>' : '<span class="text-muted">—</span>')) . '</td>'
                  . '<td>' . ($r->excluded ? '<span class="label label-default">excluded</span>' : '<span class="label label-success">active</span>') . '</td>'
                  . '<td>' . $lastCell . '</td>'
                  . '<td><small>' . bbwa_h($r->note ?? '') . '</small></td>'
                  . '<td style="white-space:nowrap"><small class="text-muted">' . bbwa_h(substr($r->created_at, 0, 16)) . '</small> <button type="button" class="btn btn-xs btn-default" onclick="bbwaEditNumber(' . $r->id . ', \'' . bbwa_h($r->phone_number) . '\')">Edit</button></td></tr>';
        }
        $html .= '</tbody></table>' . $pager;
    }
    $html .= '</div></form>';

    $html .= '<form method="post" id="bbwa-edit-form" style="display:none">' . $token . '<input type="hidden" name="op" value="edit"><input type="hidden" name="list_id" value="' . $listId . '"><input type="hidden" name="row_id" id="bbwa-edit-id"><input type="hidden" name="new_number" id="bbwa-edit-phone"></form>';
    $html .= '<script>
    function bbwaListOp(op) {
        var f = document.getElementById("bbwa-list-form");
        if (!f.querySelector("input[name=\'ids[]\']:checked")) { alert("Select at least one number"); return; }
        document.getElementById("bbwa-list-op").value = op; f.submit();
    }
    function bbwaEditNumber(id, current) {
        var v = prompt("Edit number (any format — it will be cleaned):", current);
        if (v === null || v.trim() === "" || v === current) return;
        document.getElementById("bbwa-edit-id").value = id; document.getElementById("bbwa-edit-phone").value = v; document.getElementById("bbwa-edit-form").submit();
    }
    </script>';
    return $html;
}

function bbwa_rejected_report($listId, array $stats) {
    $rejected = $stats['rejected'] ?? [];
    $counts = $stats['reason_counts'] ?? [];
    $total = (int) ($stats['invalid'] ?? 0) + (int) ($stats['duplicates'] ?? 0) + (int) ($stats['blacklisted'] ?? 0);
    if (!$rejected && !$total) {
        return '';
    }
    $html = '<div class="panel panel-warning"><div class="panel-heading">Not uploaded — rejected on import <span class="badge">' . $total . '</span>'
          . '<a href="' . bbwa_base_url('lists') . '&id=' . $listId . '&op=rejected_csv" class="btn btn-xs btn-default pull-right">Download report (CSV)</a></div>';
    $html .= '<div class="panel-body" style="padding:8px 15px">';
    if ($counts) {
        $html .= '<strong>Why:</strong> ';
        $parts = [];
        foreach ($counts as $reason => $n) {
            $parts[] = bbwa_h($reason) . ' <span class="badge">' . (int) $n . '</span>';
        }
        $html .= implode(' · ', $parts);
    }
    if (!$rejected) {
        $html .= '<br><small class="text-muted">This list was imported before the detailed report existed; only the counts above are available.</small>';
    } else {
        $html .= ' <a href="#" onclick="var t=document.getElementById(\'bbwa-rejected\');t.style.display=t.style.display===\'none\'?\'\':\'none\';return false" style="margin-left:10px">show / hide the ' . count($rejected) . ' rows</a>';
    }
    $html .= '</div>';
    if ($rejected) {
        $html .= '<div id="bbwa-rejected" style="display:none;max-height:320px;overflow:auto"><table class="table table-condensed" style="margin:0"><thead><tr><th>Value in file</th><th>Reason</th></tr></thead><tbody>';
        foreach ($rejected as [$value, $reason]) {
            $html .= '<tr><td><code>' . bbwa_h($value) . '</code></td><td>' . bbwa_h($reason) . '</td></tr>';
        }
        $html .= '</tbody></table></div>';
    }
    return $html . '</div>';
}
