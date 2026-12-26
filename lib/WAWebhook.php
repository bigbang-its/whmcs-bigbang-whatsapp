<?php
namespace BigbangWA;

use WHMCS\Database\Capsule as DB;

class WAWebhook {

    const RANK = ['pending' => 0, 'sent' => 1, 'delivered' => 2, 'read' => 3];
    const STOP_WORDS = ['stop', 'stop all', 'unsubscribe', 'opt out', 'opt-out', 'الغاء', 'إلغاء', 'ايقاف', 'إيقاف', 'الغاء الاشتراك', 'إلغاء الاشتراك'];

    /** GET handshake from Meta: returns the challenge to echo, or null when the token does not match. */
    public static function verify(array $get) {
        $expected = WAConfig::secret('verify_token');
        $mode = (string) ($get['hub_mode'] ?? '');
        $token = (string) ($get['hub_verify_token'] ?? '');
        if ($expected === '' || $mode !== 'subscribe' || !hash_equals($expected, $token)) {
            return null;
        }
        return (string) ($get['hub_challenge'] ?? '');
    }

    /** Every POST must carry Meta's HMAC signature. Without a stored app secret nothing is accepted. */
    public static function signatureValid($rawBody, $header) {
        $secret = WAConfig::secret('app_secret');
        if ($secret === '') {
            return false;
        }
        return hash_equals('sha256=' . hash_hmac('sha256', $rawBody, $secret), (string) $header);
    }

    public static function handle($rawBody) {
        $data = json_decode((string) $rawBody, true);
        $result = ['statuses' => 0, 'messages' => 0];
        if (!is_array($data) || ($data['object'] ?? '') !== 'whatsapp_business_account') {
            return $result;
        }
        WADatabase::useUtf8mb4();
        foreach (($data['entry'] ?? []) as $entry) {
            foreach (($entry['changes'] ?? []) as $change) {
                $value = $change['value'] ?? [];
                $field = (string) ($change['field'] ?? '');
                if ($field === 'messages') {
                    foreach (($value['statuses'] ?? []) as $status) {
                        $result['statuses'] += self::applyStatus($status) ? 1 : 0;
                    }
                    $names = [];
                    foreach (($value['contacts'] ?? []) as $contact) {
                        $names[(string) ($contact['wa_id'] ?? '')] = (string) ($contact['profile']['name'] ?? '');
                    }
                    foreach (($value['messages'] ?? []) as $message) {
                        $result['messages'] += self::storeInbound($message, $names) ? 1 : 0;
                    }
                } elseif ($field === 'message_template_status_update') {
                    self::applyTemplateStatus($value);
                } elseif ($field === 'smb_message_echoes') {
                    // Coexistence: messages the business sends from the WhatsApp Business app on the phone
                    foreach (($value['message_echoes'] ?? []) as $echo) {
                        $result['messages'] += self::storeEcho($echo) ? 1 : 0;
                    }
                } elseif ($field === 'history') {
                    // Coexistence: a backfill of past conversations from the phone
                    $result['messages'] += self::storeHistory($value);
                } elseif ($field === 'account_update') {
                    // Coexistence/account health: offboarded, reconnected, disabled, partner removed
                    self::handleAccountUpdate($value);
                }
            }
        }
        return $result;
    }

    private static function handleAccountUpdate(array $value) {
        $event = strtoupper((string) ($value['event'] ?? ''));
        logActivity('BIGBANG WhatsApp account_update: ' . ($event !== '' ? $event : substr(json_encode($value, JSON_UNESCAPED_UNICODE), 0, 180)));
        $down = ['ACCOUNT_OFFBOARDED', 'ACCOUNT_DELETED', 'PARTNER_REMOVED', 'DISABLED_UPDATE'];
        if (in_array($event, $down, true)) {
            WAConfig::set('sends_paused', '1');
            self::adminAlert('WhatsApp sending paused', 'Meta reported "' . $event . '" for your WhatsApp Business account. Campaigns, reminders and other automatic messages are paused until Meta reports the account as reconnected, or you resume them under Addons > BIGBANG WhatsApp > Settings.');
        } elseif ($event === 'ACCOUNT_RECONNECTED') {
            WAConfig::set('sends_paused', '');
            self::adminAlert('WhatsApp sending resumed', 'Meta reported your WhatsApp Business account as reconnected. Automatic messages have resumed.');
        }
    }

    /** Tells the WHMCS admins who receive system emails, through WHMCS's own mailer. */
    private static function adminAlert($subject, $body) {
        logActivity('BIGBANG WhatsApp: ' . $subject);
        try {
            localAPI('SendAdminEmail', ['customsubject' => $subject, 'custommessage' => $body, 'type' => 'system']);
        } catch (\Throwable $e) {
            logActivity('BIGBANG WhatsApp: the alert email could not be sent - ' . $e->getMessage());
        }
    }

    private static function applyStatus(array $s) {
        $wamid = (string) ($s['id'] ?? '');
        $status = strtolower((string) ($s['status'] ?? ''));
        if ($wamid === '' || $status === '') {
            return false;
        }
        $log = DB::table('mod_bbwa_logs')->where('wamid', $wamid)->first(['id', 'status']);
        if (!$log) {
            return false;
        }
        $at = date('Y-m-d H:i:s', (int) ($s['timestamp'] ?? time()) ?: time());

        if ($status === 'failed') {
            if (in_array($log->status, ['delivered', 'read'], true)) {
                return false;
            }
            $err = $s['errors'][0] ?? [];
            $message = (string) ($err['title'] ?? $err['message'] ?? 'Delivery failed');
            $details = (string) ($err['error_data']['details'] ?? '');
            DB::table('mod_bbwa_logs')->where('id', $log->id)->update([
                'status' => 'failed',
                'failed_at' => $at,
                'error_code' => (string) ($err['code'] ?? 'FAILED'),
                'error_message' => $details !== '' && $details !== $message ? $message . ' — ' . $details : $message,
            ]);
            return true;
        }

        if (!isset(self::RANK[$status])) {
            return false;
        }
        // webhooks can arrive out of order: fill the timestamp always, move the status only forward
        $update = [];
        if ($status === 'delivered') {
            $update['delivered_at'] = $at;
        } elseif ($status === 'read') {
            $update['read_at'] = $at;
        }
        if ((self::RANK[$log->status] ?? -1) < self::RANK[$status] && $log->status !== 'skipped') {
            $update['status'] = $status;
            if ($log->status === 'failed') {
                $update['error_code'] = null;
                $update['error_message'] = null;
            }
        }
        if ($update) {
            DB::table('mod_bbwa_logs')->where('id', $log->id)->update($update);
        }
        return true;
    }

    private static function storeInbound(array $m, array $names) {
        $wamid = (string) ($m['id'] ?? '');
        $from = preg_replace('/\D/', '', (string) ($m['from'] ?? ''));
        if ($wamid === '' || $from === '' || DB::table('mod_bbwa_inbound')->where('wamid', $wamid)->exists()) {
            return false;
        }
        $type = (string) ($m['type'] ?? 'unknown');
        switch ($type) {
            case 'text':        $text = (string) ($m['text']['body'] ?? ''); break;
            case 'button':      $text = (string) ($m['button']['text'] ?? ''); break;
            case 'interactive': $text = (string) ($m['interactive']['button_reply']['title'] ?? $m['interactive']['list_reply']['title'] ?? ''); break;
            case 'reaction':    $text = (string) ($m['reaction']['emoji'] ?? ''); break;
            case 'contacts':
                $cs = [];
                foreach (($m['contacts'] ?? []) as $c) {
                    $nm = (string) ($c['name']['formatted_name'] ?? $c['name']['first_name'] ?? '');
                    $ph = [];
                    foreach (($c['phones'] ?? []) as $pp) { $ph[] = (string) ($pp['phone'] ?? $pp['wa_id'] ?? ''); }
                    $cs[] = trim(($nm !== '' ? $nm : 'Contact') . ($ph ? ' (' . implode(', ', array_filter($ph)) . ')' : ''));
                }
                $text = $cs ? '👤 ' . implode(' · ', $cs) : '[contacts]';
                break;
            case 'location':    $text = trim(($m['location']['name'] ?? '') . ' ' . ($m['location']['latitude'] ?? '') . ',' . ($m['location']['longitude'] ?? '')); break;
            case 'image': case 'video': case 'audio': case 'document': case 'sticker':
                $text = trim('[' . $type . '] ' . ($m[$type]['caption'] ?? $m[$type]['filename'] ?? '')); break;
            default:            $text = '[' . $type . ']';
        }

        $client = WALists::clientsByPhone()[$from] ?? null;
        DB::table('mod_bbwa_inbound')->insert([
            'wamid' => $wamid,
            'phone_number' => (string) $from,
            'client_id' => $client ? (int) $client->id : null,
            'profile_name' => mb_substr((string) ($names[$from] ?? ''), 0, 191),
            'message_type' => mb_substr($type, 0, 30),
            'message_text' => $text,
            'payload_json' => json_encode($m, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'received_at' => date('Y-m-d H:i:s', (int) ($m['timestamp'] ?? time()) ?: time()),
        ]);

        if (WAConfig::isOn('stop_keyword') && in_array(mb_strtolower(trim($text, " \t\r\n.!\"'")), self::STOP_WORDS, true)) {
            // an opt-out is never answered by the agent below: the blacklist check stops it
            WABlacklist::add($from, 'Replied "' . mb_substr(trim($text), 0, 40) . '" on WhatsApp', 0);
        }

        // Automatic AI agent reply (off by default; set under Settings). Never throws — the webhook
        // must still return 200 — and dedup on wamid above means a Meta retry cannot double-reply.
        WAAgent::maybeRespond([
            'wamid' => $wamid,
            'phone' => $from,
            'text' => $text,
            'type' => $type,
            'client_id' => $client ? (int) $client->id : 0,
            'profile_name' => (string) ($names[$from] ?? ''),
        ]);

        // Detect a confirmed appointment in this thread and schedule its reminders. Gated and safe
        // (never throws), and independent of the reply agent so it also works while the agent is off.
        WAAppointments::detectFromConversation($from, $client ? (int) $client->id : 0);
        return true;
    }

    /**
     * An echo of a message the business sent from the WhatsApp Business app (coexistence).
     * Stored as an outbound row so it shows on the sent side of the conversation.
     */
    private static function storeEcho(array $m) {
        $wamid = (string) ($m['id'] ?? '');
        $to = preg_replace('/\D/', '', (string) ($m['to'] ?? ''));
        if ($wamid === '' || $to === '') {
            return false;
        }
        // skip messages we already logged when we sent them ourselves through the API
        if (DB::table('mod_bbwa_logs')->where('wamid', $wamid)->exists()) {
            return false;
        }
        $type = (string) ($m['type'] ?? 'unknown');
        $mediaUrl = '';
        $mediaType = '';
        switch ($type) {
            case 'text':     $text = (string) ($m['text']['body'] ?? ''); break;
            case 'reaction': $text = (string) ($m['reaction']['emoji'] ?? ''); break;
            case 'location': $text = trim(($m['location']['name'] ?? '') . ' ' . ($m['location']['latitude'] ?? '') . ',' . ($m['location']['longitude'] ?? '')); break;
            case 'image': case 'video': case 'audio': case 'document': case 'sticker':
                $caption = (string) ($m[$type]['caption'] ?? $m[$type]['filename'] ?? '');
                $text = $caption !== '' ? $caption : '[' . $type . ']';
                if (!empty($m[$type]['id'])) {
                    // only the Meta media id is kept; the file is fetched when an admin opens it
                    $mediaUrl = 'meta:' . (string) $m[$type]['id'];
                    $mediaType = $type === 'sticker' ? 'image' : $type;
                }
                break;
            default:         $text = '[' . $type . ']';
        }

        $client = WALists::clientsByPhone()[$to] ?? null;
        DB::table('mod_bbwa_logs')->insert([
            'client_id' => $client ? (int) $client->id : null,
            'phone_number' => (string) $to,
            'recipient_name' => $client ? mb_substr(trim($client->firstname . ' ' . $client->lastname), 0, 191) : null,
            'source' => 'app_echo',
            'message_kind' => $mediaType !== '' ? 'media' : ($type === 'text' ? 'text' : 'media'),
            'message_text' => $text,
            'media_url' => $mediaUrl !== '' ? $mediaUrl : null,
            'media_type' => $mediaType !== '' ? $mediaType : null,
            'wamid' => $wamid,
            'status' => 'sent',
            'sandbox' => 0,
            'sent_at' => date('Y-m-d H:i:s', (int) ($m['timestamp'] ?? time()) ?: time()),
            'created_at' => date('Y-m-d H:i:s'),
        ]);
        return true;
    }

    /** Backfill of past conversations (coexistence). Routes each message to inbound or outbound by direction. */
    private static function storeHistory(array $value) {
        $business = preg_replace('/\D/', '', (string) ($value['metadata']['display_phone_number'] ?? WAConfig::get('own_display_number')));
        $count = 0;
        foreach (($value['history'] ?? []) as $chunk) {
            foreach (($chunk['threads'] ?? []) as $thread) {
                foreach (($thread['messages'] ?? []) as $msg) {
                    $count += self::storeHistoryMessage((array) $msg, $business, (string) ($thread['id'] ?? '')) ? 1 : 0;
                }
            }
        }
        if ($count > 0) {
            logActivity('BIGBANG WhatsApp history sync stored ' . $count . ' past messages');
        }
        return $count;
    }

    private static function storeHistoryMessage(array $m, $business, $threadId) {
        $wamid = (string) ($m['id'] ?? '');
        if ($wamid === '') {
            return false;
        }
        $from = preg_replace('/\D/', '', (string) ($m['from'] ?? ''));
        $isOut = ($business !== '' && $from === $business);
        if (isset($m['history_context']['from_me'])) {
            $isOut = (bool) $m['history_context']['from_me'];
        }
        $type = (string) ($m['type'] ?? 'unknown');
        $text = self::messageText($m, $type);
        $at = date('Y-m-d H:i:s', (int) ($m['timestamp'] ?? time()) ?: time());

        if ($isOut) {
            $peer = preg_replace('/\D/', '', (string) ($m['to'] ?? $threadId));
            if ($peer === '' || DB::table('mod_bbwa_logs')->where('wamid', $wamid)->exists()) {
                return false;
            }
            $client = WALists::clientsByPhone()[$peer] ?? null;
            DB::table('mod_bbwa_logs')->insert([
                'client_id' => $client ? (int) $client->id : null,
                'phone_number' => $peer,
                'recipient_name' => $client ? mb_substr(trim($client->firstname . ' ' . $client->lastname), 0, 191) : null,
                'source' => 'history',
                'message_kind' => $type === 'text' ? 'text' : 'media',
                'message_text' => $text,
                'media_type' => in_array($type, ['image', 'video', 'audio', 'document', 'sticker'], true) ? ($type === 'sticker' ? 'image' : $type) : null,
                'wamid' => $wamid,
                'status' => 'delivered',
                'sandbox' => 0,
                'sent_at' => $at,
            ]);
        } else {
            $peer = preg_replace('/\D/', '', (string) ($m['from'] ?? $threadId));
            if ($peer === '' || DB::table('mod_bbwa_inbound')->where('wamid', $wamid)->exists()) {
                return false;
            }
            $client = WALists::clientsByPhone()[$peer] ?? null;
            DB::table('mod_bbwa_inbound')->insert([
                'wamid' => $wamid,
                'phone_number' => $peer,
                'client_id' => $client ? (int) $client->id : null,
                'profile_name' => '',
                'message_type' => mb_substr($type, 0, 30),
                'message_text' => $text,
                'payload_json' => json_encode($m, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                'received_at' => $at,
                'is_read' => 1,
            ]);
        }
        return true;
    }

    /** Human-readable text for a message object, shared by history handling. */
    private static function messageText(array $m, $type) {
        switch ($type) {
            case 'text':        return (string) ($m['text']['body'] ?? '');
            case 'button':      return (string) ($m['button']['text'] ?? '');
            case 'interactive': return (string) ($m['interactive']['button_reply']['title'] ?? $m['interactive']['list_reply']['title'] ?? '');
            case 'reaction':    return (string) ($m['reaction']['emoji'] ?? '');
            case 'location':    return trim(($m['location']['name'] ?? '') . ' ' . ($m['location']['latitude'] ?? '') . ',' . ($m['location']['longitude'] ?? ''));
            case 'image': case 'video': case 'audio': case 'document': case 'sticker':
                $c = (string) ($m[$type]['caption'] ?? $m[$type]['filename'] ?? '');
                return $c !== '' ? $c : '[' . $type . ']';
            default:            return '[' . $type . ']';
        }
    }

    private static function applyTemplateStatus(array $value) {
        $name = (string) ($value['message_template_name'] ?? '');
        $language = (string) ($value['message_template_language'] ?? '');
        $event = strtoupper((string) ($value['event'] ?? ''));
        if ($name === '' || $event === '') {
            return;
        }
        $q = DB::table('mod_bbwa_templates')->where('name', $name);
        if ($language !== '') {
            $q->where('language', $language);
        }
        $q->update(['status' => $event, 'rejected_reason' => mb_substr((string) ($value['reason'] ?? ''), 0, 191)]);
    }
}
