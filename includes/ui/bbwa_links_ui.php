<?php
/**
 * BIGBANG WhatsApp - clickable links inside chat messages.
 *
 * Display only: no database access, no sending.
 * Only http/https links are created, and message text is never treated as HTML.
 */

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

add_hook('AdminAreaFooterOutput', 1, function ($vars) {
    $module = isset($_GET['module']) && is_string($_GET['module']) ? $_GET['module'] : '';
    if ($module !== 'bigbang_whatsapp') {
        return '';
    }

    return <<<'BBWAHTML'
<script>
(function(){
'use strict';
var root=document.getElementById('bbwa-chat');
if(window.__bbwaLnk||!root)return;window.__bbwaLnk=1;
var st=document.createElement('style');st.textContent='#bbwa-chat a.bbwa-link{color:#0b63c5;text-decoration:underline;overflow-wrap:anywhere;unicode-bidi:isolate}#bbwa-chat a.bbwa-link:hover{color:#084a94}';document.head.appendChild(st);
var RX=/(?:https?:\/\/|www\.)[^\s<>"'\u060C\u061B]+|(?<![@\w.\/-])(?:[a-z0-9-]+\.)+(?:com|net|org|io|co|me|app|cloud|dev|shop|store|online)(?![\w.-]*@)(?![a-z0-9-])(?:\/[^\s<>"'\u060C\u061B]*)?/gi;
function links(m){
 if(m.dataset.bbwaLnk)return;m.dataset.bbwaLnk='1';
 var w=document.createTreeWalker(m,NodeFilter.SHOW_TEXT),a=[],n;
 while(n=w.nextNode())if(!n.parentElement.closest('a,button,.bbwa-meta'))a.push(n);
 a.forEach(function(n){
  var s=n.nodeValue,f=document.createDocumentFragment(),p=0,hit=false;
  s.replace(RX,function(u){
   var i=arguments[arguments.length-2],t=u.replace(/[.,;:!?*_~\u061F\u200e\u200f\u2026\]}]+$/,'');
   if(/\)$/.test(t)&&t.indexOf('(')<0)t=t.replace(/\)+$/,'');
   var h=/^https?:\/\//i.test(t)?t:'https://'+t;
   try{new URL(h)}catch(e){return u}
   f.appendChild(document.createTextNode(s.slice(p,i)));
   var l=document.createElement('a');l.className='bbwa-link';l.dir='ltr';l.href=h;l.target='_blank';l.rel='noopener noreferrer';l.textContent=t;f.appendChild(l);
   p=i+t.length;hit=true;return u});
  if(hit){f.appendChild(document.createTextNode(s.slice(p)));n.replaceWith(f)}
 });
}
function run(){root.querySelectorAll('.bbwa-msg:not([data-bbwa-lnk])').forEach(function(m){try{links(m)}catch(e){}})}
run();
new MutationObserver(run).observe(root,{childList:true,subtree:true});
})();
</script>
BBWAHTML;
});
