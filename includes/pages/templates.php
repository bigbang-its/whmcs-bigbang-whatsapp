<?php
use BigbangWA\WAConfig;
use BigbangWA\WATemplates;

function bbwa_templates_page($vars) {
    $notice = '';
    $showCreate = false;
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['op'] ?? '') === 'sync') {
        check_token('WHMCS.admin.default');
        $r = WATemplates::sync();
        $notice = $r['success']
            ? bbwa_alert(true, 'Fetched ' . $r['count'] . ' templates from Meta')
            : bbwa_alert(false, 'Could not fetch templates: ' . $r['error'] . (isset($r['error_code']) ? ' (code ' . $r['error_code'] . ')' : ''));
    }
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['op'] ?? '') === 'create') {
        check_token('WHMCS.admin.default');
        [$notice, $ok] = bbwa_create_template_notice($_POST, $_FILES);
        $showCreate = !$ok; // keep the form open on error so the admin can fix it
    }

    $templates = WATemplates::all();
    $synced = WAConfig::get('templates_synced_at');
    $profile = WAConfig::profile();

    $html = $notice;
    $html .= '<form method="post" style="margin-bottom:14px">' . generate_token('WHMCS.admin.default') . '<input type="hidden" name="op" value="sync">'
          . '<button class="btn btn-primary"' . ($profile['waba_id'] === '' ? ' disabled' : '') . '>Refresh from Meta</button> '
          . '<span class="text-muted" style="margin-left:10px">WABA <code>' . bbwa_h($profile['waba_id'] ?: 'not set') . '</code>' . ($profile['sandbox'] ? ' (sandbox)' : '')
          . ' · last refresh: ' . bbwa_h($synced ?: 'never') . '</span></form>';

    $html .= '<button type="button" class="btn btn-success" style="margin:0 0 12px" onclick="var e=document.getElementById(\'bbwa-newtpl\');e.style.display=(e.style.display===\'none\'||!e.style.display)?\'block\':\'none\'">+ New template</button>';
    $html .= bbwa_template_create_panel($showCreate, $profile);
    $html .= '<p class="text-muted">You can create a template right here (it is submitted to Meta for approval), or in <a href="https://business.facebook.com/wa/manage/message-templates/" target="_blank" rel="noopener">WhatsApp Manager</a>. '
          . 'Only <strong>APPROVED</strong> templates can be used in campaigns, automation and outside the 24-hour window — new ones start as PENDING.</p>';

    if (!$templates) {
        return $html . '<div class="alert alert-info">No templates cached yet — press "Refresh from Meta".</div>';
    }

    $html .= '<div class="panel panel-default"><table class="table table-striped table-condensed" style="margin:0"><thead><tr>'
          . '<th>Name</th><th>Language</th><th>Category</th><th>Status</th><th>Variables</th><th>Body</th></tr></thead><tbody>';
    foreach ($templates as $t) {
        $s = $t->slots;
        $vars = [];
        if (in_array($s['header']['format'], ['IMAGE', 'VIDEO', 'DOCUMENT'], true)) {
            $vars[] = 'header ' . strtolower($s['header']['format']);
        }
        if ($s['header']['vars']) {
            $vars[] = 'header ×' . count($s['header']['vars']);
        }
        if ($s['body']['vars']) {
            $vars[] = 'body ×' . count($s['body']['vars']);
        }
        if ($s['buttons']) {
            $vars[] = 'buttons ×' . count($s['buttons']);
        }
        $html .= '<tr><td><code>' . bbwa_h($t->name) . '</code></td><td>' . bbwa_h($t->language) . '</td><td>' . bbwa_h($t->category) . '</td>'
              . '<td>' . bbwa_template_badge($t->status) . ($t->rejected_reason && $t->rejected_reason !== 'NONE' ? '<br><small class="text-danger">' . bbwa_h($t->rejected_reason) . '</small>' : '') . '</td>'
              . '<td><small>' . ($vars ? bbwa_h(implode(' · ', $vars)) : '<span class="text-muted">none</span>') . '</small></td>'
              . '<td style="max-width:460px"><div dir="auto" style="white-space:pre-wrap;font-size:12px;max-height:90px;overflow:auto">'
              . ($s['header']['text'] !== '' ? '<strong>' . bbwa_h($s['header']['text']) . '</strong>' . "\n" : '') . bbwa_h($s['body']['text'])
              . ($s['footer'] !== '' ? "\n" . '<span class="text-muted">' . bbwa_h($s['footer']) . '</span>' : '') . '</div></td></tr>';
    }
    return $html . '</tbody></table></div>';
}

/** <option> list of approved templates; $selected is a "name|language" key. */
function bbwa_template_options($templates, $selected = '') {
    $html = '<option value="">— choose an approved template —</option>';
    foreach ($templates as $t) {
        $html .= '<option value="' . bbwa_h($t->key) . '"' . ($t->key === $selected ? ' selected' : '') . '>' . bbwa_h($t->name) . ' · ' . bbwa_h($t->language) . ' · ' . bbwa_h($t->category) . '</option>';
    }
    return $html;
}

/**
 * Script shared by every form that fills a template: draws one input per {{variable}} and a live preview.
 * Call bbwaTemplateForm(selectId, containerId, prefix, savedValues) after the markup.
 */
function bbwa_template_script($templates) {
    static $printed = false;
    if ($printed) {
        return '';
    }
    $printed = true;
    $catalog = json_encode(WATemplates::catalogForJs($templates), JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
    return '<style>
    .bbwa-bubble{background:#e7ffdb;border-radius:8px;padding:10px 12px;white-space:pre-wrap;font-size:13px;line-height:1.5;max-width:420px;box-shadow:0 1px 1px rgba(0,0,0,.12);color:#111}
    .bbwa-bubble .bbwa-head{font-weight:600;display:block;margin-bottom:4px}
    .bbwa-bubble .bbwa-foot{color:#667781;font-size:12px;display:block;margin-top:4px}
    .bbwa-bubble .bbwa-btn{display:block;text-align:center;border-top:1px solid #cfe9c3;margin-top:6px;padding-top:6px;color:#027eb5}
    .bbwa-var{margin-bottom:6px}
    .bbwa-var .input-group-addon{min-width:92px;text-align:left;font-family:monospace}
    .bbwa-var .bbwa-var-pick{width:auto;min-width:150px;height:34px;border-top-left-radius:0;border-bottom-left-radius:0}
    </style>
    <script>
    var bbwaCatalog = ' . $catalog . ';
    function bbwaEsc(s) { return String(s).replace(/[&<>"]/g, function (c) { return {"&":"&amp;","<":"&lt;",">":"&gt;","\"":"&quot;"}[c]; }); }
    function bbwaInsertVar(sel) {
        var tok = sel.value; sel.value = "";
        if (!tok) { return; }
        var target = sel.getAttribute("data-bbwa-target");
        var grp = sel.closest(".input-group");
        var inp = target ? document.getElementById(target) : (grp ? grp.querySelector("[data-bbwa-var]") : null);
        if (!inp) { return; }
        var s = inp.selectionStart == null ? inp.value.length : inp.selectionStart;
        var e = inp.selectionEnd == null ? inp.value.length : inp.selectionEnd;
        inp.value = inp.value.slice(0, s) + tok + inp.value.slice(e);
        var pos = s + tok.length;
        inp.focus();
        try { inp.setSelectionRange(pos, pos); } catch (err) {}
        inp.dispatchEvent(new Event("input", { bubbles: true }));
    }
    /* The insert menu. A page that knows whose thread it is replaces this before calling
       bbwaTemplateForm, so the menu can offer the domains and dates of the client it belongs to. */
    var bbwaVarOptions = [{ group: "", items: [
        { v: "{firstname|Customer}", t: "First name (or \u201CCustomer\u201D)" },
        { v: "{firstname}", t: "First name" },
        { v: "{lastname}", t: "Last name" },
        { v: "{name}", t: "Full name" },
        { v: "{company}", t: "Company" },
        { v: "{email}", t: "Email" }
    ] }];
    function bbwaVarOptionsHtml() {
        var h = "<option value=\"\">+ insert…</option>";
        bbwaVarOptions.forEach(function (g) {
            if (g.group) { h += "<optgroup label=\"" + bbwaEsc(g.group) + "\">"; }
            (g.items || []).forEach(function (o) {
                h += "<option value=\"" + bbwaEsc(o.v) + "\">" + bbwaEsc(o.t) + "</option>";
            });
            if (g.group) { h += "</optgroup>"; }
        });
        return h;
    }
    function bbwaVarPicker() {
        return "<span class=\"input-group-btn\"><select class=\"form-control bbwa-var-pick\" title=\"Insert a value or placeholder\" onchange=\"bbwaInsertVar(this)\">"
             + bbwaVarOptionsHtml() + "</select></span>";
    }
    function bbwaTemplateForm(selectId, containerId, prefix, saved) {
        var select = document.getElementById(selectId), box = document.getElementById(containerId);
        saved = saved || {};
        function input(name, label, value, placeholder, withVars) {
            var picker = withVars ? bbwaVarPicker() : "";
            return "<div class=\"input-group bbwa-var\"><span class=\"input-group-addon\">" + bbwaEsc(label) + "</span>"
                 + "<input type=\"text\" class=\"form-control\" name=\"" + bbwaEsc(name) + "\" value=\"" + bbwaEsc(value || "") + "\" placeholder=\"" + bbwaEsc(placeholder || "") + "\" data-bbwa-var>"
                 + picker + "</div>";
        }
        function draw() {
            var t = bbwaCatalog[select.value];
            if (!t) { box.innerHTML = ""; return; }
            var html = "", fresh = select.value !== select.getAttribute("data-initial");
            var val = function (group, key) { return fresh ? "" : ((saved[group] || {})[key] || ""); };
            if (["IMAGE", "VIDEO", "DOCUMENT"].indexOf(t.header.format) !== -1) {
                html += input(prefix + "_header_media", "header " + t.header.format.toLowerCase(), fresh ? "" : (saved.header_media || ""), "https:// public link to the " + t.header.format.toLowerCase());
                if (t.header.format === "IMAGE" || t.header.format === "VIDEO") {
                    var bbwaVid = t.header.format === "VIDEO";
                    var bbwaAccept = bbwaVid ? "video/mp4" : "image/jpeg,image/png";
                    var bbwaHint = bbwaVid ? "MP4, up to 16 MB" : "JPG or PNG, up to 5 MB";
                    html += "<div class=\"bbwa-var\" style=\"margin:-2px 0 10px 0\"><label class=\"text-muted\" style=\"font-weight:400;font-size:12px;margin:0\">… or upload a " + (bbwaVid ? "video" : "image") + " "
                         + "<input type=\"file\" name=\"" + prefix + "_header_media_file\" accept=\"" + bbwaAccept + "\" style=\"display:inline-block;margin-left:6px\"></label> "
                         + "<span class=\"text-muted\" style=\"font-size:11px\">" + bbwaHint + " — an uploaded file replaces the link above.</span></div>";
                }
            }
            t.header.vars.forEach(function (v) { html += input(prefix + "_header[" + v + "]", "header {{" + v + "}}", val("header", v), "{firstname|Customer}", true); });
            t.body.vars.forEach(function (v) { html += input(prefix + "_body[" + v + "]", "body {{" + v + "}}", val("body", v), "text or a placeholder such as {firstname|Customer}", true); });
            t.buttons.forEach(function (b) { html += input(prefix + "_buttons[" + b.index + "]", "button " + (b.index + 1), val("buttons", b.index), b.label + " — " + b.hint); });
            if (!html) { html = "<p class=\"text-muted\" style=\"margin:4px 0 8px\">This template has no variables.</p>"; }
            html += "<div class=\"bbwa-bubble\" dir=\"auto\" data-bbwa-preview></div>";
            box.innerHTML = html;
            box.querySelectorAll("[data-bbwa-var]").forEach(function (i) { i.addEventListener("input", preview); });
            preview();
        }
        function preview() {
            var t = bbwaCatalog[select.value], out = box.querySelector("[data-bbwa-preview]");
            if (!t || !out) { return; }
            var fill = function (text, group) {
                return bbwaEsc(text).replace(/\{\{\s*([A-Za-z0-9_]+)\s*\}\}/g, function (m, v) {
                    var el = box.querySelector("[name=\"" + prefix + "_" + group + "[" + v + "]\"]");
                    return el && el.value ? "<strong>" + bbwaEsc(el.value) + "</strong>" : m;
                });
            };
            var html = "";
            if (t.header.format && t.header.format !== "TEXT") { html += "<span class=\"bbwa-head\">[" + t.header.format.toLowerCase() + "]</span>"; }
            if (t.header.text) { html += "<span class=\"bbwa-head\">" + fill(t.header.text, "header") + "</span>"; }
            html += fill(t.body.text, "body");
            if (t.footer) { html += "<span class=\"bbwa-foot\">" + bbwaEsc(t.footer) + "</span>"; }
            (t.buttons || []).forEach(function (b) { html += "<span class=\"bbwa-btn\">" + bbwaEsc(b.label) + "</span>"; });
            out.innerHTML = html;
        }
        select.setAttribute("data-initial", select.value);
        select.addEventListener("change", draw);
        draw();
    }
    </script>';
}

/** The "New template" form — creates a full-featured template (header text/media, body, footer, buttons) via the Graph API. */
function bbwa_template_create_panel($show, array $profile) {
    $p = function ($k, $d = '') { return bbwa_h($_POST[$k] ?? $d); };
    $sel = function ($k, $v) { return (($_POST[$k] ?? '') === $v) ? ' selected' : ''; };
    $disabled = ($profile['waba_id'] ?? '') === '' ? ' disabled' : '';
    $langs = ['en' => 'English (en)', 'en_US' => 'English US (en_US)', 'ar' => 'Arabic (ar)'];
    $langOpts = '';
    foreach ($langs as $code => $label) {
        $langOpts .= '<option value="' . $code . '"' . $sel('tpl_language', $code) . '>' . $label . '</option>';
    }
    $h = '<div id="bbwa-newtpl" class="panel panel-success" style="display:' . ($show ? 'block' : 'none') . '"><div class="panel-heading">Create a template</div><div class="panel-body">'
       . '<form method="post" enctype="multipart/form-data" class="form-horizontal">' . generate_token('WHMCS.admin.default') . '<input type="hidden" name="op" value="create">'
       . '<div class="form-group"><label class="col-sm-3 control-label">Name</label><div class="col-sm-6"><input type="text" name="tpl_name" class="form-control" value="' . $p('tpl_name') . '" placeholder="lowercase_with_underscores" required><p class="help-block">Lowercase letters, numbers and underscores only, e.g. <code>order_update</code>.</p></div></div>'
       . '<div class="form-group"><label class="col-sm-3 control-label">Language</label><div class="col-sm-3"><select name="tpl_language" class="form-control">' . $langOpts . '</select></div>'
       . '<label class="col-sm-2 control-label">Category</label><div class="col-sm-3"><select name="tpl_category" class="form-control"><option value="UTILITY"' . $sel('tpl_category', 'UTILITY') . '>Utility</option><option value="MARKETING"' . $sel('tpl_category', 'MARKETING') . '>Marketing</option><option value="AUTHENTICATION"' . $sel('tpl_category', 'AUTHENTICATION') . '>Authentication</option></select></div></div>'
       . '<div class="form-group"><label class="col-sm-3 control-label">Header</label><div class="col-sm-9"><select name="tpl_header_type" class="form-control" style="max-width:220px;display:inline-block" onchange="bbwaHdr(this.value)">'
       . '<option value="none"' . $sel('tpl_header_type', 'none') . '>None</option><option value="text"' . $sel('tpl_header_type', 'text') . '>Text</option><option value="image"' . $sel('tpl_header_type', 'image') . '>Image</option><option value="video"' . $sel('tpl_header_type', 'video') . '>Video</option><option value="document"' . $sel('tpl_header_type', 'document') . '>Document</option></select>'
       . '<div id="bbwa-hdr-text" style="margin-top:8px;display:none"><input type="text" name="tpl_header_text" class="form-control" value="' . $p('tpl_header_text') . '" placeholder="Header text (may contain one {{1}})"><input type="text" name="tpl_header_example" class="form-control" style="margin-top:6px" value="' . $p('tpl_header_example') . '" placeholder="Example value for {{1}} (only if the header has a variable)"></div>'
       . '<div id="bbwa-hdr-media" style="margin-top:8px;display:none"><input type="file" name="tpl_header_sample" accept="image/jpeg,image/png,video/mp4,application/pdf"><p class="help-block">A sample file Meta uses to review the template — image (JPG/PNG), video (MP4) or document (PDF). Required for a media header.</p></div></div></div>'
       . '<div class="form-group"><label class="col-sm-3 control-label">Body</label><div class="col-sm-9"><textarea name="tpl_body" class="form-control" rows="4" dir="auto" placeholder="Hello {{1}}, your order {{2}} is on its way." required>' . $p('tpl_body') . '</textarea>'
       . '<input type="text" name="tpl_body_examples" class="form-control" style="margin-top:6px" value="' . $p('tpl_body_examples') . '" placeholder="Examples for {{1}} | {{2}} … separated by |  (e.g. Sam | 10452)"><p class="help-block">Use <code>{{1}} {{2}}</code> for variables. Meta rule: the text must not start or end with a variable, and no two variables may be adjacent.</p></div></div>'
       . '<div class="form-group"><label class="col-sm-3 control-label">Footer</label><div class="col-sm-6"><input type="text" name="tpl_footer" class="form-control" value="' . $p('tpl_footer') . '" placeholder="Optional small print, e.g. your company name"></div></div>'
       . '<div class="form-group"><label class="col-sm-3 control-label">Buttons <small class="text-muted">(optional)</small></label><div class="col-sm-9">'
       . '<div class="row" style="margin:0 0 6px"><div class="col-sm-4" style="padding-left:0"><input type="text" name="tpl_btn_url_label" class="form-control" value="' . $p('tpl_btn_url_label') . '" placeholder="Visit website (button text)"></div><div class="col-sm-8"><input type="text" name="tpl_btn_url" class="form-control" value="' . $p('tpl_btn_url') . '" placeholder="https://www.example.com/…"></div></div>'
       . '<div class="row" style="margin:0 0 6px"><div class="col-sm-4" style="padding-left:0"><input type="text" name="tpl_btn_call_label" class="form-control" value="' . $p('tpl_btn_call_label') . '" placeholder="Call us (button text)"></div><div class="col-sm-8"><input type="text" name="tpl_btn_call_phone" class="form-control" value="' . $p('tpl_btn_call_phone') . '" placeholder="+1 555 123 4567"></div></div>'
       . '<input type="text" name="tpl_btn_quick" class="form-control" value="' . $p('tpl_btn_quick') . '" placeholder="Quick-reply buttons separated by |  e.g. Yes | No | Later"></div></div>'
       . '<div class="form-group"><div class="col-sm-offset-3 col-sm-9"><button class="btn btn-success"' . $disabled . '>Create &amp; submit to Meta</button> <span class="text-muted">It is reviewed by Meta and becomes APPROVED, usually within minutes.</span></div></div>'
       . '</form></div></div>'
       . '<script>function bbwaHdr(v){document.getElementById("bbwa-hdr-text").style.display=(v==="text")?"block":"none";document.getElementById("bbwa-hdr-media").style.display=(v==="image"||v==="video"||v==="document")?"block":"none";}bbwaHdr(document.querySelector("[name=tpl_header_type]").value);</script>';
    return $h;
}

/** Builds the components from the form and submits the template to Meta. Returns [notice html, success bool]. */
function bbwa_create_template_notice(array $post, array $files) {
    $name = strtolower(preg_replace('/[^a-z0-9_]/', '', str_replace([' ', '-'], '_', strtolower(trim((string) ($post['tpl_name'] ?? ''))))));
    $language = trim((string) ($post['tpl_language'] ?? ''));
    $category = in_array($post['tpl_category'] ?? '', ['UTILITY', 'MARKETING', 'AUTHENTICATION'], true) ? $post['tpl_category'] : 'UTILITY';
    $body = trim(\bbwa_raw($post['tpl_body'] ?? ''));
    if ($name === '') {
        return [bbwa_alert(false, 'Template name is required (lowercase letters, numbers, underscores)'), false];
    }
    if ($language === '') {
        return [bbwa_alert(false, 'Language is required'), false];
    }
    if ($body === '') {
        return [bbwa_alert(false, 'Body text is required'), false];
    }
    $token = WAConfig::secret('access_token');
    $ver = WAConfig::get('api_version') ?: 'v25.0';
    $waba = WAConfig::get('waba_id');
    $appId = preg_replace('/\D/', '', (string) WAConfig::get('app_id'));
    if ($token === '' || $waba === '') {
        return [bbwa_alert(false, 'Set the production WABA ID and Access token in Settings first'), false];
    }

    $components = [];
    $ht = $post['tpl_header_type'] ?? 'none';
    if ($ht === 'text') {
        $htext = trim(\bbwa_raw($post['tpl_header_text'] ?? ''));
        if ($htext !== '') {
            $comp = ['type' => 'HEADER', 'format' => 'TEXT', 'text' => $htext];
            if (preg_match('/\{\{\d+\}\}/', $htext)) {
                $ex = trim(\bbwa_raw($post['tpl_header_example'] ?? ''));
                $comp['example'] = ['header_text' => [$ex !== '' ? $ex : 'Sample']];
            }
            $components[] = $comp;
        }
    } elseif (in_array($ht, ['image', 'video', 'document'], true)) {
        if (empty($files['tpl_header_sample']['name'])) {
            return [bbwa_alert(false, 'Upload a sample ' . $ht . ' for the header — Meta needs it to review a media template'), false];
        }
        if ($appId === '') {
            return [bbwa_alert(false, 'Save your Meta App ID under Settings first - Meta needs it to take the sample file'), false];
        }
        $up = bbwa_upload_template_sample($files['tpl_header_sample'], $token, $appId, $ver);
        if (empty($up['success'])) {
            return [bbwa_alert(false, 'Header sample: ' . $up['error']), false];
        }
        $components[] = ['type' => 'HEADER', 'format' => strtoupper($ht), 'example' => ['header_handle' => [$up['handle']]]];
    }

    $bodyComp = ['type' => 'BODY', 'text' => $body];
    $nvars = preg_match_all('/\{\{(\d+)\}\}/', $body, $mm) ? count(array_unique($mm[1])) : 0;
    if ($nvars > 0) {
        $ex = array_values(array_filter(array_map('trim', preg_split('/\s*\|\s*/', (string) ($post['tpl_body_examples'] ?? ''))), fn($x) => $x !== ''));
        while (count($ex) < $nvars) {
            $ex[] = 'Sample';
        }
        $bodyComp['example'] = ['body_text' => [array_slice($ex, 0, $nvars)]];
    }
    $components[] = $bodyComp;

    $footer = trim(\bbwa_raw($post['tpl_footer'] ?? ''));
    if ($footer !== '') {
        $components[] = ['type' => 'FOOTER', 'text' => mb_substr($footer, 0, 60)];
    }

    $buttons = [];
    $urlLabel = trim(\bbwa_raw($post['tpl_btn_url_label'] ?? ''));
    $url = trim((string) ($post['tpl_btn_url'] ?? ''));
    if ($urlLabel !== '' && preg_match('#^https?://#i', $url)) {
        $buttons[] = ['type' => 'URL', 'text' => mb_substr($urlLabel, 0, 25), 'url' => $url];
    }
    $callLabel = trim(\bbwa_raw($post['tpl_btn_call_label'] ?? ''));
    $phone = preg_replace('/[^\d+]/', '', (string) ($post['tpl_btn_call_phone'] ?? ''));
    if ($callLabel !== '' && $phone !== '') {
        $buttons[] = ['type' => 'PHONE_NUMBER', 'text' => mb_substr($callLabel, 0, 25), 'phone_number' => $phone];
    }
    foreach (preg_split('/\s*\|\s*/', (string) ($post['tpl_btn_quick'] ?? '')) as $qr) {
        $qr = trim(\bbwa_raw($qr));
        if ($qr !== '') {
            $buttons[] = ['type' => 'QUICK_REPLY', 'text' => mb_substr($qr, 0, 25)];
        }
    }
    if ($buttons) {
        $components[] = ['type' => 'BUTTONS', 'buttons' => array_slice($buttons, 0, 10)];
    }

    $payload = ['name' => $name, 'language' => $language, 'category' => $category, 'allow_category_change' => true, 'components' => $components];
    $ch = curl_init('https://graph.facebook.com/' . $ver . '/' . $waba . '/message_templates');
    curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 45,
        CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $token, 'Content-Type: application/json'],
        CURLOPT_POSTFIELDS => json_encode($payload, JSON_UNESCAPED_UNICODE)]);
    $resp = json_decode((string) curl_exec($ch), true) ?: [];
    curl_close($ch);
    if (!empty($resp['id'])) {
        WATemplates::sync();
        return [bbwa_alert(true, 'Template “' . bbwa_h($name) . '” (' . bbwa_h($language) . ') submitted to Meta — status ' . bbwa_h($resp['status'] ?? 'PENDING') . '. It becomes usable once approved.'), true];
    }
    $err = $resp['error']['error_user_msg'] ?? ($resp['error']['message'] ?? 'Unknown error');
    return [bbwa_alert(false, 'Meta rejected the template: ' . bbwa_h($err)), false];
}

/** Uploads a sample media file to Meta (resumable upload) and returns its header_handle for template creation. */
function bbwa_upload_template_sample(array $file, $token, $appId, $ver) {
    $tmp = (string) ($file['tmp_name'] ?? '');
    if ($tmp === '' || !is_uploaded_file($tmp)) {
        return ['success' => false, 'error' => 'upload failed'];
    }
    $mime = '';
    if (function_exists('finfo_open')) {
        $fi = finfo_open(FILEINFO_MIME_TYPE);
        $mime = (string) finfo_file($fi, $tmp);
        finfo_close($fi);
    }
    $len = (int) filesize($tmp);
    $q = http_build_query(['file_name' => basename((string) ($file['name'] ?? 'sample')), 'file_length' => $len, 'file_type' => $mime]);
    $ch = curl_init('https://graph.facebook.com/' . $ver . '/' . $appId . '/uploads?' . $q);
    curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => '', CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 45,
        CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $token]]);
    $s = json_decode((string) curl_exec($ch), true) ?: [];
    curl_close($ch);
    $sid = (string) ($s['id'] ?? '');
    if ($sid === '') {
        return ['success' => false, 'error' => $s['error']['message'] ?? 'could not start the upload'];
    }
    $ch = curl_init('https://graph.facebook.com/' . $ver . '/' . $sid);
    curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 180,
        CURLOPT_HTTPHEADER => ['Authorization: OAuth ' . $token, 'file_offset: 0'],
        CURLOPT_POSTFIELDS => file_get_contents($tmp)]);
    $u = json_decode((string) curl_exec($ch), true) ?: [];
    curl_close($ch);
    $handle = (string) ($u['h'] ?? '');
    if ($handle === '') {
        return ['success' => false, 'error' => $u['error']['message'] ?? 'upload of the sample failed'];
    }
    return ['success' => true, 'handle' => $handle];
}
