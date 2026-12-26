<?php
use WHMCS\Database\Capsule;
use BigbangWA\WABlacklist;

function bbwa_blacklist_page($vars) {
    $base = bbwa_base_url('blacklist');
    $adminId = (int) ($_SESSION['adminid'] ?? 0);
    $notice = '';

    if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['op'])) {
        check_token('WHMCS.admin.default');
        $reason = trim(bbwa_raw($_POST['reason'] ?? '')) ?: null;
        $r = null;
        switch ($_POST['op']) {
            case 'add':
                $r = WABlacklist::add($_POST['number'] ?? '', $reason, $adminId);
                break;
            case 'prefix':
                $r = WABlacklist::blockPrefix($_POST['prefix'] ?? '', $reason, $adminId);
                break;
            case 'remove':
                $r = WABlacklist::remove($_POST['number'] ?? '');
                break;
            case 'import_text':
                $r = WABlacklist::importLines(preg_split('/\r\n|\r|\n/', bbwa_raw($_POST['numbers'] ?? '')), $reason, $adminId);
                break;
            case 'import_csv':
                if (!empty($_FILES['csv']['tmp_name']) && is_uploaded_file($_FILES['csv']['tmp_name'])) {
                    $raw = preg_replace('/^\xEF\xBB\xBF/', '', (string) file_get_contents($_FILES['csv']['tmp_name']));
                    $r = WABlacklist::importLines(preg_split('/\r\n|\r|\n/', $raw), $reason, $adminId);
                } else {
                    $r = ['success' => false, 'error' => 'No file uploaded'];
                }
                break;
        }
        if ($r) {
            $notice = bbwa_alert($r['success'], $r['message'] ?? $r['error']);
        }
    }

    $q = trim((string) ($_GET['q'] ?? ''));
    $page = max(1, (int) ($_GET['page'] ?? 1));
    $perPage = 100;
    $query = Capsule::table('mod_bbwa_blacklist');
    if ($q !== '') {
        $digits = preg_replace('/\D/', '', $q);
        $query->where(function ($w) use ($q, $digits) {
            $w->where('reason', 'like', '%' . $q . '%');
            if ($digits !== '') {
                $w->orWhere('phone_number', 'like', '%' . $digits . '%');
            }
        });
    }
    $total = $query->count();
    $rows = $query->orderBy('id', 'desc')->offset(($page - 1) * $perPage)->limit($perPage)->get();
    $pages = max(1, (int) ceil($total / $perPage));
    $token = generate_token('WHMCS.admin.default');

    $html = $notice . '<div class="row"><div class="col-md-4">';
    $html .= '<div class="panel panel-primary"><div class="panel-heading">Add number</div><div class="panel-body"><form method="post">' . $token . '<input type="hidden" name="op" value="add">'
          . '<div class="form-group"><input type="text" name="number" class="form-control" placeholder="15551234567" required></div>'
          . '<div class="form-group"><input type="text" name="reason" class="form-control" placeholder="Reason (optional)"></div>'
          . '<button class="btn btn-primary btn-block">Block</button></form></div></div>';

    $html .= '<div class="panel panel-default"><div class="panel-heading">Block by prefix</div><div class="panel-body"><form method="post" onsubmit="return confirm(\'Block every client number that starts with this prefix?\')">' . $token . '<input type="hidden" name="op" value="prefix">'
          . '<div class="form-group"><input type="text" name="prefix" class="form-control" placeholder="e.g. 96650" required><p class="help-block">Country code first, no plus sign</p></div>'
          . '<div class="form-group"><input type="text" name="reason" class="form-control" placeholder="Reason"></div>'
          . '<button class="btn btn-warning btn-block">Block prefix</button></form></div></div>';

    $html .= '<div class="panel panel-default"><div class="panel-heading">Import</div><div class="panel-body">'
          . '<form method="post">' . $token . '<input type="hidden" name="op" value="import_text">'
          . '<div class="form-group"><textarea name="numbers" class="form-control" rows="5" placeholder="one per line: number[,reason]&#10;15551234567,unsubscribed&#10;15557654321"></textarea></div>'
          . '<div class="form-group"><input type="text" name="reason" class="form-control" placeholder="Default reason"></div>'
          . '<button class="btn btn-default btn-block">Import list</button></form><hr>'
          . '<form method="post" enctype="multipart/form-data">' . $token . '<input type="hidden" name="op" value="import_csv">'
          . '<div class="form-group"><input type="file" name="csv" accept=".csv,text/csv" required><p class="help-block">Columns: number, reason — the same format as the export</p></div>'
          . '<button class="btn btn-default btn-block">Import CSV file</button></form>'
          . '</div></div></div>';

    $html .= '<div class="col-md-8"><div class="panel panel-default"><div class="panel-heading">Blocked numbers <span class="badge">' . $total . '</span>'
          . '<a href="' . $base . '&op=export" class="btn btn-xs btn-default pull-right">Export CSV</a></div>';
    $html .= '<div class="panel-body"><form method="get" class="form-inline"><input type="hidden" name="module" value="bigbang_whatsapp"><input type="hidden" name="action" value="blacklist">'
          . '<input type="text" name="q" class="form-control" placeholder="Search number or reason" value="' . bbwa_h(bbwa_raw($q)) . '"> <button class="btn btn-default">Search</button>'
          . ($q !== '' ? ' <a href="' . $base . '" class="btn btn-link">clear</a>' : '') . '</form></div>';

    if ($rows->isEmpty()) {
        $html .= '<div class="panel-body text-muted">Nothing blocked' . ($q !== '' ? ' for this search' : '') . '</div>';
    } else {
        $html .= '<table class="table table-condensed table-striped" style="margin:0"><thead><tr><th>Number</th><th>Reason</th><th>Added</th><th></th></tr></thead><tbody>';
        foreach ($rows as $r) {
            $html .= '<tr><td><code>' . bbwa_h($r->phone_number) . '</code></td><td>' . bbwa_h($r->reason ?? '') . '</td><td>' . bbwa_h($r->created_at) . '</td>'
                  . '<td><form method="post" style="display:inline">' . $token . '<input type="hidden" name="op" value="remove"><input type="hidden" name="number" value="' . bbwa_h($r->phone_number) . '"><button class="btn btn-xs btn-danger">Unblock</button></form></td></tr>';
        }
        $html .= '</tbody></table>';
        if ($pages > 1) {
            $html .= '<div class="panel-body text-center">';
            for ($p = max(1, $page - 6); $p <= min($pages, $page + 6); $p++) {
                $html .= '<a class="btn btn-xs btn-' . ($p === $page ? 'primary' : 'default') . '" href="' . $base . '&page=' . $p . ($q !== '' ? '&q=' . urlencode($q) : '') . '">' . $p . '</a> ';
            }
            $html .= '<span class="text-muted">of ' . $pages . '</span></div>';
        }
    }
    return $html . '</div></div></div>';
}
