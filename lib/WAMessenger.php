<?php
namespace BigbangWA;

use WHMCS\Database\Capsule as DB;

/**
 * Every outbound message goes through here so the blacklist, client preferences,
 * the sandbox allow-list and logging are applied the same way everywhere.
 */
class WAMessenger {

    /**
     * @param array $recipient ['id', 'phone', 'firstname', 'lastname', 'name', 'company', 'email', 'language']
     * @param array $opts      campaign_id, type (preference type), source, match_language, context (extra placeholders), api
     * @return array ['outcome' => sent|failed|skipped, 'error' => ?, 'log_id' => int]
     */
    /** The header image/video/document link inside built template components, or null. */
    private static function headerMedia(array $components) {
        foreach ($components as $c) {
            if (($c['type'] ?? '') !== 'header') {
                continue;
            }
            foreach ((array) ($c['parameters'] ?? []) as $p) {
                $t = (string) ($p['type'] ?? '');
                if (in_array($t, ['image', 'video', 'document'], true)) {
                    $link = (string) ($p[$t]['link'] ?? '');
                    if ($link !== '') {
                        return ['url' => $link, 'type' => $t];
                    }
                }
            }
        }
        return null;
    }

    public static function sendTemplate(array $recipient, $template, array $params, array $opts = []) {
        $phone = (string) ($recipient['phone'] ?? '');
        if (!empty($opts['match_language'])) {
            $template = WATemplates::forClientLanguage(
                $template,
                isset($opts['force_language']) && $opts['force_language'] !== ''
                    ? $opts['force_language']
                    : ($recipient['language'] ?? '')
            );
        }
        $log = self::baseLog($recipient, $opts) + [
            'message_kind' => 'template',
            'template_name' => $template->name,
            'template_language' => $template->language,
        ];

        if ($blocked = self::blockedReason($recipient, $opts)) {
            return self::finish($log, 'skipped', $blocked[0], $blocked[1]);
        }
        if ($template->status !== 'APPROVED') {
            return self::finish($log, 'failed', 'TEMPLATE', 'Template is ' . $template->status . ', not APPROVED');
        }

        $built = WATemplates::build($template, $params, WATemplates::contextFor($recipient, (array) ($opts['context'] ?? [])));
        if (!$built['success']) {
            return self::finish($log, 'skipped', $built['error_code'], $built['error']);
        }
        $log['message_text'] = $built['preview'];
        // what the client sees under the bubble: the label and the URL after {{1}} is filled in
        $log['buttons_json'] = self::resolvedButtons($template, $built['components']) ?: null;
        // a template with an image/video/document header: remember the media link so the conversation
        // thread shows the actual picture that was sent, not just the body text
        $hm = self::headerMedia($built['components']);
        if ($hm) {
            $log['media_url'] = $hm['url'];
            $log['media_type'] = $hm['type'];
        }

        $api = $opts['api'] ?? new WAApi();
        $r = $api->sendTemplate($phone, $template->name, $template->language, $built['components']);
        return self::finish($log, $r['success'] ? 'sent' : 'failed', $r['error_code'] ?? null, $r['error'] ?? null, $r['wamid'] ?? null);
    }

    /** Free-form text — Meta only delivers it inside the 24-hour customer service window. */
    public static function sendText(array $recipient, $text, array $opts = []) {
        $phone = (string) ($recipient['phone'] ?? '');
        $text = trim(WATemplates::renderValueMultiline($text, WATemplates::contextFor($recipient, (array) ($opts['context'] ?? []))));
        $log = self::baseLog($recipient, $opts) + ['message_kind' => 'text', 'message_text' => $text];

        if ($blocked = self::blockedReason($recipient, $opts)) {
            return self::finish($log, 'skipped', $blocked[0], $blocked[1]);
        }
        if ($text === '') {
            return self::finish($log, 'skipped', 'EMPTY', 'Message is empty');
        }
        if (!self::windowOpen($phone)) {
            return self::finish($log, 'skipped', 'WINDOW', 'No message from this number in the last 24 hours — a template is required');
        }
        $api = $opts['api'] ?? new WAApi();
        $r = $api->sendText($phone, $text);
        return self::finish($log, $r['success'] ? 'sent' : 'failed', $r['error_code'] ?? null, $r['error'] ?? null, $r['wamid'] ?? null);
    }

    /**
     * Send an uploaded file (voice note, image, video or document) to an open conversation.
     * Like free text, Meta only delivers it inside the 24-hour customer service window.
     * @param array $file a single $_FILES entry ['name','tmp_name','size','error']
     * @param string $caption optional text shown with image/video/document
     */
    public static function sendMedia(array $recipient, array $file, $caption = '', array $opts = []) {
        $phone = (string) ($recipient['phone'] ?? '');
        $mime = self::detectMime($file);
        $type = self::mediaTypeFor($mime, (string) ($file['name'] ?? ''));
        $caption = trim(WATemplates::renderValueMultiline((string) $caption, WATemplates::contextFor($recipient, (array) ($opts['context'] ?? []))));
        $log = self::baseLog($recipient, $opts) + [
            'message_kind' => 'media',
            'media_type' => $type,
            'message_text' => $caption !== '' ? $caption : '[' . $type . ': ' . ($file['name'] ?? 'file') . ']',
        ];

        if ($blocked = self::blockedReason($recipient, $opts)) {
            return self::finish($log, 'skipped', $blocked[0], $blocked[1]);
        }
        if (empty($file['tmp_name']) || !is_uploaded_file($file['tmp_name']) || (int) ($file['error'] ?? 1) !== 0) {
            return self::finish($log, 'skipped', 'FILE', 'No file was uploaded');
        }
        // WhatsApp caps: image/sticker 5MB, audio/video 16MB, document 100MB — guard the largest.
        $limits = ['image' => 5, 'audio' => 16, 'video' => 16, 'document' => 100];
        $maxMb = $limits[$type] ?? 16;
        if ((int) ($file['size'] ?? 0) > $maxMb * 1024 * 1024) {
            return self::finish($log, 'skipped', 'TOOBIG', 'File is larger than WhatsApp allows for ' . $type . ' (' . $maxMb . ' MB)');
        }
        if (!self::windowOpen($phone)) {
            return self::finish($log, 'skipped', 'WINDOW', 'No message from this number in the last 24 hours — media needs an open 24-hour window');
        }

        // A browser records a voice note as webm/opus, which WhatsApp rejects — transcode it to
        // ogg/opus (what WhatsApp uses for voice notes). Audio already in an accepted format is sent as-is.
        $uploadPath = $file['tmp_name'];
        $uploadMime = $mime;
        $uploadName = (string) ($file['name'] ?? '');
        $tempOgg = null;
        if ($type === 'audio' && !self::isAcceptedAudio($mime)) {
            $tempOgg = self::transcodeToOpus($file['tmp_name']);
            if ($tempOgg !== null) {
                $uploadPath = $tempOgg;
                $uploadMime = 'audio/ogg';
                $uploadName = 'voice-message.ogg';
            } elseif (!self::isAcceptedAudio($mime)) {
                return self::finish($log, 'failed', 'CONVERT', 'Could not convert the recording to a WhatsApp-compatible format');
            }
        }

        $api = $opts['api'] ?? new WAApi();
        $up = $api->uploadMedia($uploadPath, $uploadMime, $uploadName);
        if (empty($up['success'])) {
            if ($tempOgg !== null) {
                @unlink($tempOgg);
            }
            return self::finish($log, 'failed', 'UPLOAD', $up['error'] ?? 'Upload to WhatsApp failed');
        }
        $filename = $type === 'document' ? (string) ($file['name'] ?? '') : '';
        $r = $api->sendMedia($phone, $type, $up['media_id'], $caption, $filename);
        if (!empty($r['success'])) {
            // only the Meta media id is kept; no copy of the file is stored on this server
            $log['media_url'] = 'meta:' . $up['media_id'];
        }
        if ($tempOgg !== null) {
            @unlink($tempOgg);
        }
        return self::finish($log, $r['success'] ? 'sent' : 'failed', $r['error_code'] ?? null, $r['error'] ?? null, $r['wamid'] ?? null);
    }

    private static function detectMime(array $file) {
        $tmp = (string) ($file['tmp_name'] ?? '');
        if ($tmp !== '' && function_exists('finfo_open')) {
            $fi = finfo_open(FILEINFO_MIME_TYPE);
            $mime = (string) finfo_file($fi, $tmp);
            finfo_close($fi);
            if ($mime !== '' && $mime !== 'application/octet-stream') {
                return $mime;
            }
        }
        // fall back to the browser-supplied type, then the extension
        $byExt = [
            'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp',
            'mp4' => 'video/mp4', '3gp' => 'video/3gpp',
            'mp3' => 'audio/mpeg', 'ogg' => 'audio/ogg', 'oga' => 'audio/ogg', 'opus' => 'audio/ogg',
            'm4a' => 'audio/mp4', 'aac' => 'audio/aac', 'amr' => 'audio/amr',
            'pdf' => 'application/pdf',
        ];
        $ext = strtolower(pathinfo((string) ($file['name'] ?? ''), PATHINFO_EXTENSION));
        if (isset($byExt[$ext])) {
            return $byExt[$ext];
        }
        return (string) ($file['type'] ?? 'application/octet-stream');
    }

    /** Audio formats WhatsApp accepts directly (anything else is transcoded to ogg/opus). */
    private static function isAcceptedAudio($mime) {
        return in_array($mime, ['audio/aac', 'audio/mp4', 'audio/mpeg', 'audio/amr', 'audio/ogg', 'audio/opus'], true);
    }

    /** Transcode an audio file to a mono ogg/opus voice note with ffmpeg. Returns a temp path or null. */
    private static function transcodeToOpus($srcPath) {
        $ffmpeg = WAConfig::get('ffmpeg_path');
        $ffmpeg = $ffmpeg !== '' && $ffmpeg !== null ? $ffmpeg : '/usr/bin/ffmpeg';
        if (!is_file($ffmpeg) || !is_executable($ffmpeg) || !function_exists('proc_open')) {
            return null;
        }
        $dst = tempnam(sys_get_temp_dir(), 'bbwa_ogg_');
        if ($dst === false) {
            return null;
        }
        // ffmpeg needs the output extension to pick a muxer reliably; keep a .ogg sibling
        $dstOgg = $dst . '.ogg';
        $cmd = escapeshellarg($ffmpeg) . ' -hide_banner -loglevel error -y -i ' . escapeshellarg($srcPath)
             . ' -vn -ac 1 -c:a libopus -b:a 32k -application voip -f ogg ' . escapeshellarg($dstOgg);
        $proc = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        if (!is_resource($proc)) {
            @unlink($dst);
            return null;
        }
        stream_get_contents($pipes[1]);
        stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $code = proc_close($proc);
        @unlink($dst);
        if ($code === 0 && is_file($dstOgg) && filesize($dstOgg) > 0) {
            return $dstOgg;
        }
        @unlink($dstOgg);
        return null;
    }

    private static function mediaTypeFor($mime, $filename) {
        $m = strtolower((string) $mime);
        $ext = strtolower(pathinfo((string) $filename, PATHINFO_EXTENSION));
        // a browser voice recording is webm/opus (finfo may call it video/webm) — always treat it as audio
        if (strpos($m, 'webm') !== false || in_array($ext, ['webm', 'weba'], true)) {
            return 'audio';
        }
        if (strpos($m, 'ogg') !== false || in_array($ext, ['ogg', 'oga', 'opus'], true)) {
            return 'audio';
        }
        if (strpos($m, 'image/') === 0) {
            return 'image';
        }
        if (strpos($m, 'audio/') === 0) {
            return 'audio';
        }
        if (strpos($m, 'video/') === 0) {
            return 'video';
        }
        return 'document';
    }

    /** @return string|null when the customer service window closes, or null when it is closed */
    public static function windowExpiry($phone) {
        $last = DB::table('mod_bbwa_inbound')->where('phone_number', (string) $phone)->max('received_at');
        if (!$last) {
            return null;
        }
        $expiry = strtotime($last) + 86400;
        return $expiry > time() ? date('Y-m-d H:i:s', $expiry) : null;
    }

    public static function windowOpen($phone) {
        return self::windowExpiry($phone) !== null;
    }

    private static function baseLog(array $recipient, array $opts) {
        static $schemaChecked = false;
        if (!$schemaChecked) {
            // sends also start from cron and hooks, where the admin page never ran the migrations
            WADatabase::ensureSchema();
            $schemaChecked = true;
        }
        $name = trim((string) ($recipient['name'] ?? trim(($recipient['firstname'] ?? '') . ' ' . ($recipient['lastname'] ?? ''))));
        return [
            'recipient_name' => $name !== '' ? mb_substr(html_entity_decode($name, ENT_QUOTES, 'UTF-8'), 0, 191) : null,
            'campaign_id' => $opts['campaign_id'] ?? null,
            'client_id' => (int) ($recipient['id'] ?? 0),
            'phone_number' => (string) ($recipient['phone'] ?? ''),
            'source' => (string) ($opts['source'] ?? 'campaign'),
            'sandbox' => WAConfig::isSandbox() ? 1 : 0,
            'created_at' => date('Y-m-d H:i:s'),
        ];
    }

    /**
     * The buttons as the recipient receives them. The template holds the label and a URL with a
     * {{1}} placeholder; the built components hold the value that fills it. Stored on the log row
     * so the Conversations panel can draw the same button days later without guessing.
     */
    private static function resolvedButtons($template, array $components) {
        $values = [];
        foreach ($components as $c) {
            if (($c['type'] ?? '') === 'button') {
                $values[(int) ($c['index'] ?? 0)] = implode('', array_map(
                    fn($p) => (string) ($p['text'] ?? ''), (array) ($c['parameters'] ?? [])));
            }
        }
        $out = [];
        foreach ((array) $template->components as $comp) {
            if (strtoupper((string) ($comp['type'] ?? '')) !== 'BUTTONS') {
                continue;
            }
            foreach ((array) ($comp['buttons'] ?? []) as $i => $b) {
                $type = strtoupper((string) ($b['type'] ?? ''));
                $label = (string) ($b['text'] ?? '');
                if ($type === 'URL') {
                    $url = (string) ($b['url'] ?? '');
                    if (isset($values[$i])) {
                        $url = str_replace('{{1}}', $values[$i], $url);
                    }
                    $out[] = ['type' => 'url', 'text' => $label, 'url' => $url];
                } elseif ($type === 'PHONE_NUMBER') {
                    $out[] = ['type' => 'call', 'text' => $label, 'url' => 'tel:' . (string) ($b['phone_number'] ?? '')];
                } else {
                    $out[] = ['type' => 'quick', 'text' => $label, 'url' => ''];
                }
            }
        }
        return $out ? json_encode($out, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : '';
    }

    private static function blockedReason(array $recipient, array $opts) {
        $phone = (string) ($recipient['phone'] ?? '');
        if (strlen($phone) < 7) {
            return ['NUMBER', 'No valid phone number'];
        }
        // a client record carrying our own sending number would have us messaging ourselves while
        // the client hears nothing; the monitor copy itself passes, it has id 0
        if ((int) ($recipient['id'] ?? 0) > 0 && WAPhone::isOurs($phone)) {
            return ['OURNUMBER', 'This is our own WhatsApp number, not a way to reach the client — correct the number on their record'];
        }
        if (WABlacklist::isBlacklisted($phone)) {
            return ['BLACKLIST', 'Number is blacklisted'];
        }
        if (!WAPrefs::allows((int) ($recipient['id'] ?? 0), (string) ($opts['type'] ?? 'general'))) {
            return ['OPTOUT', 'Client disabled this WhatsApp message type'];
        }
        if (WAConfig::get('sends_paused') && ($opts['source'] ?? 'campaign') !== 'conversation') {
            return ['PAUSED', 'Automatic sending is paused - see Settings'];
        }
        if (WAConfig::isSandbox() && !isset(WAConfig::sandboxRecipients()[$phone])) {
            return ['SANDBOX', 'Sandbox is on and this number is not in the sandbox recipients list'];
        }
        return null;
    }

    private static function finish(array $log, $status, $errorCode = null, $error = null, $wamid = null) {
        $now = date('Y-m-d H:i:s');
        $log += ['message_text' => null];
        $log['status'] = $status;
        $log['wamid'] = $wamid;
        $log['error_code'] = $status === 'sent' ? null : ($errorCode !== null ? mb_substr((string) $errorCode, 0, 30) : null);
        $log['error_message'] = $status === 'sent' ? null : $error;
        $log['sent_at'] = $now;
        if ($status === 'failed') {
            $log['failed_at'] = $now;
        }
        $id = DB::table('mod_bbwa_logs')->insertGetId($log);
        return ['outcome' => $status, 'error' => $error, 'error_code' => $errorCode, 'log_id' => $id, 'wamid' => $wamid];
    }
}
