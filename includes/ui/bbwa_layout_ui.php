<?php
/**
 * BIGBANG WhatsApp - movable boxes on the Conversations page.
 *
 * Display only: no database access, no sending.
 * Each admin's layout is kept in their own browser (localStorage).
 * Below 992px wide the addon's normal stacked layout is used.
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
if(window.__bbwaLay)return;
var root=document.getElementById('bbwa-chat'),pane=document.getElementById('bbwa-thread-pane'),wrap=document.getElementById('bbwa-threads-wrap');
if(!root||!pane||!wrap)return;
window.__bbwaLay=1;
var KEY='bbwaLayout1',COLS=12,G=20,PAD=15,agent=document.getElementById('bbwa-agent-bar'),quick=root.querySelector('.col-md-4>.panel-primary');
var css=`
html.bbwa-arranging,html.bbwa-arranging *{overflow-anchor:none!important}
#bbwa-lay-bar{display:flex;flex-wrap:wrap;gap:8px;align-items:center;margin:10px 0}
#bbwa-lay-bar .bbwa-lay-hint{color:#555;font-size:12px}
#bbwa-chat.bbwa-free{position:relative}
#bbwa-chat.bbwa-free>.col-md-4,#bbwa-chat.bbwa-free>.col-md-8{position:static!important;float:none!important;width:auto!important;padding:0!important}
#bbwa-chat.bbwa-free .bbwa-tile{position:absolute!important;margin:0!important;box-sizing:border-box;max-width:none}
#bbwa-chat.bbwa-free .bbwa-tile-off,#bbwa-agent-bar.bbwa-tile-off{display:none!important}
#bbwa-chat.bbwa-free form.bbwa-tile>.panel{margin:0}
#bbwa-chat.bbwa-free #bbwa-thread{max-height:none!important}
#bbwa-chat.bbwa-free #bbwa-threads-wrap>.panel{height:100%;margin:0;display:flex;flex-direction:column}
#bbwa-chat.bbwa-free #bbwa-threads-wrap>.panel>*{flex:0 0 auto}
#bbwa-chat.bbwa-free #bbwa-threads-wrap>.panel>.bbwa-threads,#bbwa-chat.bbwa-free #bbwa-threads-wrap>.panel>.panel-body{flex:1 1 0;min-height:0;max-height:none!important;overflow-y:auto}
.bbwa-ov{position:absolute;z-index:50;box-sizing:border-box;border:2px dashed #1a4d80;border-radius:6px;background:rgba(26,77,128,.10);cursor:grab;touch-action:none;user-select:none;-webkit-user-select:none}
.bbwa-ov.on{cursor:grabbing;z-index:60;background:rgba(26,77,128,.22);border-style:solid}
.bbwa-ov b{position:absolute;top:6px;left:6px;background:#1a4d80;color:#fff;border-radius:4px;padding:4px 10px;font-size:12px;pointer-events:none}
.bbwa-ov button{position:absolute;top:6px;right:6px;border:0;border-radius:4px;background:#fff;color:#a02020;padding:4px 10px;font-size:12px}
.bbwa-ov i{position:absolute;right:-2px;bottom:-2px;width:26px;height:26px;cursor:nwse-resize;touch-action:none;background:linear-gradient(135deg,transparent 50%,#1a4d80 50%);border-radius:0 0 6px 0}
.bbwa-ov.w i{cursor:ew-resize}
`;
var st=document.createElement('style');st.textContent=css;document.head.appendChild(st);
// The chat pane is rebuilt by the addon after every open/send, so its parts are only positioned, never moved in the DOM.
var T={
 agent:{n:'AI agent',els:function(){return agent?[agent]:[]},auto:1},
 quick:{n:'Quick send',els:function(){return quick?[quick]:[]},auto:1},
 list:{n:'Conversations',els:function(){return [wrap]},min:200},
 chat:{n:'Chat',els:function(){return [].filter.call(pane.children,function(e){return !/^(FORM|SCRIPT|STYLE)$/.test(e.tagName)})},min:300,keep:1},
 compose:{n:'Message box',els:function(){return [].filter.call(pane.children,function(e){return e.tagName==='FORM'})},auto:1}
};
var ids=Object.keys(T),L=null,edit=false,before=null,ov={},agentHome=agent&&document.createComment('bbwa-agent');
if(agent)agent.parentNode.insertBefore(agentHome,agent);
function num(v,a,b,d){v=Number(v);return isFinite(v)?Math.min(b,Math.max(a,v)):d}
function defaults(){return{agent:{x:0,w:12,y:0,h:60},quick:{x:0,w:4,y:100,h:320},list:{x:0,w:4,y:500,h:463},chat:{x:4,w:8,y:100,h:640},compose:{x:4,w:8,y:800,h:280}}}
function clean(o){
 var d=defaults(),r={};
 ids.forEach(function(k){var s=o&&typeof o[k]==='object'&&o[k]||d[k],w=Math.round(num(s.w,3,COLS,d[k].w));
  r[k]={w:w,x:Math.round(num(s.x,0,COLS-w,Math.min(d[k].x,COLS-w))),y:num(s.y,0,20000,d[k].y),h:num(s.h,T[k].min||0,3000,d[k].h),off:!!s.off&&!T[k].keep}});
 return r;
}
function load(){try{var s=localStorage.getItem(KEY);return s?clean(JSON.parse(s)):null}catch(e){return null}}
function save(){try{localStorage.setItem(KEY,JSON.stringify(L));return true}catch(e){return false}}
function wide(){return window.innerWidth>=992}
function live(){return !!L&&wide()}
function hit(a,b){return a.x<b.x+b.w&&b.x<a.x+a.w}
function order(drag){
 var a=ids.filter(function(k){return !L[k].off&&k!==drag}).sort(function(p,q){return L[p].y-L[q].y||L[p].x-L[q].x});
 if(drag){var d=L[drag],i=a.findIndex(function(k){return hit(d,L[k])&&d.y<L[k].y+(L[k].rh||L[k].h)/2});a.splice(i<0?a.length:i,0,drag)}
 return a;
}
function px(e,s){for(var k in s)if(e.style[k]!==s[k])e.style[k]=s[k]}
function wipe(){
 root.querySelectorAll('.bbwa-tile,.bbwa-tile-off').forEach(function(e){e.classList.remove('bbwa-tile','bbwa-tile-off');px(e,{left:'',top:'',width:'',height:''})});
 root.classList.remove('bbwa-free');root.style.height='';
 if(agent&&agentHome&&agent.parentNode===root)agentHome.parentNode.insertBefore(agent,agentHome.nextSibling);
}
var seen=new WeakSet(),ro=window.ResizeObserver?new ResizeObserver(function(){soon()}):null,q=0;
function soon(){if(!q)q=requestAnimationFrame(function(){q=0;layout()})}
function layout(drag){
 if(!live()){wipe();tools();return}
 if(agent&&agent.parentNode!==root)root.insertBefore(agent,root.firstChild);
 var th=document.getElementById('bbwa-thread'),end=th&&th.scrollHeight-th.scrollTop-th.clientHeight<60;
 root.classList.add('bbwa-free');
 var W=root.clientWidth-PAD*2,cw=(W+G)/COLS,done=[],H=0;
 ids.forEach(function(k){T[k].els().forEach(function(e){e.classList.toggle('bbwa-tile-off',L[k].off);if(L[k].off)e.classList.remove('bbwa-tile')})});
 order(drag).forEach(function(k){
  var t=L[k],y=0,els=T[k].els().filter(function(e){return getComputedStyle(e).display!=='none'}),left=PAD+t.x*cw,w=t.w*cw-G,h=0;
  done.forEach(function(p){if(hit(L[p],t))y=Math.max(y,L[p].ry+L[p].rh+G)});
  els.forEach(function(e){e.classList.add('bbwa-tile');px(e,{left:left+'px',width:w+'px'});if(ro&&T[k].auto&&!seen.has(e)){seen.add(e);ro.observe(e)}});
  if(k==='chat'){
   var c=y;els.forEach(function(e){if(e.id==='bbwa-thread')return;px(e,{top:c+'px'});c+=e.offsetHeight+8});
   var hh=Math.max(150,t.h-(c-y));if(th)px(th,{top:c+'px',height:hh+'px'});h=c-y+hh;
  }else{
   els.forEach(function(e){px(e,{top:y+'px',height:T[k].auto?'':t.h+'px'});h=Math.max(h,e.offsetHeight)});
  }
  t.ry=y;t.rh=h;done.push(k);H=Math.max(H,y+h);
  if(ov[k])px(ov[k],{left:left+'px',width:w+'px',top:y+'px',height:h+'px'});
 });
 px(root,{height:H+20+'px'});
 if(th&&end)th.scrollTop=th.scrollHeight;
}
function settle(){ids.forEach(function(k){if(!L[k].off&&L[k].ry!=null)L[k].y=L[k].ry})}
function overlays(){
 for(var k in ov)ov[k].remove();ov={};
 document.documentElement.classList.toggle('bbwa-arranging',edit);
 if(!edit)return;
 ids.forEach(function(k){
  if(L[k].off||!T[k].els().length)return;
  var o=document.createElement('div'),b=document.createElement('b'),z=document.createElement('i');
  o.className='bbwa-ov'+(T[k].auto?' w':'');b.textContent=T[k].n;o.appendChild(b);
  if(!T[k].keep){var x=document.createElement('button');x.type='button';x.textContent='Hide';x.addEventListener('pointerdown',function(e){e.stopPropagation()});x.onclick=function(){L[k].off=true;redraw()};o.appendChild(x)}
  z.title='Drag to resize';o.appendChild(z);
  o.addEventListener('pointerdown',function(e){
   if(e.button)return;e.preventDefault();
   var size=e.target===z,s={x:L[k].x,w:L[k].w,y:L[k].ry,h:L[k].h},sx=e.clientX,sy=e.clientY+window.scrollY,cw=(root.clientWidth-PAD*2+G)/COLS;
   settle();o.setPointerCapture(e.pointerId);o.classList.add('on');
   function mv(v){
    var dx=Math.round((v.clientX-sx)/cw),dy=v.clientY+window.scrollY-sy;
    if(size){L[k].w=num(s.w+dx,3,COLS-s.x,s.w);if(!T[k].auto)L[k].h=num(s.h+dy,T[k].min,3000,s.h);layout()}
    else{L[k].x=num(s.x+dx,0,COLS-s.w,s.x);L[k].y=Math.max(0,s.y+dy);layout(k)}
    if(v.clientY>window.innerHeight-50)window.scrollBy(0,14);else if(v.clientY<50)window.scrollBy(0,-14);
   }
   function up(){o.removeEventListener('pointermove',mv);o.removeEventListener('pointerup',up);o.removeEventListener('pointercancel',up);o.classList.remove('on');settle();layout()}
   o.addEventListener('pointermove',mv);o.addEventListener('pointerup',up);o.addEventListener('pointercancel',up);
  });
  root.appendChild(o);ov[k]=o;
 });
}
var bar=document.createElement('div');bar.id='bbwa-lay-bar';(agentHome||root).parentNode.insertBefore(bar,agentHome||root);
function btn(t,c,f){var b=document.createElement('button');b.type='button';b.className='btn btn-sm '+c;b.textContent=t;b.onclick=f;bar.appendChild(b)}
function tools(){
 bar.textContent='';bar.style.display=wide()?'':'none';
 if(!edit){btn('Arrange boxes','btn-default',function(){before=L?JSON.stringify(L):null;L=L||clean(null);edit=true;redraw()});return}
 btn('Save','btn-success',function(){settle();var ok=save();edit=false;redraw();if(!ok)alert('This browser blocked saving. The layout will last until the page is reloaded.')});
 btn('Cancel','btn-default',function(){L=before?clean(JSON.parse(before)):null;edit=false;redraw()});
 btn('Swap left / right','btn-default',function(){settle();ids.forEach(function(k){L[k].x=COLS-L[k].x-L[k].w});redraw()});
 btn('Default layout','btn-default',function(){try{localStorage.removeItem(KEY)}catch(e){}L=null;edit=false;redraw()});
 ids.forEach(function(k){if(L[k].off)btn('Show: '+T[k].n,'btn-info',function(){L[k].off=false;redraw()})});
 var h=document.createElement('span');h.className='bbwa-lay-hint';h.textContent='Drag a box to move it, drag its corner to resize.';bar.appendChild(h);
}
function redraw(){tools();overlays();layout()}
var mo=new MutationObserver(function(){if(live())layout()});mo.observe(pane,{childList:true,subtree:true});mo.observe(wrap,{childList:true,subtree:true});
window.addEventListener('resize',function(){if(edit&&!wide()){edit=false;L=before?clean(JSON.parse(before)):null;overlays()}tools();soon()});
L=load();redraw();
})();
</script>
BBWAHTML;
});
