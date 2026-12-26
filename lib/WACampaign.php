<?php
namespace BigbangWA;

use WHMCS\Database\Capsule as DB;

class WACampaign {

    const EDITABLE = ['draft', 'scheduled', 'failed'];

    private static function row(array $data) {
        return [
            'campaign_name'     => $data['campaign_name'],
            'campaign_tag'      => $data['campaign_tag'] ?? null,
            'campaign_type'     => $data['campaign_type'] ?? 'marketing',
            'status'            => $data['status'] ?? 'draft',
            'template_name'     => $data['template_name'] ?? '',
            'template_language' => $data['template_language'] ?? '',
            'match_language'    => empty($data['match_language']) ? 0 : 1,
            'params_json'       => json_encode($data['params'] ?? [], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'filter_json'       => json_encode($data['filters'] ?? []),
            'recipients_count'  => (int) ($data['recipients_count'] ?? 0),
            'send_limit'        => (int) ($data['send_limit'] ?? 500),
            'schedule_time'     => $data['schedule_time'] ?? null,
        ];
    }

    public static function create(array $data) {
        try {
            $id = DB::table('mod_bbwa_campaigns')->insertGetId(self::row($data) + ['created_by' => (int) ($data['created_by'] ?? 0)]);
            return ['success' => true, 'campaign_id' => $id];
        } catch (\Exception $e) {
            return ['success' => false, 'error' => $e->getMessage()];
        }
    }

    public static function update($campaignId, array $data) {
        try {
            DB::table('mod_bbwa_campaigns')->where('id', $campaignId)->whereIn('status', self::EDITABLE)->update(self::row($data));
            return ['success' => true, 'campaign_id' => $campaignId];
        } catch (\Exception $e) {
            return ['success' => false, 'error' => $e->getMessage()];
        }
    }

    public static function get($campaignId) {
        $c = DB::table('mod_bbwa_campaigns')->where('id', $campaignId)->first();
        if ($c) {
            $c->filters = json_decode($c->filter_json ?: '[]', true) ?: [];
            $c->params = json_decode($c->params_json ?: '[]', true) ?: [];
            $c->template_key = $c->template_name . '|' . $c->template_language;
        }
        return $c;
    }

    public static function listAll($limit = 200, $status = null, $includeDirect = false) {
        $q = DB::table('mod_bbwa_campaigns')->where('status', '!=', 'deleted');
        if ($status && $status !== 'deleted') {
            $q->where('status', $status);
        }
        if (!$includeDirect) {
            $q->where(function ($w) {
                $w->whereNull('campaign_tag')->orWhere('campaign_tag', '!=', 'direct');
            });
        }
        return $q->orderBy('id', 'desc')->limit($limit)->get()->all();
    }

    public static function delete($campaignId) {
        DB::table('mod_bbwa_campaigns')->where('id', $campaignId)->where('status', '!=', 'sending')->update(['status' => 'deleted']);
    }

    public static function cancelSchedule($campaignId) {
        DB::table('mod_bbwa_campaigns')->where('id', $campaignId)->where('status', 'scheduled')->update(['status' => 'draft', 'schedule_time' => null]);
    }

    public static function toFormValues($c) {
        $f = $c->filters;
        return [
            'campaign_name' => $c->campaign_name,
            'campaign_tag' => $c->campaign_tag,
            'campaign_type' => $c->campaign_type,
            'template_key' => $c->template_key,
            'match_language' => (int) $c->match_language,
            'params' => $c->params,
            'send_limit' => $c->send_limit,
            'send_mode' => $c->status === 'scheduled' ? 'schedule' : 'draft',
            'schedule_time' => $c->schedule_time ? date('Y-m-d\TH:i', strtotime($c->schedule_time)) : '',
            'audience_mode' => (!empty($f['list_id']) || isset($f['numbers'])) ? 'list' : (!empty($f['include_clients']) ? 'selected' : 'filters'),
            'include_clients' => $f['include_clients'] ?? [],
            'list_id' => $f['list_id'] ?? 0,
            'client_status' => $f['client_status'] ?? [],
            'country' => $f['country'] ?? [],
            'min_spend' => $f['min_spend'] ?? '',
            'max_spend' => $f['max_spend'] ?? '',
            'inactive_days' => $f['inactive_days'] ?? '',
            'domain_expiring_days' => $f['domain_expiring_days'] ?? '',
            'service_type' => $f['service_type'] ?? '',
            'exclude_clients' => implode(', ', $f['exclude_clients'] ?? []),
            'invoice_status' => $f['invoice_status'] ?? [],
            'service_status' => $f['service_status'] ?? [],
            'domain_status' => $f['domain_status'] ?? [],
        ];
    }

    /**
     * Starts or continues a campaign. Sending is resumable: it works for $budgetSeconds, and whatever
     * is left stays in "sending" for the next cron run, so a large audience never dies with the web request.
     */
    public static function sendNow($campaignId, $budgetSeconds = 40) {
        $c = self::get($campaignId);
        if (!$c) {
            return ['success' => false, 'error' => 'Campaign not found'];
        }
        if (in_array($c->status, ['sent', 'deleted'], true)) {
            return ['success' => false, 'error' => 'Campaign already ' . $c->status];
        }
        if (!WAConfig::isConfigured()) {
            return ['success' => false, 'error' => 'WhatsApp credentials are not configured'];
        }
        if (WAConfig::get('sends_paused')) {
            return ['success' => false, 'error' => 'Automatic sending is paused - see Settings'];
        }
        $template = WATemplates::find($c->template_name, $c->template_language);
        if (!$template) {
            return ['success' => false, 'error' => 'Template "' . $c->template_name . '" (' . $c->template_language . ') is not in the template cache — refresh the Templates tab'];
        }
        if ($template->status !== 'APPROVED') {
            return ['success' => false, 'error' => 'Template "' . $template->name . '" is ' . $template->status . ', only APPROVED templates can be sent'];
        }

        $now = date('Y-m-d H:i:s');
        $claimed = DB::table('mod_bbwa_campaigns')->where('id', $campaignId)
            ->where(function ($q) use ($now) {
                $q->whereNull('locked_until')->orWhere('locked_until', '<', $now);
            })
            ->update(['locked_until' => date('Y-m-d H:i:s', time() + $budgetSeconds + 120)]);
        if (!$claimed) {
            return ['success' => false, 'error' => 'This campaign is being sent by another process right now'];
        }

        @set_time_limit($budgetSeconds + 120);
        $recipients = WAFilters::getFilteredClients($c->filters, (int) $c->send_limit ?: 500);
        if ($recipients->isEmpty()) {
            DB::table('mod_bbwa_campaigns')->where('id', $campaignId)->update(['locked_until' => null]);
            return ['success' => false, 'error' => 'No recipients match this audience'];
        }

        if ($c->status !== 'sending') {
            DB::table('mod_bbwa_campaigns')->where('id', $campaignId)->update(['status' => 'sending', 'recipients_count' => $recipients->count(), 'started_at' => $now]);
        }

        $already = array_flip(DB::table('mod_bbwa_logs')->where('campaign_id', $campaignId)->pluck('phone_number')->all());
        $api = new WAApi();
        $deadline = microtime(true) + $budgetSeconds;
        $remaining = 0;

        foreach ($recipients as $recipient) {
            if (isset($already[$recipient['phone']])) {
                continue;
            }
            if (microtime(true) > $deadline) {
                $remaining++;
                continue;
            }
            WAMessenger::sendTemplate($recipient, $template, $c->params, [
                'campaign_id' => $campaignId,
                'type' => $c->campaign_type,
                'source' => $c->campaign_tag === 'direct' ? 'direct' : 'campaign',
                'match_language' => (bool) $c->match_language,
                'api' => $api,
            ]);
            $already[$recipient['phone']] = true;
        }

        $counts = self::getStats($campaignId);
        $update = ['sent_count' => $counts['accepted'], 'failed_count' => $counts['failed'], 'skipped_count' => $counts['skipped'], 'locked_until' => null];
        if ($remaining === 0) {
            $update += ['status' => 'sent', 'completed_at' => date('Y-m-d H:i:s')];
            logActivity("BIGBANG WhatsApp campaign #{$campaignId} '{$c->campaign_name}' finished: {$counts['accepted']} accepted by Meta, {$counts['failed']} failed, {$counts['skipped']} skipped");
        }
        DB::table('mod_bbwa_campaigns')->where('id', $campaignId)->update($update);

        return ['success' => true, 'sent' => $counts['accepted'], 'failed' => $counts['failed'], 'skipped' => $counts['skipped'], 'remaining' => $remaining];
    }

    public static function getStats($campaignId) {
        $row = DB::table('mod_bbwa_logs')->where('campaign_id', $campaignId)->selectRaw("
            COUNT(*) as total,
            SUM(status IN ('sent','delivered','read')) as accepted,
            SUM(status IN ('delivered','read')) as delivered,
            SUM(status = 'read') as was_read,
            SUM(status = 'failed') as failed,
            SUM(status = 'skipped') as skipped
        ")->first();
        $accepted = (int) ($row->accepted ?? 0);
        $delivered = (int) ($row->delivered ?? 0);
        $read = (int) ($row->was_read ?? 0);
        return [
            'total' => (int) ($row->total ?? 0),
            'accepted' => $accepted,
            'delivered' => $delivered,
            'read' => $read,
            'failed' => (int) ($row->failed ?? 0),
            'skipped' => (int) ($row->skipped ?? 0),
            'delivery_rate' => $accepted > 0 ? round($delivered / $accepted * 100, 1) : 0,
            'read_rate' => $delivered > 0 ? round($read / $delivered * 100, 1) : 0,
        ];
    }

    public static function getLogs($campaignId, $status = null, $limit = 500) {
        $q = DB::table('mod_bbwa_logs')
            ->leftJoin('tblclients', 'tblclients.id', '=', 'mod_bbwa_logs.client_id')
            ->where('mod_bbwa_logs.campaign_id', $campaignId)
            ->select('mod_bbwa_logs.*', 'tblclients.firstname', 'tblclients.lastname', 'tblclients.companyname')
            ->orderBy('mod_bbwa_logs.id', 'desc')
            ->limit($limit);
        if ($status === 'delivered') {
            $q->whereIn('mod_bbwa_logs.status', ['delivered', 'read']);
        } elseif ($status) {
            $q->where('mod_bbwa_logs.status', $status);
        }
        return $q->get()->all();
    }

    public static function errorBreakdown($campaignId) {
        return DB::table('mod_bbwa_logs')->where('campaign_id', $campaignId)->whereIn('status', ['failed', 'skipped'])
            ->select('status', 'error_code', DB::raw('MAX(error_message) as error_message'), DB::raw('COUNT(*) as total'))
            ->groupBy('status', 'error_code')->orderBy('total', 'desc')->get()->all();
    }
}
