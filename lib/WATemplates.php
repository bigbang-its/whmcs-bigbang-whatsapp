<?php
namespace BigbangWA;

use WHMCS\Database\Capsule as DB;

class WATemplates {

    const PLACEHOLDERS = ['{firstname}', '{lastname}', '{name}', '{company}', '{email}'];

    /** Pulls every template of the active WABA from Meta and replaces the local cache for that WABA. */
    public static function sync() {
        // emoji (4-byte) in template bodies need a utf8mb4 connection on write, else they store as "????"
        WADatabase::useUtf8mb4();
        $profile = WAConfig::profile();
        $r = (new WAApi($profile))->fetchTemplates();
        if (!$r['success']) {
            return $r;
        }
        $now = date('Y-m-d H:i:s');
        $seen = [];
        foreach ($r['templates'] as $t) {
            $name = (string) ($t['name'] ?? '');
            $language = (string) ($t['language'] ?? '');
            if ($name === '' || $language === '') {
                continue;
            }
            DB::table('mod_bbwa_templates')->updateOrInsert(
                ['waba_id' => $profile['waba_id'], 'name' => $name, 'language' => $language],
                [
                    'meta_id' => (string) ($t['id'] ?? ''),
                    'category' => (string) ($t['category'] ?? ''),
                    'status' => (string) ($t['status'] ?? ''),
                    'parameter_format' => (string) ($t['parameter_format'] ?? 'POSITIONAL'),
                    'quality' => (string) ($t['quality_score']['score'] ?? ''),
                    'rejected_reason' => mb_substr((string) ($t['rejected_reason'] ?? ''), 0, 191),
                    'components_json' => json_encode($t['components'] ?? [], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                    'synced_at' => $now,
                ]
            );
            $seen[] = $name . '|' . $language;
        }
        // templates deleted on Meta's side disappear from the cache too
        foreach (DB::table('mod_bbwa_templates')->where('waba_id', $profile['waba_id'])->get(['id', 'name', 'language']) as $row) {
            if (!in_array($row->name . '|' . $row->language, $seen, true)) {
                DB::table('mod_bbwa_templates')->where('id', $row->id)->delete();
            }
        }
        WAConfig::set('templates_synced_at', $now);
        return ['success' => true, 'count' => count($seen)];
    }

    public static function all($onlyApproved = false) {
        $q = DB::table('mod_bbwa_templates')->where('waba_id', WAConfig::profile()['waba_id'])->orderBy('name')->orderBy('language');
        if ($onlyApproved) {
            $q->where('status', 'APPROVED');
        }
        return array_map([self::class, 'hydrate'], $q->get()->all());
    }

    public static function find($name, $language) {
        $row = DB::table('mod_bbwa_templates')->where('waba_id', WAConfig::profile()['waba_id'])->where('name', $name)->where('language', $language)->first();
        return $row ? self::hydrate($row) : null;
    }

    /** "name|language" is how a template is referenced in forms and settings. */
    public static function findByKey($key) {
        [$name, $language] = array_pad(explode('|', (string) $key, 2), 2, '');
        return $name !== '' ? self::find($name, $language) : null;
    }

    /**
     * When a template exists in several languages, pick the version that fits the client's portal language
     * (Arabic clients get ar*, everyone else en*), falling back to the chosen one.
     */
    public static function forClientLanguage($template, $clientLanguage) {
        $wantArabic = strtolower((string) $clientLanguage) === 'arabic';
        $isArabic = stripos($template->language, 'ar') === 0;
        if ($wantArabic === $isArabic) {
            return $template;
        }
        $rows = DB::table('mod_bbwa_templates')->where('waba_id', $template->waba_id)->where('name', $template->name)->where('status', 'APPROVED')
            ->where('language', 'like', $wantArabic ? 'ar%' : 'en%')->orderBy('language')->first();
        return $rows ? self::hydrate($rows) : $template;
    }

    private static function hydrate($row) {
        $row->components = json_decode($row->components_json ?: '[]', true) ?: [];
        $row->key = $row->name . '|' . $row->language;
        $row->slots = self::slots($row);
        return $row;
    }

    /**
     * The values a sender has to supply for a template:
     * header => ['format', 'vars'], body => ['vars'], buttons => [['index', 'sub_type', 'label', 'vars']]
     */
    public static function slots($template) {
        $slots = ['header' => ['format' => null, 'vars' => [], 'text' => ''], 'body' => ['vars' => [], 'text' => ''], 'footer' => '', 'buttons' => []];
        foreach ($template->components as $c) {
            $type = strtoupper((string) ($c['type'] ?? ''));
            if ($type === 'HEADER') {
                $slots['header']['format'] = strtoupper((string) ($c['format'] ?? 'TEXT'));
                $slots['header']['text'] = (string) ($c['text'] ?? '');
                $slots['header']['vars'] = self::varsIn($slots['header']['text']);
            } elseif ($type === 'BODY') {
                $slots['body']['text'] = (string) ($c['text'] ?? '');
                $slots['body']['vars'] = self::varsIn($slots['body']['text']);
                if (!$slots['body']['vars'] && strtoupper((string) $template->category) === 'AUTHENTICATION') {
                    $slots['body']['vars'] = ['1'];
                }
            } elseif ($type === 'FOOTER') {
                $slots['footer'] = (string) ($c['text'] ?? '');
            } elseif ($type === 'BUTTONS') {
                foreach (($c['buttons'] ?? []) as $i => $b) {
                    $btype = strtoupper((string) ($b['type'] ?? ''));
                    if ($btype === 'URL' && ($vars = self::varsIn((string) ($b['url'] ?? '')))) {
                        $slots['buttons'][] = ['index' => $i, 'sub_type' => 'url', 'label' => (string) ($b['text'] ?? 'URL'), 'hint' => (string) $b['url'], 'vars' => $vars];
                    } elseif ($btype === 'OTP') {
                        $slots['buttons'][] = ['index' => $i, 'sub_type' => 'url', 'label' => (string) ($b['text'] ?? 'Copy code'), 'hint' => 'same code as the body', 'vars' => ['1']];
                    } elseif ($btype === 'COPY_CODE') {
                        $slots['buttons'][] = ['index' => $i, 'sub_type' => 'copy_code', 'label' => (string) ($b['text'] ?? 'Copy code'), 'hint' => 'coupon code', 'vars' => ['1']];
                    }
                }
            }
        }
        return $slots;
    }

    private static function varsIn($text) {
        preg_match_all('/\{\{\s*([A-Za-z0-9_]+)\s*\}\}/', (string) $text, $m);
        return array_values(array_unique($m[1]));
    }

    public static function needsInput($template) {
        $s = $template->slots;
        return $s['header']['vars'] || in_array($s['header']['format'], ['IMAGE', 'VIDEO', 'DOCUMENT'], true) || $s['body']['vars'] || $s['buttons'];
    }

    /** Replaces {firstname}, {name|fallback} … in one variable value and makes it acceptable to Meta. */
    public static function renderValueMultiline($value, array $context) {
        return preg_replace_callback('/\{([a-z_]+)(?:\|([^}]*))?\}/i', function ($m) use ($context) {
            $key = strtolower($m[1]);
            if (!array_key_exists($key, $context)) {
                return $m[0];
            }
            $resolved = trim((string) $context[$key]);
            return $resolved !== '' ? $resolved : (string) ($m[2] ?? '');
        }, (string) $value);
    }

    public static function renderValue($value, array $context) {
        $value = self::renderValueMultiline($value, $context);
        // Meta rejects new lines, tabs and runs of more than four spaces inside a parameter
        $value = preg_replace('/[\r\n\t]+/', ' ', $value);
        $value = preg_replace('/ {4,}/', '   ', $value);
        return trim($value);
    }

    public static function contextFor(array $client, array $extra = []) {
        $first = (string) ($client['firstname'] ?? '');
        $last = (string) ($client['lastname'] ?? '');
        // tblclients holds names HTML-encoded (AL &amp; CO); WhatsApp must receive the plain text
        return array_map(fn($v) => html_entity_decode((string) $v, ENT_QUOTES, 'UTF-8'), [
            'firstname' => $first,
            'lastname' => $last,
            'name' => trim((string) ($client['name'] ?? ($first . ' ' . $last))),
            'company' => (string) ($client['company'] ?? $client['companyname'] ?? ''),
            'email' => (string) ($client['email'] ?? ''),
            // the one fact that is the same for every recipient; the per-client ones come in $extra,
            // which must keep winning here because the reminders pass the exact item they are about
            'portal_login' => WAFacts::loginUrl(),
        ] + $extra);
    }

    /**
     * @param array $params ['header' => [var => value], 'header_media' => url, 'body' => [var => value], 'buttons' => [index => value]]
     * @return array ['success', 'components', 'preview'] or ['success' => false, 'error']
     */
    public static function build($template, array $params, array $context) {
        $slots = $template->slots;
        $named = strtoupper((string) $template->parameter_format) === 'NAMED';
        $components = [];
        $missing = [];

        $textParams = function (array $vars, array $given, $where) use ($context, $named, &$missing) {
            $out = [];
            $resolved = [];
            foreach ($vars as $var) {
                $value = self::renderValue($given[$var] ?? '', $context);
                if ($value === '') {
                    $missing[] = $where . ' {{' . $var . '}}';
                }
                $resolved[$var] = $value;
                $p = ['type' => 'text', 'text' => $value];
                if ($named && !ctype_digit((string) $var)) {
                    $p['parameter_name'] = $var;
                }
                $out[] = $p;
            }
            return [$out, $resolved];
        };

        $headerResolved = [];
        $format = $slots['header']['format'];
        if (in_array($format, ['IMAGE', 'VIDEO', 'DOCUMENT'], true)) {
            $link = trim((string) ($params['header_media'] ?? ''));
            if (!preg_match('#^https://#i', $link)) {
                $missing[] = 'header ' . strtolower($format) . ' link (https)';
            }
            $kind = strtolower($format);
            $components[] = ['type' => 'header', 'parameters' => [['type' => $kind, $kind => ['link' => $link]]]];
        } elseif ($slots['header']['vars']) {
            [$p, $headerResolved] = $textParams($slots['header']['vars'], (array) ($params['header'] ?? []), 'header');
            $components[] = ['type' => 'header', 'parameters' => $p];
        }

        $bodyResolved = [];
        if ($slots['body']['vars']) {
            [$p, $bodyResolved] = $textParams($slots['body']['vars'], (array) ($params['body'] ?? []), 'body');
            $components[] = ['type' => 'body', 'parameters' => $p];
        }

        foreach ($slots['buttons'] as $b) {
            $value = self::renderValue(((array) ($params['buttons'] ?? []))[$b['index']] ?? '', $context);
            if ($value === '') {
                $missing[] = 'button "' . $b['label'] . '"';
            }
            $components[] = [
                'type' => 'button',
                'sub_type' => $b['sub_type'],
                'index' => (string) $b['index'],
                'parameters' => [$b['sub_type'] === 'copy_code' ? ['type' => 'coupon_code', 'coupon_code' => $value] : ['type' => 'text', 'text' => $value]],
            ];
        }

        if ($missing) {
            return ['success' => false, 'error_code' => 'EMPTY_VARIABLE', 'error' => 'No value for ' . implode(', ', $missing)];
        }

        $fill = function ($text, array $resolved) {
            return preg_replace_callback('/\{\{\s*([A-Za-z0-9_]+)\s*\}\}/', fn($m) => $resolved[$m[1]] ?? $m[0], $text);
        };
        $preview = trim(
            ($slots['header']['text'] !== '' ? $fill($slots['header']['text'], $headerResolved) . "\n" : '')
            . $fill($slots['body']['text'], $bodyResolved)
            . ($slots['footer'] !== '' ? "\n" . $slots['footer'] : '')
        );

        return ['success' => true, 'components' => $components, 'preview' => $preview];
    }

    /** Reads the variable inputs of a form: {prefix}_header[var], {prefix}_body[var], {prefix}_buttons[i], {prefix}_header_media */
    public static function paramsFromPost(array $src, $prefix = 'tpl') {
        $clean = function ($values) {
            $out = [];
            foreach ((array) $values as $k => $v) {
                $out[(string) $k] = trim(\bbwa_raw($v));
            }
            return $out;
        };
        return [
            'header' => $clean($src[$prefix . '_header'] ?? []),
            'header_media' => trim(\bbwa_raw($src[$prefix . '_header_media'] ?? '')),
            'body' => $clean($src[$prefix . '_body'] ?? []),
            'buttons' => $clean($src[$prefix . '_buttons'] ?? []),
        ];
    }

    /** Compact description of every approved template for the variable-form script. */
    public static function catalogForJs(array $templates) {
        $out = [];
        foreach ($templates as $t) {
            $out[$t->key] = [
                'name' => $t->name,
                'language' => $t->language,
                'category' => $t->category,
                'header' => ['format' => $t->slots['header']['format'], 'text' => $t->slots['header']['text'], 'vars' => $t->slots['header']['vars']],
                'body' => ['text' => $t->slots['body']['text'], 'vars' => $t->slots['body']['vars']],
                'footer' => $t->slots['footer'],
                'buttons' => $t->slots['buttons'],
            ];
        }
        return $out;
    }
}
