(function(){'use strict'; if(!window.PLC) return; var t=PLC.t, el=PLC.el;
var m=location.pathname.match(/boards\/(\d+)/); var boardId=m?parseInt(m[1],10):null; if(!boardId) return;
var board=null, cards=[], cursor=null, expanded={};
var DAY_MS=86400000;

/* ---------- pure model (also consumed by tests/js/calendar.test.cjs) ---------- */
function parseDay(v){
 if(!v) return null;
 var s=String(v).trim().slice(0,10); if(!s) return null;
 var ms=Date.parse(s+'T00:00:00');
 return isNaN(ms)?null:ms;
}
function ymd(ms){ var d=new Date(ms); return d.getFullYear()+'-'+String(d.getMonth()+1).padStart(2,'0')+'-'+String(d.getDate()).padStart(2,'0'); }
/* Monday-first month cells: leading/trailing nulls, one entry per day with
   the cards whose due date falls on it. A due date is a calendar day, never
   an instant: no timezone conversion happens here. */
function monthGrid(year,month,cards){
 var first=new Date(year,month,1), days=new Date(year,month+1,0).getDate();
 var offset=(first.getDay()+6)%7;
 var byDay={};
 (cards||[]).forEach(function(c){
  var ms=parseDay(c.dueAt); if(ms===null) return;
  var d=new Date(ms);
  if(d.getFullYear()!==year||d.getMonth()!==month) return;
  (byDay[d.getDate()]=byDay[d.getDate()]||[]).push(c);
 });
 var cells=[]; for(var i=0;i<offset;i++) cells.push(null);
 for(var day=1;day<=days;day++) cells.push({day:day,cards:(byDay[day]||[]).slice().sort(function(a,b){ return String(a.title||'').localeCompare(String(b.title||'')); })});
 while(cells.length%7) cells.push(null);
 var weeks=[]; for(var w=0;w<cells.length;w+=7) weeks.push(cells.slice(w,w+7));
 return weeks;
}
window.PLCCalendarModel={parseDay:parseDay,ymd:ymd,monthGrid:monthGrid};

/* ---------- render ---------- */
function boardUrl(){ return PLC.appBase()+'/boards/'+boardId; }
function cardLink(c){
 var a=el('a',{class:'plc-attention-link',href:boardUrl()+'#card-'+c.id,text:String(c.title||'')});
 return a;
}
function cardMeta(c){
 var parts=[String(c.columnTitle||'')];
 if(Array.isArray(c.assignees)&&c.assignees.length) parts.push(c.assignees.map(function(u){ return (c.assigneeNames&&c.assigneeNames[u])||u; }).join(', '));
 return parts.filter(Boolean).join(' · ');
}
function cardRow(c){
 var li=el('li',{class:'plc-attention-item'},[cardLink(c)]);
 var meta=cardMeta(c); if(meta) li.appendChild(el('span',{class:'plc-attention-due',text:meta}));
 if(c.blocked) li.appendChild(el('span',{class:'plc-badge plc-badge--danger',text:t('Blocked')}));
 return li;
}
function weekdayNames(){
 var out=[]; var base=new Date(2024,0,1); // a Monday
 for(var i=0;i<7;i++){ out.push(new Date(base.getFullYear(),base.getMonth(),base.getDate()+i).toLocaleDateString(undefined,{weekday:'short'})); }
 return out;
}
function renderTable(host,y,mo){
 var weeks=monthGrid(y,mo,cards);
 var table=el('table',{class:'plc-table plc-table--cards plc-calendar__table'});
 table.appendChild(el('caption',{text:new Date(y,mo,1).toLocaleDateString(undefined,{month:'long',year:'numeric'})}));
 var thead=el('thead',{}), htr=el('tr',{});
 weekdayNames().forEach(function(name){ htr.appendChild(el('th',{scope:'col',text:name})); });
 thead.appendChild(htr); table.appendChild(thead);
 var tbody=el('tbody',{});
 var today=new Date(), todayKey=today.getFullYear()+'-'+today.getMonth()+'-'+today.getDate();
 weeks.forEach(function(week){
  var tr=el('tr',{});
  week.forEach(function(cell){
   var td=el('td',{class:'plc-calendar__day'+(cell?'':' plc-calendar__day--empty')});
   if(cell){
    var isToday=cell.day===today.getDate()&&mo===today.getMonth()&&y===today.getFullYear();
    var head=el('div',{class:'plc-calendar__day-head'},[el('span',{class:'plc-calendar__day-num',text:String(cell.day)})]);
    if(isToday) head.appendChild(el('span',{class:'plc-badge plc-badge--info',text:t('Today')}));
    td.appendChild(head);
    var key=y+'-'+(mo+1)+'-'+cell.day;
    var show=expanded[key]?cell.cards:cell.cards.slice(0,5);
    var ul=el('ul',{class:'plc-attention-list plc-list--plain'},[]);
    show.forEach(function(c){ ul.appendChild(cardRow(c)); });
    td.appendChild(ul);
    if(cell.cards.length>show.length){
     var more=el('button',{type:'button',class:'plc-btn plc-btn--tertiary',text:t('+%s more',[cell.cards.length-show.length])});
     more.addEventListener('click',function(){ expanded[key]=true; render(); });
     td.appendChild(more);
    }
   }
   tr.appendChild(td);
  });
  tbody.appendChild(tr);
 });
 table.appendChild(tbody);
 host.appendChild(table);
}
function renderAgenda(host,y,mo){
 var agenda=el('div',{class:'plc-calendar__agenda'});
 var any=false;
 monthGrid(y,mo,cards).forEach(function(week){ week.forEach(function(cell){
  if(!cell||!cell.cards.length) return;
  any=true;
  var dayMs=new Date(y,mo,cell.day).getTime();
  agenda.appendChild(el('h4',{class:'plc-list-head__title',text:PLC.fmtDate(ymd(dayMs))}));
  var ul=el('ul',{class:'plc-attention-list plc-list--plain'});
  cell.cards.forEach(function(c){ ul.appendChild(cardRow(c)); });
  agenda.appendChild(ul);
 }); });
 if(any) host.appendChild(agenda);
}
function render(){
 var host=document.getElementById('plc-calendar'); if(!host||!board) return;
 host.innerHTML='';
 var y=cursor.getFullYear(), mo=cursor.getMonth();
 var dated=cards.filter(function(c){ return parseDay(c.dueAt)!==null; });
 var inMonth=dated.filter(function(c){ var d=new Date(parseDay(c.dueAt)); return d.getFullYear()===y&&d.getMonth()===mo; });
 var undated=cards.filter(function(c){ return parseDay(c.dueAt)===null; });
 var undatedSection=document.getElementById('plc-calendar-undated-section');
 var undatedList=document.getElementById('plc-calendar-undated');
 if(undatedList){ undatedList.innerHTML=''; undated.forEach(function(c){ undatedList.appendChild(cardRow(c)); }); }
 if(undatedSection) undatedSection.hidden=undated.length===0;
 var cap=document.getElementById('plc-calendar-caption'); if(cap) cap.textContent=new Date(y,mo,1).toLocaleDateString(undefined,{month:'long',year:'numeric'});
 if(!inMonth.length) host.appendChild(el('p',{class:'plc-hint',text:t('No cards with a due date this month.')}));
 renderTable(host,y,mo);
 renderAgenda(host,y,mo);
}
function showError(e){
 var loading=document.getElementById('plc-calendar-loading'); if(loading) loading.hidden=true;
 var host=document.getElementById('plc-calendar-error'); if(!host) return;
 host.innerHTML='';
 var box=el('div',{class:'plc-callout plc-callout--danger',role:'alert'},[el('p',{class:'plc-callout__title',text:t('Could not load this board.')})]);
 box.appendChild(el('button',{type:'button',class:'plc-btn plc-btn--secondary',text:t('Try again'),onclick:load}));
 host.appendChild(box); host.hidden=false;
}
function shiftMonth(delta){ cursor=new Date(cursor.getFullYear(),cursor.getMonth()+delta,1); render(); }
function bindControls(){
 var prev=document.getElementById('plc-cal-prev'); if(prev) prev.addEventListener('click',function(){ shiftMonth(-1); });
 var next=document.getElementById('plc-cal-next'); if(next) next.addEventListener('click',function(){ shiftMonth(1); });
 var today=document.getElementById('plc-cal-today'); if(today) today.addEventListener('click',function(){ cursor=new Date(new Date().getFullYear(),new Date().getMonth(),1); render(); });
}
function load(){
 var loading=document.getElementById('plc-calendar-loading'); if(loading) loading.hidden=false;
 var err=document.getElementById('plc-calendar-error'); if(err){ err.hidden=true; err.innerHTML=''; }
 PLC.api('/boards/'+boardId).then(function(d){
  board=d; cards=[];
  (d.columns||[]).forEach(function(col){ (col.cards||[]).forEach(function(c){ cards.push(Object.assign({},c,{columnTitle:col.title})); }); });
  cursor=new Date(new Date().getFullYear(),new Date().getMonth(),1);
  if(loading) loading.hidden=true;
  render();
 }).catch(showError);
}
bindControls();
load();
})();
