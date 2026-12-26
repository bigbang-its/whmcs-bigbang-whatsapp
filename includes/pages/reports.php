<?php
use WHMCS\Database\Capsule;
use BigbangWA\WAReports;

function bbwa_reports_page($vars) {
    $f = WAReports::readFilters($_GET);
    $f['q'] = bbwa_raw($f['q']);
    $base = bbwa_base_url('reports');
    $queryString = http_build_query(array_filter($f, fn($v) => $v !== '' && $v !== 0));
    $totals = WAReports::totals($f);
    $page = max(1, (int) ($_GET['page'] ?? 1));
    [$rows, $totalRows] = WAReports::messages($f, $page);
    $pages = max(1, (int) ceil($totalRows / 100));

    // every rule is scoped to #bbwa-reports so nothing leaks into the WHMCS admin theme
    $html = '<style>
    #bbwa-reports{direction:ltr;text-align:left}
    #bbwa-reports .bbwa-kpis{display:flex;flex-wrap:wrap;gap:10px;margin:0 0 16px}
    #bbwa-reports .bbwa-kpi{flex:1 1 130px;background:#fff;border:1px solid #e3e6ea;border-radius:6px;padding:12px 14px}
    #bbwa-reports .bbwa-kpi b{display:block;font-size:24px;line-height:1.2}
    #bbwa-reports .bbwa-kpi small{color:#6b7280}
    #bbwa-reports .bbwa-days{display:flex;align-items:flex-end;gap:3px;height:120px;padding:8px 10px 0;border-bottom:1px solid #e3e6ea;overflow-x:auto}
    #bbwa-reports .bbwa-day{flex:1 0 14px;max-width:34px;display:flex;flex-direction:column-reverse;height:100%}
    #bbwa-reports .bbwa-day i{display:block;width:100%}
    #bbwa-reports .bbwa-c-read{background:#16a34a}
    #bbwa-reports .bbwa-c-delivered{background:#3b82f6}
    #bbwa-reports .bbwa-c-accepted{background:#93c5fd}
    #bbwa-reports .bbwa-c-failed{background:#ef4444}
    #bbwa-reports .bbwa-legend span{display:inline-block;margin-right:14px;font-size:12px;color:#6b7280}
    #bbwa-reports .bbwa-legend i{display:inline-block;width:10px;height:10px;border-radius:2px;margin-right:4px}
    #bbwa-reports .bbwa-text{max-width:340px;white-space:pre-wrap;font-size:12px;max-height:54px;overflow:auto}
    #bbwa-reports .bbwa-filters .form-control{margin:0 4px 6px 0}
    </style><div id="bbwa-reports">';

    $campaigns = Capsule::table('mod_bbwa_campaigns')->where('status', '!=', 'deleted')->orderBy('id', 'desc')->limit(200)->pluck('campaign_name', 'id')->all();
    $templateNames = Capsule::table('mod_bbwa_logs')->whereNotNull('template_name')->where('template_name', '!=', '')->distinct()->orderBy('template_name')->pluck('template_name')->all();

    $html .= '<form method="get" class="form-inline bbwa-filters"><input type="hidden" name="module" value="bigbang_whatsapp"><input type="hidden" name="action" value="reports">'
          . '<input type="date" name="from" class="form-control input-sm" value="' . bbwa_h($f['from']) . '"> <input type="date" name="to" class="form-control input-sm" value="' . bbwa_h($f['to']) . '">'
          . '<select name="status" class="form-control input-sm"><option value="">Any status</option>';
    foreach (WAReports::STATUSES as $s) {
        $html .= '<option value="' . $s . '"' . ($f['status'] === $s ? ' selected' : '') . '>' . bbwa_h(['sent' => 'Accepted only', 'delivered' => 'Delivered (incl. read)'][$s] ?? ucfirst($s)) . '</option>';
    }
    $html .= '</select><select name="campaign_id" class="form-control input-sm" style="max-width:220px"><option value="0">Any campaign</option>';
    foreach ($campaigns as $id => $name) {
        $html .= '<option value="' . (int) $id . '"' . ($f['campaign_id'] === (int) $id ? ' selected' : '') . '>#' . (int) $id . ' ' . bbwa_h($name) . '</option>';
    }
    $html .= '</select><select name="template" class="form-control input-sm" style="max-width:200px"><option value="">Any template</option>';
    foreach ($templateNames as $name) {
        $html .= '<option value="' . bbwa_h($name) . '"' . ($f['template'] === $name ? ' selected' : '') . '>' . bbwa_h($name) . '</option>';
    }
    $html .= '</select><input type="text" name="q" class="form-control input-sm" placeholder="Number, text, error or message id" value="' . bbwa_h($f['q']) . '" style="min-width:230px">'
          . '<button class="btn btn-primary btn-sm">Apply</button> <a href="' . $base . '" class="btn btn-link btn-sm">Reset</a>'
          . '<span class="pull-right"><a class="btn btn-default btn-sm" href="' . $base . '&' . $queryString . '&export=csv">Export CSV</a> <a class="btn btn-default btn-sm" href="' . $base . '&' . $queryString . '&export=json">Export JSON</a></span></form>';

    $html .= '<div class="bbwa-kpis">';
    foreach ([
        ['Messages', $totals['total'], 'in this period'],
        ['Accepted by Meta', $totals['accepted'], 'sent + delivered + read'],
        ['Delivered', $totals['delivered'], $totals['delivery_rate'] . '% of accepted'],
        ['Read', $totals['read'], $totals['read_rate'] . '% of delivered'],
        ['Failed', $totals['failed'], 'rejected or undelivered'],
        ['Skipped', $totals['skipped'], 'blacklist, opt-out, sandbox, empty variable'],
    ] as [$label, $value, $hint]) {
        $html .= '<div class="bbwa-kpi"><b>' . (int) $value . '</b>' . $label . '<br><small>' . bbwa_h($hint) . '</small></div>';
    }
    $html .= '</div>';

    $days = WAReports::daily($f);
    if ($days) {
        $max = max(1, max(array_map(fn($d) => (int) $d->accepted + (int) $d->failed, $days)));
        $html .= '<div class="panel panel-default"><div class="panel-heading">Per day</div><div class="bbwa-days">';
        foreach ($days as $d) {
            $read = (int) $d->was_read;
            $delivered = (int) $d->delivered - $read;
            $accepted = (int) $d->accepted - (int) $d->delivered;
            $failed = (int) $d->failed;
            $title = $d->day . ': ' . (int) $d->accepted . ' accepted, ' . (int) $d->delivered . ' delivered, ' . $read . ' read, ' . $failed . ' failed';
            $html .= '<div class="bbwa-day" title="' . bbwa_h($title) . '">';
            foreach (['read' => $read, 'delivered' => $delivered, 'accepted' => $accepted, 'failed' => $failed] as $class => $n) {
                if ($n > 0) {
                    $html .= '<i class="bbwa-c-' . $class . '" style="height:' . round($n / $max * 100, 2) . '%"></i>';
                }
            }
            $html .= '</div>';
        }
        $html .= '</div><div class="panel-body bbwa-legend" style="padding:8px 12px"><span><i class="bbwa-c-read"></i>Read</span><span><i class="bbwa-c-delivered"></i>Delivered</span><span><i class="bbwa-c-accepted"></i>Accepted only</span><span><i class="bbwa-c-failed"></i>Failed</span>'
              . '<span>' . bbwa_h($days[0]->day) . ' → ' . bbwa_h(end($days)->day) . '</span></div></div>';
    }

    $group = function ($title, array $rows, $param) use ($base, $f) {
        if (!$rows) {
            return '';
        }
        $h = '<div class="panel panel-default"><div class="panel-heading">' . $title . '</div><table class="table table-condensed table-striped" style="margin:0"><thead><tr><th>' . $title . '</th><th>Messages</th><th>Accepted</th><th>Delivered</th><th>Read</th><th>Failed</th><th>Skipped</th><th>Delivery</th><th>Read rate</th></tr></thead><tbody>';
        foreach ($rows as $r) {
            $link = $r->grp ? $base . '&from=' . $f['from'] . '&to=' . $f['to'] . '&' . $param . '=' . urlencode((string) $r->grp) : '';
            $h .= '<tr><td>' . ($link ? '<a href="' . bbwa_h($link) . '">' . bbwa_h($r->label) . '</a>' : bbwa_h($r->label)) . '</td><td>' . (int) $r->total . '</td><td>' . (int) $r->accepted . '</td><td>' . (int) $r->delivered . '</td><td>' . (int) $r->was_read . '</td><td>' . (int) $r->failed . '</td><td>' . (int) $r->skipped . '</td>'
                . '<td>' . ($r->accepted ? round($r->delivered / $r->accepted * 100, 1) . '%' : '—') . '</td><td>' . ($r->delivered ? round($r->was_read / $r->delivered * 100, 1) . '%' : '—') . '</td></tr>';
        }
        return $h . '</tbody></table></div>';
    };
    $html .= '<div class="row"><div class="col-md-6">' . $group('Campaign', WAReports::byCampaign($f), 'campaign_id') . '</div><div class="col-md-6">' . $group('Template', WAReports::byTemplate($f), 'template') . '</div></div>';

    $errors = WAReports::errors($f);
    if ($errors) {
        $html .= '<div class="panel panel-warning"><div class="panel-heading">Errors and skip reasons</div><table class="table table-condensed" style="margin:0"><thead><tr><th>Status</th><th>Code</th><th>Reason</th><th>Messages</th></tr></thead><tbody>';
        foreach ($errors as $e) {
            $html .= '<tr><td>' . bbwa_log_badge($e->status) . '</td><td><code>' . bbwa_h($e->error_code) . '</code></td><td>' . bbwa_h($e->error_message) . '</td><td>' . (int) $e->total . '</td></tr>';
        }
        $html .= '</tbody></table><div class="panel-footer"><small>Numeric codes come from Meta — see the <a href="https://developers.facebook.com/docs/whatsapp/cloud-api/support/error-codes" target="_blank" rel="noopener">Cloud API error codes</a>. Text codes (BLACKLIST, OPTOUT, SANDBOX, EMPTY_VARIABLE, WINDOW) are this module\'s own skip reasons.</small></div></div>';
    }

    $html .= '<div class="panel panel-default"><div class="panel-heading">Messages <span class="badge">' . $totalRows . '</span></div>';
    if (!$rows) {
        $html .= '<div class="panel-body text-muted">No messages match these filters.</div>';
    } else {
        $html .= '<div class="table-responsive"><table class="table table-condensed table-striped" style="margin:0"><thead><tr><th>Sent</th><th>Number</th><th>Recipient</th><th>Source</th><th>Template</th><th>Status</th><th>Delivered</th><th>Read</th><th>Message</th><th>Error</th></tr></thead><tbody>';
        foreach ($rows as $l) {
            $name = trim(($l->firstname ?? '') . ' ' . ($l->lastname ?? ''));
            $html .= '<tr><td><small>' . bbwa_h(bbwa_local_time($l->sent_at)) . '</small></td>'
                  . '<td><a href="' . bbwa_base_url('conversations') . '&number=' . bbwa_h($l->phone_number) . '"><code>' . bbwa_h($l->phone_number) . '</code></a></td>'
                  . '<td>' . ($l->client_id ? '<a href="clientssummary.php?userid=' . (int) $l->client_id . '">' . bbwa_h($name ?: '#' . $l->client_id) . '</a>' : ($l->recipient_name ? bbwa_h($l->recipient_name) : '<span class="text-muted">—</span>')) . '</td>'
                  . '<td><small>' . bbwa_h($l->source) . ($l->campaign_id ? ' <a href="' . bbwa_base_url('campaigns') . '&view=stats&id=' . (int) $l->campaign_id . '">#' . (int) $l->campaign_id . '</a>' : '') . ($l->sandbox ? ' · sandbox' : '') . '</small></td>'
                  . '<td><small>' . ($l->template_name ? '<code>' . bbwa_h($l->template_name) . '</code> ' . bbwa_h($l->template_language) : 'free text') . '</small></td>'
                  . '<td>' . bbwa_log_badge($l->status) . '</td><td><small>' . bbwa_h($l->delivered_at ? bbwa_local_time($l->delivered_at) : '—') . '</small></td><td><small>' . bbwa_h($l->read_at ? bbwa_local_time($l->read_at) : '—') . '</small></td>'
                  . '<td><div class="bbwa-text" dir="auto">' . bbwa_h($l->message_text ?? '') . '</div></td>'
                  . '<td>' . ($l->error_code ? '<code>' . bbwa_h($l->error_code) . '</code> ' : '') . '<small>' . bbwa_h($l->error_message ?? '') . '</small></td></tr>';
        }
        $html .= '</tbody></table></div>';
        if ($pages > 1) {
            $html .= '<div class="panel-footer text-center">';
            for ($p = max(1, $page - 5); $p <= min($pages, $page + 5); $p++) {
                $html .= '<a class="btn btn-xs btn-' . ($p === $page ? 'primary' : 'default') . '" href="' . $base . '&' . $queryString . '&page=' . $p . '">' . $p . '</a> ';
            }
            $html .= '<span class="text-muted">page ' . $page . ' of ' . $pages . ' · 100 per page</span></div>';
        }
    }
    return $html . '</div></div>';
}
