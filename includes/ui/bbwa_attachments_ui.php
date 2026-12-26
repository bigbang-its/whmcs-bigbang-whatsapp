<?php
/**
 * BIGBANG WhatsApp - attachment display in Conversations.
 *
 * Display only: no database access, no sending.
 * Loads only on the BIGBANG WhatsApp addon page in the admin area.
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
if(window.__bbwaAtt)return;window.__bbwaAtt=1;
var css=`
#bbwa-chat .bbwa-msg.bbwa-has-att{padding:5px 5px 7px;max-width:min(340px,88%)}
#bbwa-chat .bbwa-has-att>.bbwa-meta{padding:0 5px}
#bbwa-chat a.bbwa-file{display:flex;align-items:center;gap:10px;width:310px;max-width:100%;box-sizing:border-box;padding:10px;border-radius:6px;background:rgba(0,0,0,.045);color:#111;text-decoration:none;white-space:normal;direction:ltr;text-align:left;transition:background .15s}
#bbwa-chat a.bbwa-file:hover,#bbwa-chat a.bbwa-file:focus{background:rgba(0,0,0,.09)}
#bbwa-chat a.bbwa-file:focus-visible{outline:2px solid #1a4d80}
#bbwa-chat .bbwa-file-ic{flex:0 0 38px;height:46px;border-radius:5px;color:#fff;font-size:10px;font-weight:700;display:flex;align-items:flex-end;justify-content:center;padding-bottom:6px;box-sizing:border-box;clip-path:polygon(0 0,70% 0,100% 24%,100% 100%,0 100%)}
#bbwa-chat .bbwa-file-tx{flex:1 1 auto;min-width:0}
#bbwa-chat .bbwa-file-nm{display:-webkit-box;-webkit-line-clamp:2;-webkit-box-orient:vertical;overflow:hidden;overflow-wrap:anywhere;font-size:13px;font-weight:600;line-height:1.35}
#bbwa-chat .bbwa-file-ty{display:block;font-size:11px;color:#667781;margin-top:2px}
#bbwa-chat .bbwa-file-dl{flex:0 0 30px;height:30px;border-radius:50%;border:1px solid #b6c0c6;color:#54656f;display:flex;align-items:center;justify-content:center;font-size:14px}
#bbwa-chat .bbwa-has-att img.bbwa-pic{width:auto;max-width:100%!important;max-height:300px!important;border-radius:6px;cursor:zoom-in}
#bbwa-chat .bbwa-has-att video{width:320px;max-width:100%!important;max-height:320px;background:#000;display:block}
#bbwa-chat .bbwa-has-att audio{width:300px;max-width:100%!important;height:42px;display:block}
#bbwa-lb{position:fixed;inset:0;z-index:99999;background:rgba(0,0,0,.88);display:flex;align-items:center;justify-content:center;padding:56px 16px 16px;box-sizing:border-box}
#bbwa-lb img{max-width:100%;max-height:100%;object-fit:contain;border-radius:4px}
#bbwa-lb .bbwa-lb-bar{position:absolute;top:10px;right:14px;display:flex;gap:8px}
#bbwa-lb .bbwa-lb-bar>*{background:rgba(255,255,255,.16);color:#fff;border:0;border-radius:18px;padding:8px 14px;font-size:13px;text-decoration:none;cursor:pointer}
`;
var st=document.createElement('style');st.id='bbwa-att-css';st.textContent=css;document.head.appendChild(st);
var T={pdf:['#d93025','PDF document'],doc:['#2b579a','Word document'],docx:['#2b579a','Word document'],xls:['#1e7145','Excel sheet'],xlsx:['#1e7145','Excel sheet'],csv:['#1e7145','CSV sheet'],ppt:['#c8472b','Presentation'],pptx:['#c8472b','Presentation'],zip:['#8a6d1d','Archive'],rar:['#8a6d1d','Archive'],'7z':['#8a6d1d','Archive'],txt:['#5f6b73','Text file'],jpg:['#7b3fa0','Image'],jpeg:['#7b3fa0','Image'],png:['#7b3fa0','Image'],webp:['#7b3fa0','Image'],mp4:['#0b7285','Video'],mp3:['#b35c00','Audio'],ogg:['#b35c00','Audio']};
function el(t,c,x){var e=document.createElement(t);if(c)e.className=c;if(x!=null)e.textContent=x;return e}
// File names come from customers: they are only ever written with textContent, never as HTML.
function card(a,name,note){
 var m=/\.([a-z0-9]{1,5})$/i.exec(name),ext=m?m[1].toLowerCase():'',t=T[ext]||['#5f6b73','File'];
 a.className='bbwa-file';a.title=name;a.textContent='';
 var i=el('span','bbwa-file-ic',(ext||'file').toUpperCase().slice(0,4));i.style.background=t[0];
 var x=el('span','bbwa-file-tx'),n=el('span','bbwa-file-nm',name);n.dir='auto';
 x.appendChild(n);x.appendChild(el('span','bbwa-file-ty',note||t[1]));
 var d=el('span','bbwa-file-dl','\u2193');d.setAttribute('aria-hidden','true');
 a.appendChild(i);a.appendChild(x);a.appendChild(d);
}
function lightbox(img,href){
 var o=el('div'),b=el('div','bbwa-lb-bar'),p=el('img'),l=el('a','','Open original'),c=el('button','','Close'),back=document.activeElement;
 o.id='bbwa-lb';o.setAttribute('role','dialog');o.setAttribute('aria-modal','true');o.setAttribute('aria-label','Image preview');
 p.src=img.src;p.alt='';l.href=href;l.target='_blank';l.rel='noopener';c.type='button';
 function shut(){o.remove();document.removeEventListener('keydown',k,true);if(back&&back.focus)back.focus({preventScroll:true})}
 function k(e){if(e.key==='Escape'){e.stopPropagation();shut()}}
 o.addEventListener('click',function(e){if(e.target===o)shut()});c.addEventListener('click',shut);document.addEventListener('keydown',k,true);
 b.appendChild(l);b.appendChild(c);o.appendChild(b);o.appendChild(p);document.body.appendChild(o);c.focus();
}
function one(m){
 if(m.dataset.bbwaAtt)return;m.dataset.bbwaAtt='1';
 var a=m.querySelector(':scope>a'),img=a&&a.querySelector('img');
 if(img){
  m.classList.add('bbwa-has-att');img.classList.add('bbwa-pic');if(!img.alt)img.alt='Image attachment';
  var bad=function(){card(a,'Image','Preview unavailable \u2013 click to open')};
  if(img.complete&&img.src&&!img.naturalWidth&&img.loading!=='lazy')bad();else img.addEventListener('error',bad,{once:true});
  a.addEventListener('click',function(e){if(!a.contains(img)||e.ctrlKey||e.metaKey||e.shiftKey)return;e.preventDefault();lightbox(img,a.href)});
 }else if(a&&a.classList.contains('btn')&&/^\s*\u2B07/.test(a.textContent)){
  var name=a.textContent.replace(/^[\s\u2B07\uFE0F]+/,'').replace(/^\[\w+\]\s*/,'').trim()||'Attachment';
  m.classList.add('bbwa-has-att');card(a,name);
  var s=a.nextElementSibling;if(s&&s.tagName==='DIV'&&s.textContent.trim()===name)s.style.display='none';
 }else if(m.querySelector(':scope>audio,:scope>video'))m.classList.add('bbwa-has-att');
}
function run(){
 var box=document.querySelector('#bbwa-chat .bbwa-thread');if(!box)return;
 var end=box.scrollHeight-box.scrollTop-box.clientHeight<60;
 box.querySelectorAll('.bbwa-msg:not([data-bbwa-att])').forEach(function(m){try{one(m)}catch(e){}});
 if(end)box.scrollTop=box.scrollHeight;
}
run();
var root=document.getElementById('bbwa-chat');if(root)new MutationObserver(run).observe(root,{childList:true,subtree:true});
})();
</script>
BBWAHTML;
});
