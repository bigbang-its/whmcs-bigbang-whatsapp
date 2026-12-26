<?php
namespace BigbangWA;

/**
 * Thin client for the WhatsApp Business Platform (Cloud API) on the Meta Graph API.
 */
class WAApi {

    private $token;
    private $phoneNumberId;
    private $wabaId;
    private $version;
    private $sandbox;

    public function __construct(?array $profile = null) {
        $profile = $profile ?: WAConfig::profile();
        $this->sandbox = !empty($profile['sandbox']) || WAConfig::isSandbox();
        $this->token = (string) ($profile['access_token'] ?? '');
        $this->phoneNumberId = (string) ($profile['phone_number_id'] ?? '');
        $this->wabaId = (string) ($profile['waba_id'] ?? '');
        $this->version = preg_match('/^v\d+\.\d+$/', (string) ($profile['api_version'] ?? '')) ? $profile['api_version'] : WAConfig::DEFAULT_API_VERSION;
    }

    public function testConnection() {
        if ($this->token === '' || $this->phoneNumberId === '') {
            return ['success' => false, 'error' => 'Phone Number ID and access token are required'];
        }
        $r = $this->request('GET', $this->phoneNumberId, ['fields' => 'display_phone_number,verified_name,quality_rating,code_verification_status,name_status,platform_type,throughput,status']);
        if (!$r['success'] && strpos((string) ($r['error_code'] ?? ''), '100') === 0) {
            // an optional field is not exposed for this number/version — ask for the essentials only
            $r = $this->request('GET', $this->phoneNumberId, ['fields' => 'display_phone_number,verified_name,quality_rating']);
        }
        if (!$r['success']) {
            return $r;
        }
        $d = $r['data'];
        // remember our own number: a client record carrying it would have us messaging ourselves,
        // and WAPhone warns about that on sight rather than finding out at send time
        if (!empty($d['display_phone_number'])) {
            // kept per profile: a sandbox connection test must not overwrite the production
            // sender and leave the guard refusing live numbers, or the other way round
            WAConfig::set($this->sandbox ? 'sandbox_own_display_number' : 'own_display_number',
                (string) $d['display_phone_number']);
        }
        return [
            'success' => true,
            'display_phone_number' => $d['display_phone_number'] ?? '',
            'verified_name' => $d['verified_name'] ?? '',
            'quality_rating' => $d['quality_rating'] ?? 'UNKNOWN',
            'name_status' => $d['name_status'] ?? '',
            'code_verification_status' => $d['code_verification_status'] ?? '',
            'platform_type' => $d['platform_type'] ?? '',
            'throughput' => $d['throughput']['level'] ?? '',
            'status' => $d['status'] ?? '',
            'registered' => (($d['status'] ?? '') === '' ? null : (($d['status'] ?? '') === 'CONNECTED' && ($d['platform_type'] ?? '') === 'CLOUD_API')),
        ];
    }

    /** @return array ['success', 'templates' => [...]] — follows Graph paging to the end */
    public function fetchTemplates() {
        if ($this->token === '' || $this->wabaId === '') {
            return ['success' => false, 'error' => 'WABA ID and access token are required'];
        }
        $templates = [];
        $path = $this->wabaId . '/message_templates';
        $query = ['fields' => 'id,name,language,category,status,components,parameter_format,quality_score,rejected_reason', 'limit' => 100];
        for ($page = 0; $page < 50; $page++) {
            $r = $this->request('GET', $path, $query);
            if (!$r['success']) {
                return $r;
            }
            foreach (($r['data']['data'] ?? []) as $t) {
                $templates[] = $t;
            }
            $after = $r['data']['paging']['cursors']['after'] ?? null;
            if (empty($r['data']['paging']['next']) || !$after) {
                break;
            }
            $query['after'] = $after;
        }
        return ['success' => true, 'templates' => $templates];
    }

    public function sendTemplate($to, $name, $language, array $components = []) {
        $template = ['name' => $name, 'language' => ['code' => $language]];
        if ($components) {
            $template['components'] = $components;
        }
        return $this->sendMessage(['to' => (string) $to, 'type' => 'template', 'template' => $template]);
    }

    public function sendText($to, $body) {
        return $this->sendMessage(['to' => (string) $to, 'type' => 'text', 'text' => ['preview_url' => true, 'body' => (string) $body]]);
    }

    /** Uploads a local file to the sending number's media store and returns its media id. */
    public function uploadMedia($tmpPath, $mime, $filename = '') {
        if ($this->token === '' || $this->phoneNumberId === '') {
            return ['success' => false, 'error' => 'WhatsApp credentials are not configured'];
        }
        if (!is_file($tmpPath)) {
            return ['success' => false, 'error' => 'File not found'];
        }
        $cf = new \CURLFile($tmpPath, $mime ?: 'application/octet-stream', $filename !== '' ? $filename : basename($tmpPath));
        $ch = curl_init('https://graph.facebook.com/' . $this->version . '/' . $this->phoneNumberId . '/media');
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST => true,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT => 180,
            CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $this->token],
            CURLOPT_POSTFIELDS => ['messaging_product' => 'whatsapp', 'type' => $mime, 'file' => $cf],
        ]);
        $raw = curl_exec($ch);
        $http = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $cerr = curl_error($ch);
        curl_close($ch);
        $data = json_decode((string) $raw, true);
        if (!is_array($data)) {
            return ['success' => false, 'error' => 'Unexpected response from Meta (HTTP ' . $http . ') ' . $cerr];
        }
        if (isset($data['error'])) {
            return ['success' => false, 'error' => (string) ($data['error']['message'] ?? 'Upload failed')];
        }
        if (empty($data['id'])) {
            return ['success' => false, 'error' => 'Meta returned no media id'];
        }
        return ['success' => true, 'media_id' => (string) $data['id']];
    }

    /**
     * Downloads one media item by its Meta id. The token only ever travels to Meta's own hosts.
     * @return array ['success', 'mime', 'bytes'] or ['success' => false, 'error']
     */
    public function downloadMedia($mediaId) {
        $mediaId = preg_replace('/[^0-9A-Za-z_-]/', '', (string) $mediaId);
        if ($mediaId === '' || $this->token === '') {
            return ['success' => false, 'error' => 'Media unavailable'];
        }
        $meta = $this->request('GET', $mediaId);
        $url = (string) ($meta['data']['url'] ?? '');
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));
        if (strpos($url, 'https://') !== 0 || !preg_match('/(^|\.)(facebook\.com|fbsbx\.com|fbcdn\.net|whatsapp\.net)$/', $host)) {
            return ['success' => false, 'error' => 'Media unavailable'];
        }
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT => 120,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_USERAGENT => 'bigbang-whatsapp',
            CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $this->token],
        ]);
        $bytes = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        if ($code !== 200 || !is_string($bytes) || $bytes === '') {
            return ['success' => false, 'error' => 'Media download failed'];
        }
        return ['success' => true, 'mime' => (string) ($meta['data']['mime_type'] ?? ''), 'bytes' => $bytes];
    }

    /** Sends an already-uploaded media item by id. $type: image|audio|video|document. */
    public function sendMedia($to, $type, $mediaId, $caption = '', $filename = '') {
        $obj = ['id' => (string) $mediaId];
        if (in_array($type, ['image', 'video', 'document'], true) && $caption !== '') {
            $obj['caption'] = (string) $caption;
        }
        if ($type === 'document' && $filename !== '') {
            $obj['filename'] = (string) $filename;
        }
        return $this->sendMessage(['to' => (string) $to, 'type' => $type, $type => $obj]);
    }

    private function sendMessage(array $payload) {
        if ($this->token === '' || $this->phoneNumberId === '') {
            return ['success' => false, 'error_code' => 'CONFIG', 'error' => 'WhatsApp credentials are not configured'];
        }
        $payload = ['messaging_product' => 'whatsapp', 'recipient_type' => 'individual'] + $payload;
        $r = $this->request('POST', $this->phoneNumberId . '/messages', [], $payload);
        if (!$r['success']) {
            return $r;
        }
        $wamid = $r['data']['messages'][0]['id'] ?? null;
        if (!$wamid) {
            return ['success' => false, 'error_code' => 'NOID', 'error' => 'Meta accepted the request but returned no message id'];
        }
        return ['success' => true, 'wamid' => $wamid, 'wa_id' => $r['data']['contacts'][0]['wa_id'] ?? null];
    }

    private function request($method, $path, array $query = [], ?array $body = null) {
        $url = 'https://graph.facebook.com/' . $this->version . '/' . ltrim($path, '/');
        if ($query) {
            $url .= '?' . http_build_query($query);
        }
        $ch = curl_init($url);
        $headers = ['Authorization: Bearer ' . $this->token, 'Accept: application/json'];
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT => 30,
            CURLOPT_CUSTOMREQUEST => $method,
        ]);
        if ($body !== null) {
            $headers[] = 'Content-Type: application/json';
            curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        }
        curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
        $raw = curl_exec($ch);
        $errno = curl_errno($ch);
        $error = curl_error($ch);
        $http = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($errno) {
            return ['success' => false, 'error_code' => 'CURL' . $errno, 'error' => 'Network error: ' . $error];
        }
        $data = json_decode((string) $raw, true);
        if (!is_array($data)) {
            return ['success' => false, 'error_code' => 'HTTP' . $http, 'error' => 'Unexpected response from Meta (HTTP ' . $http . ')'];
        }
        if (isset($data['error'])) {
            $e = $data['error'];
            $message = (string) ($e['message'] ?? 'Unknown Graph API error');
            $details = (string) ($e['error_data']['details'] ?? '');
            return [
                'success' => false,
                'error_code' => (string) ($e['code'] ?? $http) . (isset($e['error_subcode']) ? '/' . $e['error_subcode'] : ''),
                'error' => $details !== '' && stripos($message, $details) === false ? $message . ' — ' . $details : $message,
                'http' => $http,
            ];
        }
        return ['success' => true, 'data' => $data, 'http' => $http];
    }
}
