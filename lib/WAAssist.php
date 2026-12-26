<?php
namespace BigbangWA;

/**
 * "Help me write" — rewrites a draft reply with an AI model (OpenAI or Anthropic).
 * The API key is stored encrypted in settings and used only server-side.
 */
class WAAssist {

    const MODES = [
        'improve'  => 'Improve the clarity, flow and tone of this message while keeping its meaning and its original language.',
        'formal'   => 'Rewrite this message in a professional, polite, formal tone, keeping its original language.',
        'friendly' => 'Rewrite this message in a warm, friendly, approachable tone, keeping its original language.',
        'shorten'  => 'Make this message shorter and more concise while keeping its meaning and its original language.',
        'expand'   => 'Expand this short message into a clear, complete reply, keeping its original language.',
        'fix'      => 'Fix only the spelling, grammar and punctuation of this message without changing its meaning or language.',
        'ar'       => 'Translate this message into natural, professional Arabic.',
        'en'       => 'Translate this message into natural, professional English.',
    ];

    public static function isConfigured() {
        return WAConfig::secret('ai_api_key') !== '';
    }

    public static function rewrite($text, $mode) {
        $text = trim((string) $text);
        if ($text === '') {
            return ['success' => false, 'error' => 'Write a draft first'];
        }
        if (mb_strlen($text) > 3000) {
            $text = mb_substr($text, 0, 3000);
        }
        $key = WAConfig::secret('ai_api_key');
        if ($key === '') {
            return ['success' => false, 'error' => 'Add an AI API key in Settings → AI writing assistant first'];
        }
        $provider = WAConfig::get('ai_provider', 'openai');
        $model = trim((string) WAConfig::get('ai_model', ''));
        // guard against a model left set for the other provider (e.g. "gpt-4o-mini" while provider is Anthropic)
        if ($provider === 'anthropic' && ($model === '' || stripos($model, 'gpt') === 0)) {
            $model = 'claude-haiku-5-5';
        } elseif ($provider === 'openai' && ($model === '' || stripos($model, 'claude') === 0)) {
            $model = 'gpt-4o-mini';
        }
        $instruction = self::MODES[$mode] ?? self::MODES['improve'];
        $system = 'You are a writing assistant for a business support agent replying to customers on WhatsApp. '
                . 'Rewrite the user\'s draft exactly as instructed. Reply with ONLY the rewritten message — no quotes, '
                . 'no notes, no preamble, no markdown. Keep it natural for WhatsApp and preserve any {placeholders} verbatim.';
        $prompt = $instruction . "\n\nDraft:\n" . $text;

        return $provider === 'anthropic'
            ? self::anthropic($key, $model, $system, $prompt)
            : self::openai($key, $model, $system, $prompt);
    }

    private static function openai($key, $model, $system, $prompt) {
        $body = [
            'model' => $model ?: 'gpt-4o-mini',
            'messages' => [['role' => 'system', 'content' => $system], ['role' => 'user', 'content' => $prompt]],
            'temperature' => 0.5,
            'max_tokens' => 900,
        ];
        [$data, $err] = self::post('https://api.openai.com/v1/chat/completions', ['Authorization: Bearer ' . $key, 'Content-Type: application/json'], $body);
        if ($err) {
            return ['success' => false, 'error' => $err];
        }
        if (isset($data['error'])) {
            return ['success' => false, 'error' => (string) ($data['error']['message'] ?? 'OpenAI error')];
        }
        $out = trim((string) ($data['choices'][0]['message']['content'] ?? ''));
        return $out !== '' ? ['success' => true, 'text' => $out] : ['success' => false, 'error' => 'The model returned an empty response'];
    }

    private static function anthropic($key, $model, $system, $prompt) {
        $body = [
            'model' => $model ?: 'claude-haiku-5-5',
            'max_tokens' => 900,
            'system' => $system,
            'messages' => [['role' => 'user', 'content' => $prompt]],
        ];
        [$data, $err] = self::post('https://api.anthropic.com/v1/messages', ['x-api-key: ' . $key, 'anthropic-version: 2023-06-01', 'Content-Type: application/json'], $body);
        if ($err) {
            return ['success' => false, 'error' => $err];
        }
        if (isset($data['error'])) {
            return ['success' => false, 'error' => (string) ($data['error']['message'] ?? 'Anthropic error')];
        }
        $out = self::anthropicText($data);
        return $out !== '' ? ['success' => true, 'text' => $out] : ['success' => false, 'error' => 'The model returned an empty response'];
    }

    /**
     * The visible text of an Anthropic response. Newer models (e.g. claude-haiku-5-5) may return an
     * extended-"thinking" block as content[0] with the answer in a later block, so read every block
     * of type "text" rather than content[0] blindly.
     */
    private static function anthropicText($data) {
        $out = '';
        foreach ((array) ($data['content'] ?? []) as $block) {
            if (($block['type'] ?? '') === 'text') {
                $out .= (string) ($block['text'] ?? '');
            }
        }
        return trim($out);
    }

    private static function post($url, array $headers, array $body) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST => true,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT => 45,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_POSTFIELDS => json_encode($body, JSON_UNESCAPED_UNICODE),
        ]);
        $raw = curl_exec($ch);
        $errno = curl_errno($ch);
        $e = curl_error($ch);
        $http = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        if ($errno) {
            return [null, 'Network error: ' . $e];
        }
        $data = json_decode((string) $raw, true);
        if (!is_array($data)) {
            return [null, 'Unexpected response from the AI service (HTTP ' . $http . ')'];
        }
        return [$data, null];
    }

    /**
     * A general chat completion, used by the auto-reply agent. $messages is a list of
     * ['role' => 'user'|'assistant', 'content' => '...']; $system is the system prompt.
     * Routes to the same provider, model and key as the writing assistant.
     * @return array ['success' => bool, 'text' => string] or ['success' => false, 'error' => string]
     */
    public static function complete($system, array $messages, $maxTokens = 700) {
        $key = WAConfig::secret('ai_api_key');
        if ($key === '') {
            return ['success' => false, 'error' => 'No AI API key configured'];
        }
        $provider = WAConfig::get('ai_provider', 'openai');
        $model = trim((string) WAConfig::get('ai_model', ''));
        if ($provider === 'anthropic' && ($model === '' || stripos($model, 'gpt') === 0)) {
            $model = 'claude-haiku-5-5';
        } elseif ($provider === 'openai' && ($model === '' || stripos($model, 'claude') === 0)) {
            $model = 'gpt-4o-mini';
        }
        return $provider === 'anthropic'
            ? self::anthropicChat($key, $model, $system, $messages, (int) $maxTokens)
            : self::openaiChat($key, $model, $system, $messages, (int) $maxTokens);
    }

    private static function anthropicChat($key, $model, $system, array $messages, $maxTokens) {
        $body = [
            'model' => $model ?: 'claude-haiku-5-5',
            'max_tokens' => $maxTokens,
            'system' => $system,
            'messages' => array_values($messages),
        ];
        [$data, $err] = self::post('https://api.anthropic.com/v1/messages', ['x-api-key: ' . $key, 'anthropic-version: 2023-06-01', 'Content-Type: application/json'], $body);
        if ($err) {
            return ['success' => false, 'error' => $err];
        }
        if (isset($data['error'])) {
            return ['success' => false, 'error' => (string) ($data['error']['message'] ?? 'Anthropic error')];
        }
        $out = self::anthropicText($data);
        return $out !== '' ? ['success' => true, 'text' => $out] : ['success' => false, 'error' => 'The model returned an empty response'];
    }

    private static function openaiChat($key, $model, $system, array $messages, $maxTokens) {
        $msgs = array_merge([['role' => 'system', 'content' => $system]], array_values($messages));
        $body = [
            'model' => $model ?: 'gpt-4o-mini',
            'messages' => $msgs,
            'temperature' => 0.4,
            'max_tokens' => $maxTokens,
        ];
        [$data, $err] = self::post('https://api.openai.com/v1/chat/completions', ['Authorization: Bearer ' . $key, 'Content-Type: application/json'], $body);
        if ($err) {
            return ['success' => false, 'error' => $err];
        }
        if (isset($data['error'])) {
            return ['success' => false, 'error' => (string) ($data['error']['message'] ?? 'OpenAI error')];
        }
        $out = trim((string) ($data['choices'][0]['message']['content'] ?? ''));
        return $out !== '' ? ['success' => true, 'text' => $out] : ['success' => false, 'error' => 'The model returned an empty response'];
    }
}
