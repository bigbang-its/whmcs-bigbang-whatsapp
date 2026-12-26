<?php
use BigbangWA\WAConfig;
use BigbangWA\WAScheduler;
use BigbangWA\WATemplates;

function bbwa_settings_page($vars) {
    $html = '';

    if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['save_settings'])) {
        check_token('WHMCS.admin.default');
        $errors = [];
        $ids = [];
        // the admin theme turns any input whose name contains "phone" into an international phone widget
        foreach (['waba_id' => 'waba_id', 'phone_number_id' => 'pn_id', 'sandbox_waba_id' => 'sandbox_waba_id', 'sandbox_phone_number_id' => 'sandbox_pn_id'] as $key => $field) {
            $ids[$key] = trim((string) ($_POST[$field] ?? ''));
            if ($ids[$key] !== '' && !ctype_digit($ids[$key])) {
                $errors[] = str_replace('_', ' ', $key) . ' must contain digits only';
            }
        }
        $version = trim((string) ($_POST['api_version'] ?? ''));
        if ($version !== '' && !preg_match('/^v\d+\.\d+$/', $version)) {
            $errors[] = 'Graph API version looks like v25.0';
        }
        $sandbox = isset($_POST['sandbox']);
        if ($sandbox && ($ids['sandbox_phone_number_id'] === '' || $ids['sandbox_waba_id'] === '')) {
            $errors[] = 'Sandbox needs its own WABA ID and Phone Number ID (Meta App → WhatsApp → API Setup)';
        }

        if ($errors) {
            $html .= '<div class="alert alert-danger">' . implode('<br>', array_map('bbwa_h', $errors)) . '</div>';
        } else {
            foreach ($ids as $key => $value) {
                WAConfig::set($key, $value);
            }
            WAConfig::set('app_id', preg_replace('/\D/', '', (string) ($_POST['app_id'] ?? '')));
            WAConfig::set('company_numbers', trim((string) preg_replace('/[^\d\s,;+]/', '', (string) ($_POST['company_numbers'] ?? ''))));
            WAConfig::set('marketing_default', isset($_POST['marketing_default']) ? 'on' : 'off');
            WAConfig::set('invoice_language', ($_POST['invoice_language'] ?? '') === 'english' ? 'english' : '');
            WAConfig::set('agent_use_kb', isset($_POST['agent_use_kb']) ? 'on' : 'off');
            if (isset($_POST['resume_sending'])) {
                WAConfig::set('sends_paused', '');
            }
            WAConfig::set('api_version', $version ?: WAConfig::DEFAULT_API_VERSION);
            WAConfig::set('default_country_code', preg_replace('/\D/', '', (string) ($_POST['default_country_code'] ?? '')));
            WAConfig::set('sandbox', $sandbox ? 'on' : 'off');
            WAConfig::set('sandbox_recipients', implode("\n", array_keys(bbwa_clean_recipients($_POST['sandbox_recipients'] ?? ''))));
            WAConfig::set('stop_keyword', isset($_POST['stop_keyword']) ? 'on' : 'off');
            foreach (WAConfig::SECRET_KEYS as $key) {
                if (!empty($_POST['clear_' . $key])) {
                    WAConfig::setSecret($key, '');
                } elseif (trim((string) ($_POST[$key] ?? '')) !== '') {
                    WAConfig::setSecret($key, trim(bbwa_raw($_POST[$key])));
                }
            }
            foreach (array_keys(WAScheduler::AUTOMATIONS) as $auto) {
                $templateKey = (string) ($_POST['auto_' . $auto . '_template'] ?? '');
                WAConfig::set('auto_' . $auto, isset($_POST['auto_' . $auto]) && $templateKey !== '' ? 'on' : 'off');
                WAConfig::set('auto_' . $auto . '_template', $templateKey);
                WAConfig::set('auto_' . $auto . '_params', json_encode(WATemplates::paramsFromPost($_POST, 'auto_' . $auto), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
            }
            WAConfig::set('monitor_copy_number', preg_replace('/\D/', '', (string) ($_POST['monitor_copy_number'] ?? '')));
            WAConfig::set('ai_provider', in_array($_POST['ai_provider'] ?? '', ['openai', 'anthropic'], true) ? $_POST['ai_provider'] : 'openai');
            WAConfig::set('ai_model', trim((string) ($_POST['ai_model'] ?? '')));
            WAConfig::set('agent_enabled', isset($_POST['agent_enabled']) ? 'on' : 'off');
            WAConfig::set('agent_use_whmcs', isset($_POST['agent_use_whmcs']) ? 'on' : 'off');
            WAConfig::set('agent_name', trim((string) ($_POST['agent_name'] ?? '')));
            WAConfig::set('agent_knowledge', trim((string) bbwa_raw($_POST['agent_knowledge'] ?? '')));
            $allowNums = [];
            foreach (preg_split('/[\s,;]+/', (string) ($_POST['agent_allow'] ?? '')) as $raw) {
                $d = preg_replace('/\D/', '', $raw);
                if ($d !== '') { $allowNums[$d] = true; }
            }
            WAConfig::set('agent_allow', implode("\n", array_keys($allowNums)));
            $html .= bbwa_alert(true, 'Settings saved');
        }
    }

    $c = WAConfig::all(true);
    $v = function ($key, $default = '') use ($c) { return bbwa_h($_POST[$key] ?? ($c[$key] ?? $default)); };
    $checked = function ($cond) { return $cond ? ' checked' : ''; };
    $secret = function ($key, $label, $help) {
        $has = WAConfig::hasSecret($key);
        return '<div class="form-group"><label class="col-sm-3 control-label">' . $label . '</label><div class="col-sm-6">'
             . '<input type="password" name="' . $key . '" id="bbwa-' . $key . '" class="form-control" autocomplete="new-password" placeholder="' . ($has ? '•••••••• stored — leave blank to keep' : 'not set') . '">'
             . '<p class="help-block">' . $help . '</p></div><div class="col-sm-3">'
             . ($has ? '<label class="checkbox-inline text-danger"><input type="checkbox" name="clear_' . $key . '" value="1"> remove stored value</label>' : '') . '</div></div>';
    };
    $text = function ($key, $label, $help, $default = '') use ($c) {
        $field = str_replace('phone_number_id', 'pn_id', $key);
        return '<div class="form-group"><label class="col-sm-3 control-label">' . $label . '</label><div class="col-sm-6">'
             . '<input type="text" name="' . $field . '" class="form-control" value="' . bbwa_h($_POST[$field] ?? ($c[$key] ?? $default)) . '" autocomplete="off"><p class="help-block">' . $help . '</p></div></div>';
    };

    $html .= '<form method="post" class="form-horizontal" id="bbwa-settings-form">' . generate_token('WHMCS.admin.default');

    $html .= '<div class="panel panel-primary"><div class="panel-heading">Meta WhatsApp Business Platform — production</div><div class="panel-body">'
          . $text('waba_id', 'WABA ID', 'WhatsApp Business Account ID — WhatsApp Manager → Account tools → Phone numbers, or Meta App → WhatsApp → API Setup')
          . $text('phone_number_id', 'Phone Number ID', 'The ID of the sending number (not the phone number itself)')
          . $secret('access_token', 'Access token', 'Permanent System User token with <code>whatsapp_business_messaging</code> and <code>whatsapp_business_management</code>. Stored encrypted.')
          . $text('app_id', 'App ID', 'Meta App → Settings → Basic. Needed only to create templates with an image, video or document header.')
          . $text('api_version', 'Graph API version', 'Meta retires versions about two years after release', WAConfig::DEFAULT_API_VERSION)
          . '<div class="form-group"><label class="col-sm-3 control-label">Default country code</label><div class="col-sm-2"><input type="text" name="default_country_code" class="form-control" value="' . bbwa_h($_POST['default_country_code'] ?? WAConfig::defaultCountryCode()) . '"></div>'
          . '<div class="col-sm-7"><p class="form-control-static text-muted">Prepended to local numbers without a country code</p></div></div>'
          . '</div></div>';

    $html .= '<div class="panel panel-warning"><div class="panel-heading">Sandbox (Meta test number)</div><div class="panel-body">'
          . '<div class="form-group"><div class="col-sm-offset-3 col-sm-9"><div class="checkbox"><label><input type="checkbox" name="sandbox"' . $checked(($c['sandbox'] ?? 'off') === 'on') . '> <strong>Sandbox on</strong> — use the IDs below and send only to the recipients listed here</label></div></div></div>'
          . $text('sandbox_waba_id', 'Sandbox WABA ID', 'The "WhatsApp Business Account ID" shown under the test number in API Setup')
          . $text('sandbox_phone_number_id', 'Sandbox Phone Number ID', 'The "Phone number ID" of Meta\'s test number')
          . $secret('sandbox_access_token', 'Sandbox token', 'Optional. Leave empty to use the production token. The temporary token from API Setup expires after 24 hours.')
          . '<div class="form-group"><label class="col-sm-3 control-label">Sandbox recipients</label><div class="col-sm-6"><textarea name="sandbox_recipients" class="form-control" rows="4" placeholder="15551234567">' . $v('sandbox_recipients') . '</textarea>'
          . '<p class="help-block">One number per line, up to 5 — the same numbers you verified in API Setup → "To". While sandbox is on, every other number is skipped and logged as SANDBOX.</p></div></div>'
          . '</div></div>';

    $html .= '<div class="panel panel-default"><div class="panel-heading">Webhook</div><div class="panel-body">'
          . '<div class="form-group"><label class="col-sm-3 control-label">Callback URL</label><div class="col-sm-9"><p class="form-control-static"><code>' . bbwa_h(WAConfig::webhookUrl()) . '</code></p>'
          . '<p class="help-block">Meta App → WhatsApp → Configuration → Webhook. Subscribe to the <code>messages</code> field (and <code>message_template_status_update</code> to keep template statuses current).</p></div></div>'
          . $secret('verify_token', 'Verify token', 'Any secret phrase you choose; enter the same value in Meta. <a href="#" onclick="return bbwaGenerateToken()">Generate one</a>')
          . $secret('app_secret', 'App secret', 'Required: Meta App → Settings → Basic. Every webhook call must carry a valid <code>X-Hub-Signature-256</code>; without the app secret all of them are refused.')
          . '<div class="form-group"><div class="col-sm-offset-3 col-sm-9"><div class="checkbox"><label><input type="checkbox" name="stop_keyword"' . $checked(WAConfig::isOn('stop_keyword')) . '> Blacklist a number automatically when it replies STOP or UNSUBSCRIBE (or the Arabic equivalents)</label></div></div></div>'
          . '</div></div>';

    $html .= '<div class="panel panel-info"><div class="panel-heading">AI writing assistant <small class="text-muted">powers the “Help me write” button in Conversations</small></div><div class="panel-body">'
          . '<div class="form-group"><label class="col-sm-3 control-label">Provider</label><div class="col-sm-6"><select name="ai_provider" class="form-control">'
          . '<option value="openai"' . (($c['ai_provider'] ?? 'openai') === 'openai' ? ' selected' : '') . '>OpenAI</option>'
          . '<option value="anthropic"' . (($c['ai_provider'] ?? '') === 'anthropic' ? ' selected' : '') . '>Anthropic (Claude)</option>'
          . '</select><p class="help-block">Which service improves message drafts in Conversations.</p></div></div>'
          . $text('ai_model', 'Model', 'OpenAI e.g. <code>gpt-4o-mini</code> · Anthropic e.g. <code>claude-haiku-5-5</code>', 'gpt-4o-mini')
          . $secret('ai_api_key', 'API key', 'Your OpenAI or Anthropic API key — stored encrypted, used only server-side. With a key saved, drafts you rewrite, and conversations when the agent or appointment detection is on, are sent to that provider. Usage is billed by them.')
          . '</div></div>';

    $aiReady = WAConfig::hasSecret('ai_api_key');
    $html .= '<div class="panel panel-success"><div class="panel-heading"><i class="fas fa-robot"></i> AI auto-reply agent '
          . '<small class="text-muted">answers incoming WhatsApp messages automatically</small></div><div class="panel-body">'
          . '<div class="form-group"><div class="col-sm-offset-3 col-sm-9"><div class="checkbox"><label>'
          . '<input type="checkbox" name="agent_enabled"' . $checked(($c['agent_enabled'] ?? 'off') === 'on') . '> '
          . '<strong>Turn the auto-reply agent ON</strong> — every incoming message inside the 24-hour window receives one automatic reply</label></div>'
          . (!$aiReady ? '<p class="text-danger" style="margin:4px 0 0">Set the provider, model and API key in the panel above first — the agent uses the same key.</p>' : '')
          . '<p class="help-block">It never answers our own number or a blacklisted one, defers to a human on complaints, refunds, disputes and custom quotes, and replies only inside the 24-hour window. Every reply is logged in Conversations and Reports as <code>ai_agent</code>. Switch it off any time, here or from the top of the Conversations tab.</p></div></div>'
          . '<div class="form-group"><label class="col-sm-3 control-label">Knowledge &amp; instructions</label><div class="col-sm-9">'
          . '<textarea name="agent_knowledge" class="form-control" rows="12" dir="auto" placeholder="Write everything the agent may need to answer with: who we are; our products and services; prices; working hours; delivery, payment and refund policy; common questions and their answers; and what to do when it does not know. The agent follows this text literally and must not invent anything beyond it.">' . bbwa_h($_POST['agent_knowledge'] ?? ($c['agent_knowledge'] ?? '')) . '</textarea>'
          . '<p class="help-block">This is the agent’s brain — the more complete and specific it is, the better it answers. Plain text, Arabic or English. It also reads the conversation so far, and (below) the customer’s own portal data.</p></div></div>'
          . '<div class="form-group"><label class="col-sm-3 control-label">Business name</label><div class="col-sm-6">'
          . '<input type="text" name="agent_name" class="form-control" value="' . bbwa_h($_POST['agent_name'] ?? ($c['agent_name'] ?? '')) . '" placeholder="' . bbwa_h(WAConfig::company()) . '"><p class="help-block">Used in agent replies and appointment reminders. Blank = the company name from WHMCS.</p></div></div>'
          . '<div class="form-group"><div class="col-sm-offset-3 col-sm-9"><div class="checkbox"><label>'
          . '<input type="checkbox" name="agent_use_whmcs"' . $checked(WAConfig::isOn('agent_use_whmcs')) . '> '
          . 'Let the agent read the customer’s own portal record (domains, services, invoices, balance, open tickets) when the number is a registered client. <strong>That data is then sent to the AI provider you chose.</strong></label></div>'
          . '<div class="checkbox"><label><input type="checkbox" name="agent_use_kb"' . $checked(WAConfig::isOn('agent_use_kb')) . '> Let the agent use your public knowledgebase articles (private articles and hidden categories are never used)</label></div></div></div>'
          . '<div class="form-group"><label class="col-sm-3 control-label">Restrict to numbers <small class="text-muted">(testing)</small></label><div class="col-sm-6">'
          . '<textarea name="agent_allow" class="form-control" rows="3" dir="ltr" placeholder="15551234567">' . bbwa_h($_POST['agent_allow'] ?? ($c['agent_allow'] ?? '')) . '</textarea>'
          . '<p class="help-block">While testing, list one number per line (international, digits only) and the agent answers <strong>only</strong> those — every other number is left for a human. Leave blank to answer everyone.</p></div></div>'
          . '</div></div>';

    $templates = WATemplates::all(true);
    $html .= '<div class="panel panel-default"><div class="panel-heading">Automation<small class="text-muted">all off by default · respects client preferences and the blacklist</small></div><div class="panel-body">';
    if (!$templates) {
        $html .= '<p class="text-muted">No approved templates cached yet — open the <a href="' . bbwa_base_url('templates') . '">Templates</a> tab and refresh, then come back to choose a template for each automation.</p>';
    }
    $calls = '';
    foreach (WAScheduler::AUTOMATIONS as $auto => [$label, $prefType, $extra]) {
        $key = 'auto_' . $auto;
        $placeholders = array_merge(WATemplates::PLACEHOLDERS, $extra);
        $html .= '<div style="margin:0 0 14px;padding:12px;background:#f9fafb;border:1px solid #e5e7eb;border-radius:4px">'
              . '<div class="checkbox" style="margin-top:0"><label><input type="checkbox" name="' . $key . '"' . $checked(($c[$key] ?? 'off') === 'on') . '> <strong>' . bbwa_h($label) . '</strong></label>'
              . ' <small class="text-muted">preference type: ' . $prefType . '</small></div>'
              . '<select name="' . $key . '_template" id="bbwa-' . $key . '-select" class="form-control" style="margin:6px 0 8px">' . bbwa_template_options($templates, $c[$key . '_template'] ?? '') . '</select>'
              . '<div id="bbwa-' . $key . '-vars"></div>'
              . '<p class="help-block" style="margin:6px 0 0">Placeholders: <code>' . implode('</code> <code>', $placeholders) . '</code> — add a fallback with <code>{firstname|Customer}</code>. '
              . 'If the template exists in Arabic and English, each client receives the version matching their portal language.</p></div>';
        $calls .= 'bbwaTemplateForm("bbwa-' . $key . '-select", "bbwa-' . $key . '-vars", "' . $key . '", ' . (json_encode(json_decode($c[$key . '_params'] ?? '{}', true) ?: new stdClass(), JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT)) . ');';
    }
    $html .= '<div style="margin:2px 0 10px;padding:12px;background:#eef6ff;border:1px solid #cfe3f7;border-radius:4px">'
          . '<label class="control-label" style="display:block">Monitoring copy number</label>'
          . '<input type="text" name="monitor_copy_number" class="form-control" value="' . bbwa_h($_POST['monitor_copy_number'] ?? ($c['monitor_copy_number'] ?? '')) . '" placeholder="15551234567" style="max-width:320px">'
          . '<p class="help-block" style="margin:6px 0 0">A copy of every automated reminder (and welcome) is also delivered to this WhatsApp number — digits only, international, no <code>+</code>. Leave blank to disable. It cannot be the sending number.</p></div>';
    $html .= '<div style="margin:2px 0 10px;padding:12px;background:#f9fafb;border:1px solid #e5e7eb;border-radius:4px">'
          . '<div class="checkbox" style="margin-top:0"><label><input type="checkbox" name="marketing_default"' . $checked(WAConfig::isOn('marketing_default')) . '> My clients have already agreed to WhatsApp marketing</label></div>'
          . '<p class="help-block">Leave this off unless you really collected that consent. While it is off, a marketing campaign reaches only the clients who switched "Offers &amp; news" on in their client area.</p>'
          . '<label>Invoice reminder language</label> <select name="invoice_language" class="form-control" style="max-width:320px"><option value="">Follow the client\'s language</option><option value="english"' . (WAConfig::get('invoice_language') === 'english' ? ' selected' : '') . '>Always English</option></select>'
          . '<label style="margin-top:10px">Other numbers of your business</label><input type="text" name="company_numbers" class="form-control" style="max-width:320px" value="' . bbwa_h($_POST['company_numbers'] ?? WAConfig::get('company_numbers')) . '">'
          . '<p class="help-block" style="margin-bottom:0">Optional. A client record holding one of these is never messaged, so a reminder cannot end up in your own office.</p>'
          . (WAConfig::get('sends_paused') ? '<div class="checkbox"><label class="text-danger"><input type="checkbox" name="resume_sending" value="1"> <strong>Resume automatic sending</strong> - it was paused after a report from Meta</label></div>' : '') . '</div>';
    $html .= '<p class="text-muted" style="margin:0">Use templates of category UTILITY for reminders. Campaigns run with the WHMCS cron; reminders run with the daily cron.</p></div></div>';

    $html .= '<div class="text-center" style="margin-bottom:24px">'
          . '<button type="submit" name="save_settings" value="1" class="btn btn-primary">Save</button> '
          . '<button type="button" class="btn btn-default" onclick="bbwaTestConnection()">Test connection</button> <small class="text-muted">tests the saved settings</small>'
          . '<div id="bbwa-test-result" style="margin-top:12px"></div></div></form>';

    $html .= bbwa_template_script($templates) . '<script>' . $calls . '
    function bbwaGenerateToken() {
        var a = new Uint8Array(24); window.crypto.getRandomValues(a);
        var t = Array.prototype.map.call(a, function (b) { return ("0" + b.toString(16)).slice(-2); }).join("");
        var el = document.getElementById("bbwa-verify_token"); el.type = "text"; el.value = t; el.select();
        return false;
    }
    function bbwaTestConnection() {
        var out = document.getElementById("bbwa-test-result");
        out.innerHTML = "<span class=\"text-muted\">Contacting Meta…</span>";
        var body = new URLSearchParams({bbwa_op: "test_connection", token: document.querySelector("#bbwa-settings-form input[name=token]").value});
        fetch(window.location.href, {method: "POST", body: body, credentials: "same-origin"})
            .then(function (r) { return r.json(); })
            .then(function (j) {
                if (!j.success) { out.innerHTML = "<div class=\"alert alert-danger\" style=\"display:inline-block\">✗ " + bbwaEsc(j.error || "failed") + (j.error_code ? " (code " + bbwaEsc(j.error_code) + ")" : "") + "</div>"; return; }
                var q = j.quality_rating || "UNKNOWN", color = {GREEN: "success", YELLOW: "warning", RED: "danger"}[q] || "default";
                var reg = (j.registered === null || typeof j.registered === "undefined") ? true : j.registered;
                var box = reg ? "success" : "danger";
                var head = reg ? "✓ Connected" : "✗ NOT registered on Cloud API — sending will fail until the number is registered.";
                out.innerHTML = "<div class=\"alert alert-" + box + "\" style=\"display:inline-block;text-align:left\">" + head + (j.sandbox ? " (sandbox profile)" : "")
                    + (j.status ? "<br>Registration: <strong>" + bbwaEsc(j.status) + "</strong>" : "")
                    + (j.platform_type ? "<br>Platform: <strong>" + bbwaEsc(j.platform_type) + "</strong>" : "")
                    + "<br>Display name: <strong>" + bbwaEsc(j.verified_name || "—") + "</strong>"
                    + "<br>Number: <strong>" + bbwaEsc(j.display_phone_number || "—") + "</strong>"
                    + "<br>Quality rating: <span class=\"label label-" + color + "\">" + bbwaEsc(q) + "</span>"
                    + (j.name_status ? "<br>Name status: " + bbwaEsc(j.name_status) : "")
                    + (j.throughput ? "<br>Throughput: " + bbwaEsc(j.throughput) : "") + "</div>";
            })
            .catch(function () { out.innerHTML = "<span class=\"text-danger\">✗ request failed</span>"; });
    }
    </script>';

    return $html;
}

function bbwa_clean_recipients($raw) {
    $out = [];
    foreach (preg_split('/[\s,;]+/', (string) $raw) as $value) {
        $digits = preg_replace('/\D/', '', $value);
        if (strlen($digits) >= 8 && count($out) < 5) {
            $out[(string) $digits] = true;
        }
    }
    return $out;
}
