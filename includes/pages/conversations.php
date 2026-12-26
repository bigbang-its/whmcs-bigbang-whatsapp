<?php
use WHMCS\Database\Capsule;
use BigbangWA\WAConfig;
use BigbangWA\WAFilters;
use BigbangWA\WALists;
use BigbangWA\WAMessenger;
use BigbangWA\WAPrefs;
use BigbangWA\WATemplates;

/** Several clients can share one phone number: the client the admin came from wins, otherwise the first match. */
/**
 * Create a WHMCS client from a WhatsApp conversation number (one click). Uses the WhatsApp profile
 * name and the number; a placeholder email is set for the admin to complete later. The automated
 * welcome message is suppressed — the admin is converting an existing chat, not onboarding.
 * @return array [notice html, new client id|0]
 */
/**
 * Split an international number into [ISO country, national part] using WHMCS's own country data,
 * longest calling code first. WHMCS rebuilds a client's phone as +{country calling code}.{national},
 * so a client stored without a country — or with one whose code does not own the number — has the
 * number re-homed on the next save of the profile. Returning the real pair keeps the two in step.
 * @return array [iso, national] — iso is '' when the code is unknown, and then national is the whole number
 */
function bbwa_split_country($number) {
    static $rev = null, $maxLen = 0;
    $digits = preg_replace('/\D/', '', (string) $number);
    if ($digits === '') {
        return ['', ''];
    }
    if ($rev === null) {
        $rev = [];
        try {
            $data = (new \WHMCS\Utility\Country())->getCountries();
        } catch (\Throwable $e) {
            $data = [];
        }
        foreach ($data as $iso => $row) {
            $cc = (string) ($row['callingCode'] ?? '');
            if ($cc === '' || $cc === '0') {
                continue;
            }
            $rev[$cc][] = strtoupper((string) $iso);
        }
        $maxLen = $rev ? max(array_map('strlen', array_keys($rev))) : 0;
    }
    // +1 and +7 are shared by many territories; name the one the dialling plan is usually meant for
    $prefer = ['1' => 'US', '7' => 'RU', '44' => 'GB', '39' => 'IT', '61' => 'AU', '212' => 'MA'];
    for ($n = $maxLen; $n >= 1; $n--) {
        $cc = substr($digits, 0, $n);
        if (!isset($rev[$cc])) {
            continue;
        }
        $isos = $rev[$cc];
        $iso = count($isos) === 1 ? $isos[0] : ($prefer[$cc] ?? $isos[0]);
        return [$iso, substr($digits, $n)];
    }
    return ['', $digits];
}

function bbwa_create_portal_client($number) {
    $existing = bbwa_conversation_client($number);
    if ($existing) {
        return [bbwa_alert(false, 'This number is already portal client #' . (int) $existing->id), (int) $existing->id];
    }
    $profile = (string) Capsule::table('mod_bbwa_inbound')->where('phone_number', $number)->orderBy('id', 'desc')->value('profile_name');
    $name = trim(html_entity_decode($profile, ENT_QUOTES, 'UTF-8'));
    if ($name === '') {
        $name = 'WhatsApp ' . $number;
    }
    $parts = preg_split('/\s+/', $name, 2);
    $first = mb_substr($parts[0], 0, 60);
    $last = mb_substr($parts[1] ?? 'Contact', 0, 60);
    // Store the number the way WHMCS itself does — +{calling code}.{national} with a matching country.
    // Without a country WHMCS stamps its default calling code on the number, so name the real one.
    list($iso, $national) = bbwa_split_country($number);
    $params = [
        'firstname' => $first !== '' ? $first : 'WhatsApp',
        'lastname' => $last !== '' ? $last : 'Contact',
        'email' => 'wa' . $number . '@no-email.invalid',
        'phonenumber' => $iso !== '' ? $national : '+' . $number,
        'password2' => bin2hex(random_bytes(10)),
        'skipvalidation' => true,
        'noemail' => true,
    ];
    if ($iso !== '') {
        $params['country'] = $iso;
    }
    $GLOBALS['BBWA_SKIP_WELCOME'] = true;
    try {
        $res = localAPI('AddClient', $params);
    } finally {
        unset($GLOBALS['BBWA_SKIP_WELCOME']);
    }
    if (($res['result'] ?? '') === 'success' && !empty($res['clientid'])) {
        $id = (int) $res['clientid'];
        logActivity('BIGBANG WhatsApp: created portal client #' . $id . ' from conversation +' . $number);
        $url = 'clientssummary.php?userid=' . $id;
        // open the new client's profile straight away so the admin can complete the details
        $notice = '<div class="alert alert-success">Created client #' . $id . ' - opening the profile to complete the details… <a href="' . $url . '">open now</a></div>'
            . '<script>window.location.href=' . json_encode($url) . ';</script>';
        return [$notice, $id];
    }
    return [bbwa_alert(false, 'Could not create client: ' . bbwa_h((string) ($res['message'] ?? 'unknown error'))), 0];
}

/**
 * The two numbers a client can be reached on: [account phone, dedicated WhatsApp number], both
 * normalised, either possibly ''. The dedicated one is returned only when it is usable AND
 * unclaimed, so this page can address what automation addresses without ever opening somebody
 * else's thread:
 *   - it must pass the module's own shape check, the same one admin-typed numbers go through
 *     below, so a mistyped value never displaces a working account phone;
 *   - it must not belong to another client — the rule WALists::clientsByPhone() states;
 *   - it must not be one of our own numbers.
 */
function bbwa_client_numbers($c) {
    static $owners = null;
    $code = WAConfig::defaultCountryCode();
    $account = WAFilters::normalizePhone($c->phonenumber ?? '', $c->country ?? null, $code);
    $raw = \BigbangWA\WAPhone::field((int) ($c->id ?? 0));
    if ($raw === '') {
        return [$account, ''];
    }
    $dedicated = WAFilters::normalizePhone($raw, $c->country ?? null, $code);
    if ($dedicated === '' || $dedicated === $account || WAFilters::rejectReason($dedicated) !== null) {
        return [$account, ''];
    }
    if (\BigbangWA\WAPhone::isOurs($dedicated) || \BigbangWA\WAPhone::isMonitor($dedicated)) {
        return [$account, ''];
    }
    if ($owners === null) {
        $owners = WALists::clientsByPhone();
    }
    $owner = $owners[$dedicated] ?? null;
    if ($owner && (int) $owner->id !== (int) ($c->id ?? 0)) {
        return [$account, ''];
    }
    return [$account, $dedicated];
}

/**
 * Which of two numbers the admin should land on. A conversation is answered where the customer is
 * actually talking: an open 24-hour window wins, then the more recent inbound message.
 * Returns '' when neither has ever been written to, so the caller keeps its own default.
 */
function bbwa_livelier_number($a, $b) {
    $openA = $a !== '' && WAMessenger::windowOpen($a);
    $openB = $b !== '' && WAMessenger::windowOpen($b);
    if ($openA !== $openB) {
        return $openA ? $a : $b;
    }
    $lastA = $a === '' ? null : Capsule::table('mod_bbwa_inbound')->where('phone_number', $a)->max('received_at');
    $lastB = $b === '' ? null : Capsule::table('mod_bbwa_inbound')->where('phone_number', $b)->max('received_at');
    if ((string) $lastA === (string) $lastB) {
        return '';
    }
    return ((string) $lastA > (string) $lastB) ? $a : $b;
}

function bbwa_conversation_client($phone, $preferClientId = 0) {
    if ($preferClientId > 0) {
        $c = Capsule::table('tblclients')->where('id', $preferClientId)->first();
        if ($c && WAFilters::normalizePhone($c->phonenumber, $c->country, WAConfig::defaultCountryCode()) === (string) $phone) {
            return $c;
        }
    }
    return WALists::clientsByPhone()[$phone] ?? null;
}

/** Resolves the recipient of a conversation from a client id or a typed number. */
function bbwa_conversation_recipient($clientId, $number, $preferClientId = 0) {
    if ($clientId > 0) {
        $c = Capsule::table('tblclients')->where('id', $clientId)->first();
        if (!$c) {
            return [null, 'Client not found'];
        }
        // The dedicated WhatsApp field is what every automated message already addresses, so it is
        // the default here too. But a conversation is answered where the customer is talking: when
        // the other number holds the open 24-hour window, or simply the newer inbound message, the
        // page lands there instead, and the thread header links to the one it did not pick.
        [$account, $dedicated] = bbwa_client_numbers($c);
        $phone = $dedicated !== '' ? $dedicated : $account;
        if ($dedicated !== '' && $account !== '') {
            $live = bbwa_livelier_number($dedicated, $account);
            if ($live !== '') {
                $phone = $live;
            }
        }
        if (strlen($phone) < 7) {
            return [null, 'This client has no valid phone number'];
        }
        return [['id' => (int) $c->id, 'phone' => (string) $phone, 'firstname' => $c->firstname, 'lastname' => $c->lastname, 'company' => $c->companyname, 'email' => $c->email, 'language' => $c->language], null];
    }
    [$phone, $reason] = WAFilters::cleanUploadedNumberWithReason($number, WAConfig::defaultCountryCode());
    if ($phone === null) {
        return [null, 'Invalid number: ' . $reason];
    }
    $c = bbwa_conversation_client($phone, $preferClientId);
    return [[
        'id' => $c ? (int) $c->id : 0, 'phone' => (string) $phone, 'firstname' => $c->firstname ?? '', 'lastname' => $c->lastname ?? '',
        'company' => $c->companyname ?? '', 'email' => $c->email ?? '', 'language' => $c->language ?? '',
    ], null];
}

function bbwa_conversations_page($vars) {
    $base = bbwa_base_url('conversations');
    $notice = '';
    $number = preg_replace('/\D/', '', (string) ($_GET['number'] ?? ''));
    $clientId = (int) ($_GET['userid'] ?? 0);

    if (!$number && !empty($_GET['userid'])) {
        [$r] = bbwa_conversation_recipient($clientId, '');
        $number = $r['phone'] ?? '';
        if (!$number) {
            $notice = bbwa_alert(false, 'This client has no valid phone number');
        }
    }

    if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['op'])) {
        check_token('WHMCS.admin.default');
        if ($_POST['op'] === 'open') {
            [$recipient, $error] = bbwa_conversation_recipient((int) ($_POST['client_id'] ?? 0), (string) ($_POST['manual_number'] ?? ''));
            if ($error) {
                $notice = bbwa_alert(false, $error);
            } else {
                $number = $recipient['phone'];
                $clientId = (int) $recipient['id'];
            }
        } elseif ($_POST['op'] === 'send' && $number) {
            // the thread is already open on a normalised number (it may be a landline with WhatsApp) — no mobile-shape check here
            $c = bbwa_conversation_client($number, $clientId);
            $error = strlen($number) < 8 ? 'Invalid number' : null;
            $recipient = ['id' => $c ? (int) $c->id : 0, 'phone' => (string) $number, 'firstname' => $c->firstname ?? '', 'lastname' => $c->lastname ?? '',
                'company' => $c->companyname ?? '', 'email' => $c->email ?? '', 'language' => $c->language ?? ''];
            $type = array_key_exists($_POST['message_type'] ?? '', WAPrefs::TYPES) ? $_POST['message_type'] : 'support';
            if ($error) {
                $notice = bbwa_alert(false, $error);
            } elseif (!WAConfig::isConfigured()) {
                $notice = bbwa_alert(false, 'WhatsApp credentials are not configured');
            } elseif (($_POST['kind'] ?? '') === 'text') {
                $opts = ['type' => $type, 'source' => 'conversation'];
                if (!empty($_FILES['bbwa_media']['name']) && (int) ($_FILES['bbwa_media']['error'] ?? 4) !== UPLOAD_ERR_NO_FILE) {
                    $r = WAMessenger::sendMedia($recipient, $_FILES['bbwa_media'], bbwa_raw($_POST['message'] ?? ''), $opts);
                } else {
                    $r = WAMessenger::sendText($recipient, bbwa_raw($_POST['message'] ?? ''), $opts);
                }
                // a normal chat send: stay silent on success (no "Accepted by Meta" banner), show only problems
                $notice = ($r['outcome'] === 'sent') ? '' : bbwa_conversation_notice($r);
            } else {
                $template = WATemplates::findByKey(bbwa_raw($_POST['template_key'] ?? ''));
                if (!$template) {
                    $notice = bbwa_alert(false, 'Choose an approved template');
                } else {
                    // a media-header template can be filled by uploading a file instead of pasting a link
                    $sendIt = true;
                    if (!empty($_FILES['tpl_header_media_file']['name']) && (int) ($_FILES['tpl_header_media_file']['error'] ?? 4) === UPLOAD_ERR_OK) {
                        $stored = bbwa_store_header_image($_FILES['tpl_header_media_file']);
                        if (!empty($stored['success'])) {
                            $_POST['tpl_header_media'] = $stored['url'];
                        } else {
                            $notice = bbwa_alert(false, 'Header file: ' . $stored['error']);
                            $sendIt = false;
                        }
                    }
                    if ($sendIt) {
                        $r = WAMessenger::sendTemplate($recipient, $template, WATemplates::paramsFromPost($_POST, 'tpl'), ['type' => $type, 'source' => 'conversation']);
                        $notice = bbwa_conversation_notice($r);
                    }
                }
            }
        } elseif ($_POST['op'] === 'create_client' && $number) {
            [$notice, $newId] = bbwa_create_portal_client($number);
            if ($newId) {
                $clientId = $newId;
            }
        }
    }

    $html = $notice;
    if (!WAConfig::isConfigured()) {
        $html .= '<div class="alert alert-warning">Meta credentials are not set yet — <a href="' . bbwa_base_url('settings') . '">Settings</a></div>';
    }

    $agentOn = WAConfig::isOn('agent_enabled');
    $agentReady = WAConfig::hasSecret('ai_api_key');
    $html .= '<div id="bbwa-agent-bar" style="margin:0 0 12px;padding:10px 14px;border-radius:6px;border:1px solid '
          . ($agentOn ? '#b7e1b7;background:#eafaea' : '#e3e3e3;background:#f7f7f7') . ';display:flex;align-items:center;gap:12px;flex-wrap:wrap">'
          . '<span style="font-size:20px">🤖</span>'
          . '<div style="flex:1;min-width:200px"><strong>AI auto-reply agent</strong> '
          . '<span id="bbwa-agent-state" class="label label-' . ($agentOn ? 'success' : 'default') . '">' . ($agentOn ? 'ON' : 'OFF') . '</span>'
          . '<div class="text-muted" style="font-size:12px">' . ($agentOn ? 'Incoming messages are being answered automatically.' : 'Incoming messages are not answered automatically.')
          . ' <a href="' . bbwa_base_url('settings') . '">Edit knowledge &amp; settings</a></div></div>'
          . ($agentReady
                ? '<button type="button" id="bbwa-agent-btn" data-on="' . ($agentOn ? '1' : '0') . '" class="btn btn-sm btn-' . ($agentOn ? 'danger' : 'success') . '" onclick="bbwaAgentToggle()">' . ($agentOn ? 'Turn OFF' : 'Turn ON') . '</button>'
                : '<a href="' . bbwa_base_url('settings') . '" class="btn btn-sm btn-default">Set an API key first</a>')
          . '</div>'
          . '<script>function bbwaAgentToggle(){var btn=document.getElementById("bbwa-agent-btn");if(!btn)return;'
          . 'var tok=document.querySelector("form input[name=token]");var want=btn.getAttribute("data-on")==="1"?"0":"1";btn.disabled=true;'
          . 'var body=new URLSearchParams({bbwa_op:"agent_toggle",enabled:want,token:tok?tok.value:""});'
          . 'fetch(window.location.href.split("#")[0],{method:"POST",body:body,credentials:"same-origin",headers:{"X-Requested-With":"XMLHttpRequest"}})'
          . '.then(function(r){return r.json();}).then(function(d){btn.disabled=false;if(!d||!d.success){alert(d&&d.error?d.error:"Could not change the agent.");return;}'
          . 'var on=!!d.enabled;btn.setAttribute("data-on",on?"1":"0");btn.className="btn btn-sm btn-"+(on?"danger":"success");btn.textContent=on?"Turn OFF":"Turn ON";'
          . 'var st=document.getElementById("bbwa-agent-state");st.className="label label-"+(on?"success":"default");st.textContent=on?"ON":"OFF";'
          . 'var bar=document.getElementById("bbwa-agent-bar");bar.style.borderColor=on?"#b7e1b7":"#e3e3e3";bar.style.background=on?"#eafaea":"#f7f7f7";'
          . '}).catch(function(){btn.disabled=false;alert("Network error.");});}</script>';

    $html .= '<style>
    #bbwa-chat .bbwa-thread{background:#efeae2;border:1px solid #ddd;border-radius:4px;padding:14px;max-height:520px;overflow-y:auto}
    #bbwa-chat .bbwa-msg{max-width:72%;margin:0 0 10px;padding:8px 10px;border-radius:8px;white-space:pre-wrap;word-wrap:break-word;font-size:var(--bbwa-fs,13px);line-height:1.5;box-shadow:0 1px 1px rgba(0,0,0,.12);color:#111;clear:both}
    #bbwa-chat .bbwa-in{background:#fff;float:left}
    #bbwa-chat .bbwa-out{background:#d9fdd3;float:right}
    #bbwa-chat .bbwa-meta{display:block;font-size:11px;color:#667781;margin-top:4px;white-space:normal}
    #bbwa-chat .bbwa-threads a{display:block;padding:8px 10px;border-bottom:1px solid #eee;color:inherit;text-decoration:none}
    #bbwa-chat .bbwa-threads a:hover,#bbwa-chat .bbwa-threads a.active{background:#f0f7ff}
    #bbwa-chat .bbwa-clear{clear:both}
    </style>';

    $html .= '<div id="bbwa-chat" class="row"><div class="col-md-4">' . bbwa_conversation_starter($number) . '<div id="bbwa-threads-wrap">' . bbwa_conversation_threads($number) . '</div></div>'
          . '<div class="col-md-8" id="bbwa-thread-pane">' . ($number ? bbwa_conversation_thread($number, $clientId) : '<div class="alert alert-info">Pick a client, type a number, or open a conversation from the list.</div>') . '</div></div>';

    // New-inbound sound alert: poll every 12s; beep + toast + title flash on a newer message.
    $bbwaMaxInbound = (int) Capsule::table('mod_bbwa_inbound')->max('id');
    $html .= '<script>(function(){var last=' . $bbwaMaxInbound . ';var actx=null;'
        . 'function ea(){if(!actx){try{actx=new (window.AudioContext||window.webkitAudioContext)();}catch(e){}}if(actx&&actx.state==="suspended"){actx.resume();}}'
        . 'document.addEventListener("click",ea);document.addEventListener("keydown",ea);'
        . 'function beep(){ea();if(!actx)return;var t=actx.currentTime;function tone(f,s,e){var o=actx.createOscillator(),g=actx.createGain();o.type="sine";o.frequency.value=f;o.connect(g);g.connect(actx.destination);g.gain.setValueAtTime(0.0001,t+s);g.gain.exponentialRampToValueAtTime(0.3,t+s+0.02);g.gain.exponentialRampToValueAtTime(0.0001,t+e);o.start(t+s);o.stop(t+e+0.03);}tone(880,0,0.3);tone(1175,0.16,0.5);}'
        . 'function toast(m){var d=document.createElement("div");d.textContent=m;d.style.cssText="position:fixed;top:16px;right:16px;z-index:99999;background:#25d366;color:#fff;padding:10px 16px;border-radius:8px;box-shadow:0 4px 14px rgba(0,0,0,.25);font-size:14px";document.body.appendChild(d);setTimeout(function(){d.style.transition="opacity .5s";d.style.opacity="0";setTimeout(function(){d.remove();},500);},4500);}'
        . 'var ot=document.title,ft=null;function flash(){clearInterval(ft);var on=false,n=0;ft=setInterval(function(){document.title=on?ot:"\u25cf New message";on=!on;if(++n>10){clearInterval(ft);document.title=ot;}},700);}'
        . 'function tk(){var t=document.querySelector("form input[name=token]");return t?t.value:"";}'
        . 'function loc(){return window.location.href.split("#")[0];}function curNum(){try{return new URL(location.href).searchParams.get("number")||"";}catch(e){return "";}}function refreshList(lp){var w=document.getElementById("bbwa-threads-wrap");if(w){fetch(loc(),{method:"POST",body:new URLSearchParams({bbwa_op:"threads_list",number:curNum(),token:tk()}),credentials:"same-origin",headers:{"X-Requested-With":"XMLHttpRequest"}}).then(function(r){return r.text();}).then(function(h){if(h){w.innerHTML=h;}}).catch(function(){});}var cn=curNum();if(cn&&lp&&(""+lp).replace(/\D/g,"")===(""+cn).replace(/\D/g,"")&&window.bbwaLoadThread){try{window.bbwaLoadThread(cn,new URL(location.href).searchParams.get("userid")||0,false);}catch(e){}}}'
        . 'function halt(m){try{clearInterval(pollTimer);}catch(e){}if(document.getElementById("bbwa-halt"))return;var d=document.createElement("div");d.id="bbwa-halt";d.style.cssText="position:fixed;top:0;left:0;right:0;z-index:100000;background:#d64550;color:#fff;padding:12px 16px;text-align:center;font-size:14px;line-height:1.5";d.textContent=m;var b=document.createElement("button");b.textContent="Reload page";b.style.cssText="margin-left:12px;background:#fff;color:#d64550;border:0;border-radius:6px;padding:4px 12px;cursor:pointer";b.onclick=function(){location.reload();};d.appendChild(b);document.body.appendChild(d);}function poll(){fetch(window.location.href.split("#")[0],{method:"POST",body:new URLSearchParams({bbwa_op:"inbound_ping",token:tk()}),credentials:"same-origin",headers:{"X-Requested-With":"XMLHttpRequest"}}).then(function(r){return r.text();}).then(function(t){if(t.indexOf("Invalid CSRF Protection Token")>=0){halt("This page can no longer talk to the portal. Anything you send from it will NOT go out. Reload before sending.");return;}var d=null;try{d=JSON.parse(t);}catch(e){return;}if(d&&d.success&&d.max_id>last){last=d.max_id;beep();toast("New WhatsApp message");flash();refreshList(d.last_phone);}}).catch(function(){});}'
        . 'var pollTimer=setInterval(poll,5000);})();</script>';

    // SPA: switch threads and send plain text without a full page reload. Falls back to normal
    // navigation/submit on any error, so sending can never be lost.
    $html .= '<script>(function(){var pane=document.getElementById("bbwa-thread-pane");if(!pane)return;'
        . 'function tok(){var t=document.querySelector("form input[name=token]");return t?t.value:"";}'
        . 'function runScripts(root){root.querySelectorAll("script").forEach(function(old){var s=document.createElement("script");if(old.src){s.src=old.src;}else{s.textContent=old.textContent;}old.parentNode.replaceChild(s,old);});}'
        . 'function setActive(num){document.querySelectorAll(".bbwa-threads a").forEach(function(a){var h=a.getAttribute("href")||"";var m=h.match(/number=(\d+)/);a.classList.toggle("active",!!(m&&m[1]===num));});}'
        . 'window.bbwaLoadThread=loadThread;window.bbwaSetActive=setActive;'
        . 'function loadThread(num,uid,push){if(!num)return;pane.style.opacity="0.5";var body=new URLSearchParams({bbwa_op:"thread",number:num,userid:uid||0,token:tok()});fetch(window.location.href.split("#")[0],{method:"POST",body:body,credentials:"same-origin",headers:{"X-Requested-With":"XMLHttpRequest"}}).then(function(r){if(!r.ok)throw 0;return r.text();}).then(function(html){pane.innerHTML=html;runScripts(pane);pane.style.opacity="";setActive(num);if(push!==false){var u=new URL(window.location.href);u.searchParams.set("action","conversations");u.searchParams.set("number",num);if(uid){u.searchParams.set("userid",uid);}else{u.searchParams.delete("userid");}history.pushState({n:num},"",u.toString());}}).catch(function(){pane.style.opacity="";window.location.href="addonmodules.php?module=bigbang_whatsapp&action=conversations&number="+num+(uid?"&userid="+uid:"");});}'
        . 'document.addEventListener("click",function(ev){if(!ev.target.closest)return;var a=ev.target.closest(".bbwa-threads a");if(!a)return;var h=a.getAttribute("href")||"";var m=h.match(/number=(\d+)/);if(!m)return;ev.preventDefault();var um=h.match(/userid=(\d+)/);var b=a.querySelector("span.badge");if(b&&/25d366/.test(b.getAttribute("style")||"")){b.remove();}loadThread(m[1],um?um[1]:0,true);});'
        . 'document.addEventListener("submit",function(ev){var form=ev.target;if(!form||!pane.contains(form))return;var op=form.querySelector("input[name=op]");if(!op||op.value!=="send")return;var k=form.querySelector("input[name=kind]:checked");if(!k||k.value!=="text")return;var fe=form.querySelector("input[name=bbwa_media]");if(fe&&fe.files&&fe.files.length)return;var box=form.querySelector("textarea[name=message]");if(!box||!box.value.trim())return;ev.preventDefault();var act=form.getAttribute("action")||"";var nm=act.match(/number=(\d+)/);nm=nm?nm[1]:"";var um=act.match(/userid=(\d+)/);var uid=um?um[1]:0;var mt=form.querySelector("select[name=message_type]");mt=mt?mt.value:"support";var btn=form.querySelector("button.btn-success");if(btn)btn.disabled=true;var body=new URLSearchParams({bbwa_op:"send_text",number:nm,userid:uid,message:box.value,message_type:mt,token:tok()});fetch(window.location.href.split("#")[0],{method:"POST",body:body,credentials:"same-origin",headers:{"X-Requested-With":"XMLHttpRequest"}}).then(function(r){if(!r.ok)throw 0;return r.json();}).then(function(d){if(d&&d.success){if(d.html){pane.innerHTML=d.html;runScripts(pane);var nb=pane.querySelector("textarea[name=message]");if(nb){try{nb.focus();nb.selectionStart=nb.selectionEnd=nb.value.length;}catch(e){}}}else{loadThread(nm,uid,false);}}else{if(btn)btn.disabled=false;alert((d&&d.error)||"Could not send.");}}).catch(function(){if(btn)btn.disabled=false;try{form.submit();}catch(e){window.location.reload();}});},true);'
        . 'window.addEventListener("popstate",function(){var u=new URL(window.location.href);var num=u.searchParams.get("number");if(num){loadThread(num,u.searchParams.get("userid")||0,false);}});'
        . '})();</script>';
    return $html;
}

function bbwa_conversation_notice(array $r) {
    if ($r['outcome'] === 'sent') {
        return bbwa_alert(true, 'Accepted by Meta — delivery status will follow through the webhook');
    }
    return bbwa_alert(false, ($r['outcome'] === 'skipped' ? 'Not sent: ' : 'Meta rejected the message: ') . $r['error'] . (!empty($r['error_code']) ? ' (code ' . $r['error_code'] . ')' : ''));
}

function bbwa_conversation_starter($number) {
    $html = '<div class="panel panel-primary"><div class="panel-heading">Quick send</div><div class="panel-body"><form method="post" action="' . bbwa_base_url('conversations') . '">' . generate_token('WHMCS.admin.default')
          . '<input type="hidden" name="op" value="open">'
          . '<input type="text" class="form-control input-sm" placeholder="Search client name, company or number" oninput="bbwaFilterClients(this.value)" style="margin-bottom:6px">'
          . '<select name="client_id" id="bbwa-client-select" class="form-control" size="6"><option value="0">— no client: use the number below —</option>';
    foreach (WAFilters::clientChoices() as $c) {
        $html .= '<option value="' . $c['id'] . '">' . bbwa_h($c['label']) . '</option>';
    }
    $html .= '</select><input type="text" name="manual_number" class="form-control" placeholder="or type a number: 15551234567" style="margin:8px 0" value="">'
          . '<button class="btn btn-primary btn-block">Open conversation</button></form></div></div>'
          . '<script>function bbwaFilterClients(q){q=q.toLowerCase();var o=document.getElementById("bbwa-client-select").options;for(var i=1;i<o.length;i++){o[i].hidden=q!==""&&o[i].text.toLowerCase().indexOf(q)===-1&&!o[i].selected;}}</script>';
    return $html;
}

/** Timestamps are written by PHP in the server's own timezone; shown as they are, without the seconds. */
function bbwa_local_time($value) {
    $s = (string) $value;
    return $s === '' || strpos($s, '0000-00-00') === 0 ? '' : substr($s, 0, 16);
}

function bbwa_conversation_threads($active) {
    $threads = [];
    foreach (Capsule::table('mod_bbwa_inbound')->selectRaw('phone_number, MAX(received_at) as last_at, SUM(is_read = 0) as unread, MAX(profile_name) as profile_name')->groupBy('phone_number')->orderBy('last_at', 'desc')->limit(60)->get() as $r) {
        $threads[(string) $r->phone_number] = ['last' => $r->last_at, 'unread' => (int) $r->unread, 'name' => (string) $r->profile_name, 'inbound' => true];
    }
    foreach (Capsule::table('mod_bbwa_logs')->whereIn('source', ['conversation', 'direct', 'app_echo', 'history', 'ai_agent'])->whereIn('status', ['sent', 'delivered', 'read', 'failed'])->selectRaw('phone_number, MAX(sent_at) as last_at')->groupBy('phone_number')->orderBy('last_at', 'desc')->limit(60)->get() as $r) {
        $key = (string) $r->phone_number;
        if (!isset($threads[$key])) {
            $threads[$key] = ['last' => $r->last_at, 'unread' => 0, 'name' => '', 'inbound' => false];
        } elseif ($r->last_at > $threads[$key]['last']) {
            $threads[$key]['last'] = $r->last_at;
        }
    }
    uasort($threads, fn($a, $b) => strcmp($b['last'], $a['last']));
    $clients = $threads ? WALists::clientsByPhone() : [];

    $html = '<div class="panel panel-default"><div class="panel-heading">Conversations <span class="badge">' . count($threads) . '</span>'
          . '<button type="button" class="btn btn-xs btn-default pull-right" onclick="bbwaMarkAllRead(this)" title="Mark all conversations as read">✓ Mark all read</button>'
          . '</div><div class="bbwa-threads" style="max-height:420px;overflow-y:auto">';
    if (!$threads) {
        $html .= '<div class="panel-body text-muted">Nothing yet. Replies from customers appear here once the webhook is connected.</div>';
    }
    foreach ($threads as $phone => $t) {
        $c = $clients[$phone] ?? null;
        $name = $c ? trim($c->firstname . ' ' . $c->lastname) : $t['name'];
        $open = $t['inbound'] && WAMessenger::windowOpen($phone);
        $html .= '<a href="' . bbwa_base_url('conversations') . '&number=' . bbwa_h($phone) . '"' . ((string) $phone === (string) $active ? ' class="active"' : '') . '>'
              . '<strong>' . bbwa_h($name ?: '+' . $phone) . '</strong>' . ($t['unread'] ? ' <span class="badge" style="background:#25d366">' . $t['unread'] . '</span>' : '')
              . ($open ? ' <span class="label label-success">24h open</span>' : '')
              . '<br><small class="text-muted">+' . bbwa_h($phone) . ' · ' . bbwa_h(bbwa_local_time($t['last'])) . '</small></a>';
    }
    $html .= '</div></div>';
    $html .= '<script>function bbwaMarkAllRead(btn){if(!confirm("Mark all conversations as read?"))return;'
          . 'var tok=document.querySelector("form input[name=token]");btn.disabled=true;'
          . 'var body=new URLSearchParams({bbwa_op:"mark_all_read",token:tok?tok.value:""});'
          . 'fetch(window.location.href.split("#")[0],{method:"POST",body:body,credentials:"same-origin",headers:{"X-Requested-With":"XMLHttpRequest"}})'
          . '.then(function(r){return r.json();}).then(function(d){if(d&&d.success){window.location.reload();}else{btn.disabled=false;alert((d&&d.error)||"Failed");}})'
          . '.catch(function(){btn.disabled=false;alert("Network error");});}</script>';
    return $html;
}

function bbwa_contacts_card($payloadJson) {
    $d = json_decode((string) $payloadJson, true);
    $contacts = is_array($d) ? ($d['contacts'] ?? []) : [];
    if (!$contacts) { return bbwa_h('[contacts]'); }
    $out = '';
    foreach ($contacts as $c) {
        $name = (string) ($c['name']['formatted_name'] ?? $c['name']['first_name'] ?? 'Contact');
        $out .= '<div style="border:1px solid #cfe3d4;background:#f6fff9;border-radius:8px;padding:8px 10px;margin:2px 0;min-width:210px">'
             . '<div style="font-weight:600">👤 ' . bbwa_h($name) . '</div>';
        foreach (($c['phones'] ?? []) as $p) {
            $disp = (string) ($p['phone'] ?? '');
            $waid = preg_replace('/\D/', '', (string) ($p['wa_id'] ?? $p['phone'] ?? ''));
            $out .= '<div style="margin-top:5px" dir="ltr">📞 ' . bbwa_h($disp !== '' ? $disp : ('+' . $waid));
            if ($waid !== '') {
                $out .= ' &nbsp;<a href="' . bbwa_base_url('conversations') . '&number=' . bbwa_h($waid) . '" class="btn btn-xs btn-success" style="padding:1px 7px">💬 Open chat</a>'
                     . ' <a href="https://wa.me/' . bbwa_h($waid) . '" target="_blank" rel="noopener" class="btn btn-xs btn-default" style="padding:1px 7px">WhatsApp</a>';
            }
            $out .= '</div>';
        }
        $out .= '</div>';
    }
    return $out;
}

function bbwa_conversation_thread($number, $clientId = 0) {
    $number = (string) $number;
    Capsule::table('mod_bbwa_inbound')->where('phone_number', $number)->where('is_read', 0)->update(['is_read' => 1]);

    $client = bbwa_conversation_client($number, $clientId);
    $profile = Capsule::table('mod_bbwa_inbound')->where('phone_number', $number)->orderBy('id', 'desc')->value('profile_name');
    $expiry = WAMessenger::windowExpiry($number);
    $blacklisted = \BigbangWA\WABlacklist::isBlacklisted($number);

    $items = [];
    foreach (Capsule::table('mod_bbwa_inbound')->where('phone_number', $number)->orderBy('id', 'desc')->limit(100)->get() as $m) {
        $items[] = ['at' => $m->received_at, 'dir' => 'in', 'text' => $m->message_text, 'meta' => $m->message_type !== 'text' ? $m->message_type : '', 'id' => (int) $m->id, 'mtype' => (string) $m->message_type, 'payload' => (string) $m->payload_json];
    }
    foreach (Capsule::table('mod_bbwa_logs')->where('phone_number', $number)->orderBy('id', 'desc')->limit(100)->get() as $l) {
        $sourceLabel = $l->source === 'ai_agent' ? '🤖 AI agent' : $l->source;
        $meta = ($l->message_kind === 'template' ? 'template ' . $l->template_name . ' · ' : '') . $sourceLabel;
        $items[] = ['log_id' => (int) $l->id, 'at' => $l->sent_at, 'dir' => 'out', 'text' => $l->message_text ?: '[' . $l->template_name . ']', 'meta' => $meta, 'status' => $l->status, 'error' => trim($l->error_code . ' ' . $l->error_message), 'media_url' => (string) ($l->media_url ?? ''), 'media_type' => (string) ($l->media_type ?? '')];
    }
    usort($items, fn($a, $b) => strcmp((string) $a['at'], (string) $b['at']));

    $title = $client ? '<a href="clientssummary.php?userid=' . (int) $client->id . '">' . bbwa_h(trim($client->firstname . ' ' . $client->lastname)) . '</a>' . ($client->companyname ? ' <small>' . bbwa_h($client->companyname) . '</small>' : '') : bbwa_h($profile ?: 'Not a portal client');
    $html = '<h4 style="margin-top:0">' . $title . ' <small dir="ltr">+' . bbwa_h($number) . '</small> '
          . ($expiry ? '<span class="label label-success">24h window open until ' . bbwa_h(bbwa_local_time($expiry)) . '</span>' : '<span class="label label-default">24h window closed — template only</span>')
          . ($blacklisted ? ' <span class="label label-danger">blacklisted</span>' : '') . '</h4>';

    // The thread is keyed by phone, so a client's other number carries its own history. Say so and
    // link to it rather than letting the page look like the conversation was deleted. Only ever
    // this client's OWN other number — bbwa_client_numbers() drops one that belongs to somebody else.
    if ($client) {
        [$waAcc, $waDed] = bbwa_client_numbers($client);
        $waOther = $number === $waDed ? $waAcc : ($number === $waAcc ? $waDed : '');
        if ($waOther !== '' && $waOther !== $number) {
            $waOtherIn = (int) Capsule::table('mod_bbwa_inbound')->where('phone_number', $waOther)->count();
            $waOtherOut = (int) Capsule::table('mod_bbwa_logs')->where('phone_number', $waOther)
                ->whereIn('source', ['conversation', 'direct', 'app_echo', 'history', 'ai_agent'])
                ->whereIn('status', ['sent', 'delivered', 'read', 'failed'])->count();
            $waOtherTotal = $waOtherIn + $waOtherOut;
            $waOtherLink = '<a href="' . bbwa_base_url('conversations') . '&number=' . bbwa_h($waOther) . '&userid=' . (int) $client->id . '">'
                         . '<span dir="ltr">+' . bbwa_h($waOther) . '</span></a>';
            $html .= '<div class="alert alert-info" style="padding:6px 10px;margin:0 0 10px">'
                   . ($waOtherTotal > 0
                        ? 'This client also has ' . $waOtherLink . ' with ' . $waOtherTotal . ' message' . ($waOtherTotal === 1 ? '' : 's') . ' on it.'
                        : 'This client also has ' . $waOtherLink . ', with no messages on it yet.')
                   . '</div>';
        }
    }

    // Per-customer AI auto-reply override: force the agent on or off for THIS number, or leave it on
    // "Default" to follow the global switch. Lets the owner answer one customer automatically while
    // the global agent is off, or mute the agent for one customer while it is globally on.
    $globalOn = \BigbangWA\WAConfig::isOn('agent_enabled');
    $apiReady = \BigbangWA\WAConfig::hasSecret('ai_api_key');
    $uMode = \BigbangWA\WAAgent::agentModeFor($number); // '' | 'on' | 'off'
    $eff = $uMode !== '' ? $uMode : ($globalOn ? 'on' : 'off');
    $uBtn = function ($val, $label) use ($uMode) {
        $active = ($uMode === $val);
        return '<button type="button" class="btn btn-' . ($active ? 'primary' : 'default') . '" data-mode="' . bbwa_h($val) . '"'
             . ' onclick="bbwaUserAgent(this,\'' . bbwa_h($val) . '\')">' . $label . '</button>';
    };
    $effBadge = '<span id="bbwa-uagent-eff" class="label label-' . ($eff === 'on' ? 'success' : 'default') . '">'
              . ($eff === 'on' ? 'replying automatically' : 'not replying — you handle it') . '</span>';
    if ($apiReady) {
        $html .= '<div id="bbwa-uagent" data-phone="' . bbwa_h($number) . '" data-global="' . ($globalOn ? 'on' : 'off') . '" style="margin:0 0 12px;padding:9px 11px;background:#f6f8fa;border:1px solid #e1e4e8;border-radius:6px;display:flex;align-items:center;gap:10px;flex-wrap:wrap">'
              . '<span><i class="fas fa-robot"></i> <b>AI auto-reply for this customer</b> ' . $effBadge . '</span>'
              . '<div class="btn-group btn-group-xs" role="group" aria-label="Per-customer agent" style="margin-inline-start:auto">'
              . $uBtn('', 'Default (' . ($globalOn ? 'on' : 'off') . ')')
              . $uBtn('on', 'On')
              . $uBtn('off', 'Off')
              . '</div></div>';
    }

    if (!$client && strlen($number) >= 8) {
        $html .= '<form method="post" action="' . bbwa_base_url('conversations') . '&number=' . bbwa_h($number) . '" style="margin:-6px 0 12px">' . generate_token('WHMCS.admin.default')
              . '<input type="hidden" name="op" value="create_client">'
              . '<button class="btn btn-xs btn-primary" onclick="return confirm(\'Create a portal client from this WhatsApp number?\')"><i class="fas fa-user-plus"></i> Create portal client from this number</button>'
              . ' <small class="text-muted">adds a WHMCS client with this number' . ($profile ? ' and the name “' . bbwa_h($profile) . '”' : '') . ' (no welcome message is sent)</small></form>';
    }

    // Guest-ticket link suggestion: if the customer pasted a ticket number that is an unassigned
    // guest ticket (userid=0), flag it here so an admin can review and associate it. Read-only.
    $gtix = [];
    $seenMask = [];
    foreach ($items as $it) {
        if (($it['dir'] ?? '') !== 'in') { continue; }
        if (preg_match_all('/(?<![A-Za-z0-9+])([A-Za-z]{2,4}-\d{5,}|\d{6})(?![A-Za-z0-9])/', (string) $it['text'], $mm)) {
            foreach ($mm[1] as $mk) {
                $mk = strtoupper($mk);
                if (isset($seenMask[$mk])) { continue; }
                $seenMask[$mk] = 1;
                $t = Capsule::table('tbltickets')->where('tid', $mk)->first(['id', 'tid', 'title', 'email', 'status', 'userid']);
                if ($t && (int) $t->userid === 0) { $gtix[] = $t; }
            }
        }
    }
    if ($gtix) {
        $rows = '';
        foreach ($gtix as $t) {
            $rows .= '<li style="margin:3px 0">#' . bbwa_h($t->tid) . ' <b>' . bbwa_h(trim(html_entity_decode((string) $t->title, ENT_QUOTES, 'UTF-8'))) . '</b> &mdash; '
                   . '<span dir="ltr">' . bbwa_h((string) $t->email) . '</span> <span class="label label-default">' . bbwa_h((string) $t->status) . '</span> '
                   . '<a class="btn btn-xs btn-default" href="supporttickets.php?action=view&amp;id=' . (int) $t->id . '" target="_blank"><i class="fas fa-up-right-from-square"></i> Open ticket</a></li>';
        }
        $html .= '<div class="alert alert-warning" style="padding:10px 12px;margin:0 0 12px">'
               . '<b><i class="fas fa-link"></i> Guest ticket referenced &mdash; not linked to an account</b>'
               . '<ul style="margin:6px 0 4px;padding-inline-start:20px">' . $rows . '</ul>'
               . '<small class="text-muted">If this is the same person, open the ticket and associate it with their client account. </small></div>';
    }
    $html .= '<div style="text-align:right;margin:0 0 6px">'
          . '<div class="btn-group btn-group-xs" role="group" aria-label="Text size">'
          . '<button type="button" class="btn btn-default" onclick="bbwaFont(-1)" title="Smaller text" style="font-size:11px">A-</button>'
          . '<button type="button" class="btn btn-default" onclick="bbwaFont(0)" title="Reset text size">A</button>'
          . '<button type="button" class="btn btn-default" onclick="bbwaFont(1)" title="Larger text" style="font-size:16px">A+</button>'
          . '</div></div>';
    $html .= '<div class="bbwa-thread" id="bbwa-thread">';
    if (!$items) {
        $html .= '<p class="text-muted text-center" style="margin:30px 0">No messages with this number yet.</p>';
    }
    foreach ($items as $i) {
        $body = bbwa_h($i['text']);
        if (($i['dir'] ?? '') === 'in' && !empty($i['id']) && in_array($i['mtype'] ?? '', ['audio', 'image', 'video', 'document'], true)) {
            $src = bbwa_base_url('conversations') . '&media=' . (int) $i['id'];
            if ($i['mtype'] === 'audio') {
                $body = '<audio controls preload="none" style="max-width:250px;vertical-align:middle"><source src="' . $src . '"></audio>';
            } elseif ($i['mtype'] === 'image') {
                $body = '<a href="' . $src . '" target="_blank"><img src="' . $src . '" loading="lazy" style="max-width:240px;max-height:240px;border-radius:6px;display:block"></a>';
            } elseif ($i['mtype'] === 'video') {
                $body = '<video controls preload="none" style="max-width:260px;border-radius:6px"><source src="' . $src . '"></video>';
            } else {
                $body = '<a href="' . $src . '" target="_blank" class="btn btn-xs btn-default">⬇ ' . bbwa_h($i['text'] ?: 'document') . '</a>';
            }
        } elseif (($i['dir'] ?? '') === 'in' && ($i['mtype'] ?? '') === 'contacts') {
            $body = bbwa_contacts_card($i['payload'] ?? '');
        } elseif (($i['dir'] ?? '') === 'out' && !empty($i['media_url']) && in_array($i['media_type'] ?? '', ['audio', 'image', 'video', 'document'], true)) {
            $src = strpos($i['media_url'], 'meta:') === 0
                ? bbwa_base_url('conversations') . '&media=' . (int) $i['log_id'] . '&dir=out'
                : bbwa_h($i['media_url']);
            $mt = $i['media_type'];
            if ($mt === 'audio') {
                $body = '<audio controls preload="none" style="max-width:250px;vertical-align:middle"><source src="' . $src . '"></audio>';
            } elseif ($mt === 'image') {
                $body = '<a href="' . $src . '" target="_blank"><img src="' . $src . '" loading="lazy" style="max-width:240px;max-height:240px;border-radius:6px;display:block"></a>';
            } elseif ($mt === 'video') {
                $body = '<video controls preload="none" style="max-width:260px;border-radius:6px"><source src="' . $src . '"></video>';
            } else {
                $body = '<a href="' . $src . '" target="_blank" class="btn btn-xs btn-default">⬇ ' . bbwa_h($i['text'] ?: 'document') . '</a>';
            }
            $cap = (string) $i['text'];
            if ($cap !== '' && !($cap[0] === '[' && substr($cap, -1) === ']')) {
                $body .= '<div style="margin-top:4px">' . bbwa_h($cap) . '</div>';
            }
        }
        $html .= '<div class="bbwa-msg bbwa-' . $i['dir'] . '" dir="auto">' . $body
              . '<span class="bbwa-meta" dir="ltr">' . bbwa_h(bbwa_local_time($i['at'])) . ($i['meta'] ? ' · ' . bbwa_h($i['meta']) : '')
              . ($i['dir'] === 'out' ? ' · ' . bbwa_log_badge($i['status']) . ($i['error'] !== '' && in_array($i['status'], ['failed', 'skipped'], true) ? ' <span class="text-danger">' . bbwa_h($i['error']) . '</span>' : '') : '') . '</span></div>';
    }
    $html .= '<div class="bbwa-clear"></div></div>';

    $templates = WATemplates::all(true);
    $html .= '<form method="post" enctype="multipart/form-data" action="' . bbwa_base_url('conversations') . '&number=' . bbwa_h($number) . ($client ? '&userid=' . (int) $client->id : '') . '" style="margin-top:12px">' . generate_token('WHMCS.admin.default') . '<input type="hidden" name="op" value="send">';
    $html .= '<div class="panel panel-default"><div class="panel-body">';
    $html .= '<label class="radio-inline"><input type="radio" name="kind" value="text"' . ($expiry ? ' checked' : ' disabled') . ' onchange="bbwaKind()"> Free text' . ($expiry ? '' : ' <small class="text-muted">(only inside the 24h window)</small>') . '</label> '
          . '<label class="radio-inline"><input type="radio" name="kind" value="template"' . ($expiry ? '' : ' checked') . ' onchange="bbwaKind()"> Template</label>'
          . '<span class="pull-right form-inline">Preference type <select name="message_type" class="form-control input-sm">';
    foreach (WAPrefs::TYPES as $key => $label) {
        $html .= '<option value="' . $key . '"' . ($key === 'support' ? ' selected' : '') . '>' . $label . '</option>';
    }
    $html .= '</select></span>';
    $html .= '<div id="bbwa-kind-text" style="margin-top:10px"><textarea name="message" class="form-control" rows="3" dir="auto" placeholder="Type a message…"></textarea>'
          . '<div style="margin-top:8px;display:flex;align-items:center;gap:10px;flex-wrap:wrap">'
          . '<div class="btn-group"><button type="button" class="btn btn-primary btn-sm dropdown-toggle" style="margin:0" data-toggle="dropdown"><i class="fas fa-wand-magic-sparkles"></i> Help me write <span class="caret"></span></button>'
          . '<ul class="dropdown-menu">'
          . '<li><a href="#" onclick="return bbwaAI(\'improve\')">Improve writing</a></li>'
          . '<li><a href="#" onclick="return bbwaAI(\'fix\')">Fix spelling &amp; grammar</a></li>'
          . '<li><a href="#" onclick="return bbwaAI(\'formal\')">More formal</a></li>'
          . '<li><a href="#" onclick="return bbwaAI(\'friendly\')">More friendly</a></li>'
          . '<li><a href="#" onclick="return bbwaAI(\'shorten\')">Shorten</a></li>'
          . '<li><a href="#" onclick="return bbwaAI(\'expand\')">Expand</a></li>'
          . '<li class="divider"></li>'
          . '<li><a href="#" onclick="return bbwaAI(\'ar\')">Translate to Arabic</a></li>'
          . '<li><a href="#" onclick="return bbwaAI(\'en\')">Translate to English</a></li>'
          . '</ul></div>'
          . '<span id="bbwa-ai-status" class="text-muted" style="font-size:12px"></span>'
          . '<a href="#" id="bbwa-ai-undo" onclick="return bbwaAIUndo()" style="display:none;font-size:12px">undo</a>'
          . '<span id="bbwa-emoji-wrap" style="position:relative;display:inline-block">'
          . '<button type="button" id="bbwa-emoji-btn" class="btn btn-default btn-sm" style="margin:0" title="Insert emoji" onclick="bbwaEmojiToggle(event)">😊</button>'
          . '<div id="bbwa-emoji-panel" style="display:none;position:absolute;z-index:2000;bottom:40px;left:0;width:272px;max-height:210px;overflow:auto;background:#fff;border:1px solid #ccc;border-radius:8px;box-shadow:0 3px 12px rgba(0,0,0,.22);padding:8px;line-height:1.9"></div>'
          . '</span>'
          . '<button type="button" id="bbwa-rec-btn" class="btn btn-default btn-sm" style="margin:0" onclick="bbwaRecToggle()"><i class="fas fa-microphone"></i> Record voice</button>'
          . '<button type="button" id="bbwa-rec-cancel" class="btn btn-link btn-sm" style="margin:0;display:none;color:#a94442" onclick="bbwaRecCancel()">cancel</button>'
          . '<span id="bbwa-rec-time" class="text-muted" style="display:none;font-size:12px;font-variant-numeric:tabular-nums">0:00</span>'
          . '<span class="text-muted" style="font-size:12px">or</span>'
          . '<label class="btn btn-default btn-sm" style="margin:0;cursor:pointer"><i class="fas fa-paperclip"></i> Attach image / video / file'
          . '<input type="file" name="bbwa_media" style="display:none" accept="image/*,video/*,audio/*,application/pdf,.doc,.docx,.xls,.xlsx,.ppt,.pptx,.txt,.zip,.csv" onchange="bbwaPickedFile(this)"></label>'
          . '<span id="bbwa-file-name" class="text-muted" style="font-size:12px"></span>'
          . '<a href="#" id="bbwa-file-clear" onclick="bbwaClearFile();return false" style="display:none;font-size:12px">remove</a>'
          . '</div>'
          . '<audio id="bbwa-rec-preview" controls style="display:none;margin-top:8px;height:34px;max-width:320px"></audio>'
          . '<p class="help-block">Placeholders: <code>{firstname}</code> <code>{name}</code> <code>{company}</code>. '
          . '<b>Enter</b> sends · <b>Shift+Enter</b> for a new line. Press <b>Record voice</b> to record a voice message, then Send. '
          . 'When a file is attached, the text above is sent as its caption (image/video/document). Limits: image 5MB, audio/video 16MB, document 100MB.</p></div>';
    $html .= '<div id="bbwa-kind-template" style="margin-top:10px"><select name="template_key" id="bbwa-chat-template" class="form-control" style="margin-bottom:8px">' . bbwa_template_options($templates) . '</select><div id="bbwa-chat-vars"></div>'
          . (!$templates ? '<p class="text-muted">No approved templates cached — refresh the <a href="' . bbwa_base_url('templates') . '">Templates</a> tab.</p>' : '') . '</div>';
    $html .= '<div style="margin-top:10px"><button class="btn btn-success">Send</button></div>';
    $html .= '</div></div></form>';

    $html .= bbwa_template_script($templates) . '<script>
    bbwaTemplateForm("bbwa-chat-template", "bbwa-chat-vars", "tpl", {});
    function bbwaKind() {
        var kind = document.querySelector("input[name=kind]:checked").value;
        document.getElementById("bbwa-kind-text").style.display = kind === "text" ? "" : "none";
        document.getElementById("bbwa-kind-template").style.display = kind === "template" ? "" : "none";
    }
    bbwaKind();
    function bbwaPickedFile(input) {
        var f = input.files && input.files[0];
        var label = document.getElementById("bbwa-file-name");
        var clear = document.getElementById("bbwa-file-clear");
        if (f) {
            label.textContent = f.name + " (" + Math.ceil(f.size/1024) + " KB)";
            clear.style.display = "";
        } else {
            label.textContent = ""; clear.style.display = "none";
        }
    }
    function bbwaClearFile() {
        var input = document.querySelector("input[name=bbwa_media]");
        if (input) { input.value = ""; }
        document.getElementById("bbwa-file-name").textContent = "";
        document.getElementById("bbwa-file-clear").style.display = "none";
        var pv = document.getElementById("bbwa-rec-preview");
        if (pv) { try { pv.pause(); } catch (e) {} pv.removeAttribute("src"); pv.style.display = "none"; }
    }
    var bbwaRec = { mr: null, chunks: [], stream: null, t0: 0, timer: null, mime: "", cancel: false };
    function bbwaRecPickMime() {
        var cands = ["audio/webm;codecs=opus", "audio/webm", "audio/ogg;codecs=opus", "audio/mp4"];
        for (var i = 0; i < cands.length; i++) { if (window.MediaRecorder && MediaRecorder.isTypeSupported(cands[i])) { return cands[i]; } }
        return "";
    }
    function bbwaRecFmt(s) { var m = Math.floor(s / 60), ss = s % 60; return m + ":" + (ss < 10 ? "0" : "") + ss; }
    function bbwaRecTick() {
        var s = Math.floor((Date.now() - bbwaRec.t0) / 1000);
        document.getElementById("bbwa-rec-time").textContent = bbwaRecFmt(s);
        if (s >= 300) { bbwaRecStop(); }
    }
    function bbwaRecToggle() {
        if (bbwaRec.mr && bbwaRec.mr.state === "recording") { bbwaRecStop(); return; }
        if (!navigator.mediaDevices || !window.MediaRecorder) { alert("This browser cannot record audio."); return; }
        navigator.mediaDevices.getUserMedia({ audio: { channelCount: 1, echoCancellation: true, noiseSuppression: true } }).then(function (stream) {
            bbwaRec.stream = stream; bbwaRec.chunks = []; bbwaRec.cancel = false; bbwaRec.mime = bbwaRecPickMime();
            bbwaRec.mr = new MediaRecorder(stream, bbwaRec.mime ? { mimeType: bbwaRec.mime } : undefined);
            bbwaRec.mr.ondataavailable = function (e) { if (e.data && e.data.size) { bbwaRec.chunks.push(e.data); } };
            bbwaRec.mr.onstop = bbwaRecSave;
            bbwaRec.mr.start();
            bbwaRec.t0 = Date.now();
            var tEl = document.getElementById("bbwa-rec-time"); tEl.style.display = ""; tEl.textContent = "0:00";
            document.getElementById("bbwa-rec-cancel").style.display = "";
            var b = document.getElementById("bbwa-rec-btn"); b.innerHTML = "<i class=\'fas fa-stop\'></i> Stop"; b.className = "btn btn-danger btn-sm";
            bbwaRec.timer = setInterval(bbwaRecTick, 1000);
        }).catch(function (err) { alert("Microphone access was denied or is unavailable."); });
    }
    function bbwaRecCleanupUi() {
        if (bbwaRec.timer) { clearInterval(bbwaRec.timer); bbwaRec.timer = null; }
        document.getElementById("bbwa-rec-cancel").style.display = "none";
        var b = document.getElementById("bbwa-rec-btn"); b.innerHTML = "<i class=\'fas fa-microphone\'></i> Record voice"; b.className = "btn btn-default btn-sm";
        if (bbwaRec.stream) { bbwaRec.stream.getTracks().forEach(function (t) { t.stop(); }); bbwaRec.stream = null; }
    }
    function bbwaRecStop() { if (bbwaRec.mr && bbwaRec.mr.state === "recording") { bbwaRec.cancel = false; bbwaRec.mr.stop(); } }
    function bbwaRecCancel() {
        if (bbwaRec.mr && bbwaRec.mr.state === "recording") { bbwaRec.cancel = true; bbwaRec.mr.stop(); }
        else { bbwaRecCleanupUi(); document.getElementById("bbwa-rec-time").style.display = "none"; }
    }
    function bbwaRecSave() {
        bbwaRecCleanupUi();
        document.getElementById("bbwa-rec-time").style.display = "none";
        var chunks = bbwaRec.chunks; bbwaRec.chunks = [];
        if (bbwaRec.cancel) { return; }
        var type = (bbwaRec.mime || "audio/webm").split(";")[0];
        var ext = type.indexOf("ogg") >= 0 ? "ogg" : (type.indexOf("mp4") >= 0 ? "m4a" : "webm");
        var blob = new Blob(chunks, { type: type });
        if (!blob.size) { return; }
        var file = new File([blob], "voice-message." + ext, { type: type });
        try {
            var dt = new DataTransfer(); dt.items.add(file);
            var input = document.querySelector("input[name=bbwa_media]"); input.files = dt.files;
            bbwaPickedFile(input);
        } catch (e) { alert("Could not attach the recording in this browser."); return; }
        var pv = document.getElementById("bbwa-rec-preview"); pv.src = URL.createObjectURL(blob); pv.style.display = "";
    }
    var bbwaAIprev = null;
    function bbwaAI(mode) {
        var box = document.querySelector("textarea[name=message]");
        if (!box) { return false; }
        var text = (box.value || "").trim();
        if (!text) { alert("Write a draft first, then let the assistant improve it."); return false; }
        var status = document.getElementById("bbwa-ai-status");
        status.textContent = "✨ working…";
        var tok = document.querySelector("form input[name=token]");
        var body = new URLSearchParams({bbwa_op: "ai_rewrite", mode: mode, text: text, token: tok ? tok.value : ""});
        fetch(window.location.href.split("#")[0], {method: "POST", body: body, credentials: "same-origin", headers: {"X-Requested-With": "XMLHttpRequest"}})
            .then(function (r) { return r.json(); })
            .then(function (d) {
                if (d && d.success) {
                    bbwaAIprev = box.value;
                    box.value = d.text;
                    status.textContent = "✓ updated";
                    document.getElementById("bbwa-ai-undo").style.display = "";
                    box.focus();
                } else {
                    status.textContent = "";
                    alert((d && d.error) ? d.error : "Could not improve the text.");
                }
            })
            .catch(function () { status.textContent = ""; alert("Network error contacting the writing assistant."); });
        return false;
    }
    function bbwaAIUndo() {
        var box = document.querySelector("textarea[name=message]");
        if (box && bbwaAIprev !== null) { box.value = bbwaAIprev; bbwaAIprev = null; }
        document.getElementById("bbwa-ai-undo").style.display = "none";
        document.getElementById("bbwa-ai-status").textContent = "";
        return false;
    }
    var bbwaEmojis = "😀 😁 😊 🙂 😉 😍 🤗 😅 😂 🥳 😎 🤔 🙏 👍 👌 👏 🙌 💪 🤝 👋 🫶 🔥 ✅ ✔️ ❌ ⭐ 🌟 ✨ 💯 ❤️ 🧡 💛 💚 💙 💜 🎉 🎊 🎁 📞 📱 💬 📧 ✉️ 📩 🔔 ⏰ 📅 💳 💰 🛒 🌐 🔒 🔑 🚀 📝 📌 ℹ️ ⚠️ 👉 💡".split(" ");
    function bbwaEmojiFill(){
        var p=document.getElementById("bbwa-emoji-panel"); if(!p||p.getAttribute("data-filled")) return;
        for(var i=0;i<bbwaEmojis.length;i++){
            var el=document.createElement("span");
            el.textContent=bbwaEmojis[i];
            el.style.cssText="cursor:pointer;display:inline-block;width:30px;height:30px;text-align:center;font-size:20px;border-radius:5px";
            el.onmouseover=function(){this.style.background="#eee";};
            el.onmouseout=function(){this.style.background="";};
            el.onclick=function(){bbwaInsertEmoji(this.textContent);};
            p.appendChild(el);
        }
        p.setAttribute("data-filled","1");
    }
    function bbwaEmojiToggle(ev){ if(ev){ev.stopPropagation();} var p=document.getElementById("bbwa-emoji-panel"); if(!p) return; bbwaEmojiFill(); p.style.display=(p.style.display==="block")?"none":"block"; }
    function bbwaInsertEmoji(ch){ var box=document.querySelector("textarea[name=message]"); if(!box) return; var a=box.selectionStart||0,b=box.selectionEnd||0; box.value=box.value.slice(0,a)+ch+box.value.slice(b); box.selectionStart=box.selectionEnd=a+ch.length; box.focus(); }
    document.addEventListener("click", function(ev){ var w=document.getElementById("bbwa-emoji-wrap"), p=document.getElementById("bbwa-emoji-panel"); if(p&&w&&!w.contains(ev.target)){ p.style.display="none"; } });
    var bbwaMsgBox = document.querySelector("textarea[name=message]");
    if (bbwaMsgBox) {
        bbwaMsgBox.addEventListener("keydown", function (e) {
            if (e.key === "Enter" && !e.shiftKey && !e.isComposing) {
                e.preventDefault();
                if (this.form.requestSubmit) { this.form.requestSubmit(); } else { this.form.submit(); }
            }
        });
    }
    function bbwaFont(d){var min=11,max=24,def=13;var v=parseInt(localStorage.getItem("bbwa_fs"))||def;v=(d===0)?def:v+d;if(v<min)v=min;if(v>max)v=max;try{localStorage.setItem("bbwa_fs",v);}catch(e){}var t=document.getElementById("bbwa-thread");if(t){t.style.setProperty("--bbwa-fs",v+"px");}}
    function bbwaUserAgent(btn,mode){var box=document.getElementById("bbwa-uagent");if(!box||btn.disabled)return;var phone=box.getAttribute("data-phone")||"";var tok=document.querySelector("form input[name=token]");var grp=box.querySelectorAll("button[data-mode]");grp.forEach(function(b){b.disabled=true;});
        var body=new URLSearchParams({bbwa_op:"agent_user_toggle",phone:phone,mode:mode,token:tok?tok.value:""});
        fetch(window.location.href.split("#")[0],{method:"POST",body:body,credentials:"same-origin",headers:{"X-Requested-With":"XMLHttpRequest"}})
        .then(function(r){return r.json();}).then(function(d){grp.forEach(function(b){b.disabled=false;});if(!d||!d.success){alert(d&&d.error?d.error:"Could not change the agent for this customer.");return;}
            var m=d.mode||"";grp.forEach(function(b){var on=(b.getAttribute("data-mode")===m);b.className="btn btn-"+(on?"primary":"default");});
            var glob=box.getAttribute("data-global")==="on";var eff=(m==="")?glob:(m==="on");var e=document.getElementById("bbwa-uagent-eff");if(e){e.className="label label-"+(eff?"success":"default");e.textContent=eff?"replying automatically":"not replying — you handle it";}
        }).catch(function(){grp.forEach(function(b){b.disabled=false;});alert("Network error.");});}
    try{var _bbwaFs=parseInt(localStorage.getItem("bbwa_fs"));if(_bbwaFs){var _bt=document.getElementById("bbwa-thread");if(_bt){_bt.style.setProperty("--bbwa-fs",_bbwaFs+"px");}}}catch(e){}
    var bbwaThread = document.getElementById("bbwa-thread"); bbwaThread.scrollTop = bbwaThread.scrollHeight;
    </script>';
    return $html;
}
