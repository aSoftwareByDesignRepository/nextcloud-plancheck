(function(){'use strict'; if(!window.PLC) return; var t=PLC.t, el=PLC.el;
var m=location.pathname.match(/boards\/(\d+)/); var boardId=m?parseInt(m[1],10):null; if(!boardId) return;
var DAY=86400000;
var lastData=null, lastTickCount=null, resizeTimer=null;
/* S8 (FM-DP-04): card id -> its track fill, so dependency arrows land on
   the real bars after layout (the SVG is decorative; the list carries text). */
var rowTrackByCard={};

/* ---------- pure model (also consumed by tests/js/timeline.test.cjs) ---------- */

function parseDay(v){
 if(!v) return null;
 var s=String(v).trim(); if(!s) return null;
 var ms=Date.parse(s.length===10?s+'T00:00:00':s.replace(' ','T'));
 return isNaN(ms)?null:ms;
}
function startOfDay(ms){ var d=new Date(ms); return new Date(d.getFullYear(),d.getMonth(),d.getDate()).getTime(); }
function ymd(ms){ var d=new Date(ms); return d.getFullYear()+'-'+String(d.getMonth()+1).padStart(2,'0')+'-'+String(d.getDate()).padStart(2,'0'); }
/* A card's effective time span: start..due, one date fills the other side,
   a reversed pair is normalized. No date at all -> null (not on the timeline). */
function cardRange(c){
 var s=parseDay(c&&c.startAt), e=parseDay(c&&c.dueAt);
 if(s===null&&e===null) return null;
 if(s===null) s=e;
 if(e===null) e=s;
 if(e<s){ var tmp=s; s=e; e=tmp; }
 return {start:s,end:e};
}
/* One scale for the axis, every track and the today line. A single-day board
   still gets a readable week instead of one full-width bar. */
function computeScale(ranges,opts){
 var min=null,max=null;
 (ranges||[]).forEach(function(r){ if(!r) return; if(min===null||r.start<min) min=r.start; if(max===null||r.end>max) max=r.end; });
 if(min===null) return null;
 var minSpan=((opts&&opts.minSpanDays)||7)*DAY;
 if(max-min<minSpan) max=min+minSpan;
 var span=max-min;
 return { min:min, max:max, span:span,
  left:function(ms){ return Math.max(0,Math.min(100,(ms-min)/span*100)); },
  width:function(s,e){ return Math.max(0,Math.min(100,(e-s)/span*100)); } };
}
/* Fewer labels on small screens so they never collide. */
function tickCount(width){ if(!width||width<480) return 2; if(width<768) return 3; if(width<1024) return 4; return 6; }
function ticks(scale,count){
 if(!scale) return [];
 count=Math.max(2,count||4);
 var out=[];
 for(var i=0;i<count;i++){
  var ms=scale.min+scale.span*i/(count-1);
  out.push({ ms:ms, left:scale.left(ms), label:PLC.fmtDate(ymd(ms)) });
 }
 return out;
}
function todayLeft(scale,now){
 var d=startOfDay(now||Date.now());
 if(!scale||d<scale.min||d>scale.max) return null;
 return scale.left(d);
}
function overdue(c,now){
 var due=parseDay(c&&c.dueAt);
 return due!==null && startOfDay(due)<startOfDay(now||Date.now());
}
function rangeLabel(r){
 if(!r) return '';
 var a=PLC.fmtDate(ymd(r.start)), b=PLC.fmtDate(ymd(r.end));
 return a===b?a:a+' – '+b;
}
window.PLCTimelineModel={ parseDay:parseDay, cardRange:cardRange, computeScale:computeScale, tickCount:tickCount, ticks:ticks, todayLeft:todayLeft, overdue:overdue, rangeLabel:rangeLabel, ymd:ymd };

/* ---------- rendering ---------- */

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
function emptyState(){
 var wrap=el('div',{class:'plc-empty-state'},[]);
 wrap.appendChild(el('h3',{class:'plc-empty-state__title',text:t('No cards with dates yet.')}));
 wrap.appendChild(el('p',{class:'plc-empty-state__text',text:t('Cards with a start or due date appear here on a time scale. Open a card on the board and add a date to see it.')}));
 wrap.appendChild(el('a',{class:'plc-btn plc-btn--primary',href:PLC.appBase()+'/boards/'+boardId,text:t('Back to board')}));
 return wrap;
}
function render(data){
 var root=document.getElementById('plc-timeline'); if(!root) return;
 lastData=data;
 root.innerHTML='';
 rowTrackByCard={};
 var now=Date.now();
 var tickN=tickCount(window.innerWidth);
 lastTickCount=tickN;
 var lanes=[], undated=(data.undated||0)|0;
 (data.lanes||[]).forEach(function(lane){
  var cards=[];
  (lane.cards||[]).forEach(function(c){ var r=cardRange(c); if(r) cards.push({card:c,range:r}); });
  cards.sort(function(a,b){ return a.range.start-b.range.start || String(a.card.title||'').localeCompare(String(b.card.title||'')); });
  if(cards.length) lanes.push({column:lane.column||{},cards:cards});
 });
 var ranges=[]; lanes.forEach(function(l){ l.cards.forEach(function(x){ ranges.push(x.range); }); });
 var scale=computeScale(ranges,{minSpanDays:7});
 if(!scale){ root.appendChild(emptyState()); return; }
 var tLeft=todayLeft(scale,now);
 var axis=el('div',{class:'plc-timeline__axis','aria-hidden':'true'},[]);
 var tickList=ticks(scale,tickN);
 tickList.forEach(function(tk,ti){
  var tcls='plc-timeline__tick'+(ti===0?' plc-timeline__tick--first':'')+(ti===tickList.length-1?' plc-timeline__tick--last':'');
  axis.appendChild(el('span',{class:tcls,style:'left:'+tk.left.toFixed(2)+'%'},[el('span',{class:'plc-timeline__tick-label',text:tk.label})]));
 });
 if(tLeft!==null) axis.appendChild(el('span',{class:'plc-timeline__today',style:'left:'+tLeft.toFixed(2)+'%'}));
 var summary=rangeLabel({start:scale.min,end:scale.max});
 if(tLeft!==null) summary+=' · '+t('Today')+': '+PLC.fmtDate(ymd(startOfDay(now)));
 root.appendChild(el('p',{class:'plc-timeline__summary plc-hint',text:summary}));
 root.appendChild(axis);
 lanes.forEach(function(lane,idx){
  var laneId='plc-timeline-lane-'+(lane.column.id||idx);
  var sec=el('section',{class:'plc-timeline__lane','aria-labelledby':laneId},[]);
  sec.appendChild(el('header',{class:'plc-timeline__lane-head'},[
   el('h3',{id:laneId,class:'plc-timeline__lane-title',text:lane.column.title||t('Column')}),
   el('span',{class:'plc-badge plc-badge--neutral',text:String(lane.cards.length)})
  ]));
  var list=el('ol',{class:'plc-timeline__rows'},[]);
  lane.cards.forEach(function(item){
   var c=item.card, r=item.range, isOver=overdue(c,now), range=rangeLabel(r);
   var name=t('Open')+': '+(c.title||('#'+c.id))+'. '+range+(isOver?'. '+t('Overdue'):'');
   var btn=el('button',{type:'button',class:'plc-timeline__row'+(isOver?' plc-timeline__row--overdue':''),'aria-label':name},[]);
   var head=el('span',{class:'plc-timeline__row-head'},[
    el('span',{class:'plc-timeline__row-title',title:c.title||'',text:c.title||('#'+c.id)}),
    isOver?el('span',{class:'plc-badge plc-badge--danger',text:t('Overdue')}):null,
    el('span',{class:'plc-timeline__row-dates',text:range})
   ]);
   var track=el('span',{class:'plc-timeline__track','aria-hidden':'true'},[]);
   if(tLeft!==null) track.appendChild(el('span',{class:'plc-timeline__track-today',style:'left:'+tLeft.toFixed(2)+'%'}));
   var fill=el('span',{class:'plc-timeline__track-fill',style:'left:'+scale.left(r.start).toFixed(2)+'%;width:'+scale.width(r.start,r.end).toFixed(2)+'%'});
   track.appendChild(fill);
   rowTrackByCard[c.id]=fill;
   btn.appendChild(head); btn.appendChild(track);
   btn.addEventListener('click',function(){ location.href=PLC.appBase()+'/boards/'+boardId+'#card-'+c.id; });
   list.appendChild(el('li',{},[btn]));
  });
  sec.appendChild(list);
  root.appendChild(sec);
 });
 if(undated>0) root.appendChild(el('p',{class:'plc-hint',text:t('Cards without a start or due date do not appear here.')}));
 drawDepArrows(root,data);
}
/* S8 (FM-DP-04): draw dependency arrows between scheduled bars. The SVG is
   aria-hidden decoration; every edge is also written as text below, and an
   edge without both dates is listed as unscheduled instead of dropped. */
function drawDepArrows(root,data){
 var deps=Array.isArray(data.deps)?data.deps:[];
 var old=root.querySelector('.plc-timeline__deps'); if(old&&old.parentNode) old.parentNode.removeChild(old);
 if(!deps.length) return;
 var titleById={};
 (data.lanes||[]).forEach(function(l){ (l.cards||[]).forEach(function(c){ titleById[c.id]=c.title||('#'+c.id); }); });
 var base=root.getBoundingClientRect();
 var NS='http://www.w3.org/2000/svg';
 function svgNode(tag,attrs){ var n=document.createElementNS(NS,tag); Object.keys(attrs||{}).forEach(function(k){ n.setAttribute(k,attrs[k]); }); return n; }
 var svg=svgNode('svg',{class:'plc-timeline__deps','aria-hidden':'true',width:String(Math.max(0,Math.round(base.width))),height:String(Math.max(0,Math.round(base.height)))});
 var defs=svgNode('defs',{});
 var marker=svgNode('marker',{id:'plc-dep-arrowhead',markerWidth:'6',markerHeight:'6',refX:'5',refY:'3',orient:'auto'});
 marker.appendChild(svgNode('path',{d:'M0,0 L6,3 L0,6 Z',class:'plc-timeline__dep-head'}));
 defs.appendChild(marker); svg.appendChild(defs);
 var arrows=0;
 deps.forEach(function(d){
  var a=rowTrackByCard[d.fromCardId], b=rowTrackByCard[d.toCardId];
  if(!a||!b) return;
  var ra=a.getBoundingClientRect(), rb=b.getBoundingClientRect();
  if(!ra.width||!rb.width) return;
  var x1=ra.right-base.left, y1=ra.top-base.top+ra.height/2;
  var x2=rb.left-base.left, y2=rb.top-base.top+rb.height/2;
  var dx=Math.max(16,Math.abs(x2-x1)/2);
  var path=svgNode('path',{
   class:'plc-timeline__dep-arrow','marker-end':'url(#plc-dep-arrowhead)',
   d:'M'+x1.toFixed(1)+','+y1.toFixed(1)+' C'+(x1+dx).toFixed(1)+','+y1.toFixed(1)+' '+(x2-dx).toFixed(1)+','+y2.toFixed(1)+' '+x2.toFixed(1)+','+y2.toFixed(1)
  });
  svg.appendChild(path); arrows++;
 });
 if(arrows) root.appendChild(svg);
 var list=el('section',{class:'plc-timeline__deps-list'},[]);
 list.appendChild(el('h3',{class:'plc-timeline__lane-title',text:t('Dependencies')}));
 var ul=el('ul',{class:'plc-card-history__list'},[]);
 deps.forEach(function(d){
  var scheduled=!!(rowTrackByCard[d.fromCardId]&&rowTrackByCard[d.toCardId]);
  var line=(titleById[d.fromCardId]||('#'+d.fromCardId))+' \u2192 '+(titleById[d.toCardId]||('#'+d.toCardId))+(scheduled?'':' ('+t('no dates')+')');
  ul.appendChild(el('li',{text:line}));
 });
 list.appendChild(ul);
 if(data.depsTruncated) list.appendChild(el('p',{class:'plc-hint',text:t('Showing the first 500 dependencies.')}));
 root.appendChild(list);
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
  render(d);
 }).catch(function(e){
  window.clearTimeout(timer);
  if(timedOut) showError(new Error(t('Loading took too long. Please try again.')));
  else showError(e);
 });
}
load();
/* Tick density follows the viewport; re-render only when the bucket changes
   (a rotation or resize), never on every pixel. */
if(window.addEventListener){
 window.addEventListener('resize',function(){
  if(!lastData) return;
  if(tickCount(window.innerWidth)===lastTickCount){ drawDepArrows(document.getElementById('plc-timeline'),lastData); return; }
  if(resizeTimer) window.clearTimeout(resizeTimer);
  resizeTimer=window.setTimeout(function(){ resizeTimer=null; render(lastData); },150);
 });
}
})();
