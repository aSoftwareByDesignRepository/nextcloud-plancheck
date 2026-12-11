(function(){'use strict'; if(!window.PLC) return; var t=PLC.t, el=PLC.el;
var m=location.pathname.match(/boards\/(\d+)/); var boardId=m?parseInt(m[1],10):null; if(!boardId) return;
function showError(e){
  var loading=document.getElementById('plc-timeline-loading'); if(loading) loading.hidden=true;
  var host=document.getElementById('plc-timeline-error'); if(!host) return;
  host.innerHTML='';
  var msg=(e&&e.message)?String(e.message):t('Something went wrong.');
  var box=el('div',{class:'plc-callout plc-callout--danger',role:'alert',tabindex:'-1'},[
    el('p',{class:'plc-callout__title',text:t('Could not load timeline.')}),
    el('p',{text:msg})
  ]);
  box.appendChild(el('button',{type:'button',class:'plc-btn plc-btn--secondary',text:t('Try again'),onclick:function(){ load(); }}));
  host.appendChild(box); host.hidden=false;
  try{ box.focus({preventScroll:true}); }catch(err){ box.focus(); }
}
function load(){
  var loading=document.getElementById('plc-timeline-loading'); if(loading) loading.hidden=false;
  var errHost=document.getElementById('plc-timeline-error'); if(errHost){ errHost.hidden=true; errHost.innerHTML=''; }
  var aborter=(typeof AbortController!=='undefined')?new AbortController():null;
  var timedOut=false;
  var timer=window.setTimeout(function(){ timedOut=true; if(aborter) aborter.abort(); },8000);
  PLC.api('/boards/'+boardId+'/timeline',aborter?{signal:aborter.signal}:{}).then(function(d){
    window.clearTimeout(timer);
    if(loading) loading.hidden=true;
    var root=document.getElementById('plc-timeline'); if(!root) return;
    root.innerHTML=''; var cards=[]; (d.lanes||[]).forEach(function(lane){ lane.cards.forEach(function(c){ cards.push({c:c,col:lane.column.title}); }); });
    if(!cards.length){
      var wrap=el('div',{class:'plc-timeline-empty'},[
        el('p',{class:'plc-hint',text:t('No cards with dates yet.')}),
        el('p',{},[el('a',{href:PLC.appBase()+'/boards/'+boardId,text:t('Back to board')})])
      ]);
      root.appendChild(wrap); return;
    }
    var min=null,max=null; cards.forEach(function(x){ var s=x.c.startAt||x.c.dueAt, e=x.c.dueAt||x.c.startAt; if(min===null||s<min)min=s; if(max===null||e>max)max=e; }); var span=Math.max(Date.parse(max)-Date.parse(min),86400000);
    (d.lanes||[]).forEach(function(lane){ root.appendChild(el('h3',{text:lane.column.title})); lane.cards.forEach(function(c){ var s=c.startAt||c.dueAt, e=c.dueAt||c.startAt||s; var left=((Date.parse(s)-Date.parse(min))/span*100).toFixed(2)+'%'; var width=Math.max(((Date.parse(e)-Date.parse(s))/span*100),2)+'%'; var bar=el('div',{class:'plc-timeline-bar',tabindex:'0',role:'button','aria-label':c.title},[el('span',{class:'plc-timeline-bar__fill',style:'margin-left:'+left+';width:'+width,text:c.title+' '+s.slice(0,10)+' – '+e.slice(0,10)})]); var open=function(){ location.href=PLC.appBase()+'/boards/'+boardId+'#card-'+c.id; }; bar.addEventListener('click',open); bar.addEventListener('keydown',function(ev){ if(ev.key==='Enter'||ev.key===' '){ ev.preventDefault(); open(); } }); root.appendChild(bar); }); });
  }).catch(function(e){
    window.clearTimeout(timer);
    if(timedOut) showError(new Error(t('Loading took too long. Please try again.')));
    else showError(e);
  });
}
load();
})();
