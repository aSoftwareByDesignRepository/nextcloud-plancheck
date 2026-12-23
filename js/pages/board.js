(function(){'use strict'; if(!window.PLC) return; var t=PLC.t, api=PLC.api, el=PLC.el;
var boardId=null, boardData=null, labels=[], moveCard=null, shown={}, filterLabels=[], filterAssignees=[], filterDue=[], filterQuick=[], deleteColumn=null, labelsPromise=null, quickAddColumn=null;
/* Column menu + moved-card pulse state. `columnMenuFor` deliberately lives
   outside the DOM: drawBoard() rebuilds every column and the spec requires
   an open menu to survive the re-render (FM-CB-02 failure mode). */
var columnMenuFor=null, movedCardId=null;
/* URL-synced filter state (FM-CB-03/FM-AW-01). Values parsed from the URL
   are applied only once the data they refer to exists, so a stale id can
   never hide the whole board before it is pruned. */
var pendingUrlFilters=null, labelsLoaded=false;
/* S7 (FM-PV-04): search + sort live in the same URL model as the filters. */
var searchQuery='', sortMode='position';
var mobileMq=window.matchMedia('(max-width: 768px)'), mobileColumn=0, guestPlainToken=null;
/* S6 saved views: personal, uid-scoped, applied through the same filter model. */
var savedViews=[], savedViewsOpen=false;
function qs(s){return document.querySelector(s);}
function currentUid(){ try{ return (window.OC&&OC.getCurrentUser&&OC.getCurrentUser().uid)||''; }catch(e){ return ''; } }
function insertAtCaret(node,text){ var s=node.selectionStart==null?node.value.length:node.selectionStart; var e=node.selectionEnd==null?s:node.selectionEnd; var v=node.value; node.value=v.slice(0,s)+text+v.slice(e); var p=s+text.length; try{ node.selectionStart=node.selectionEnd=p; }catch(err){} node.focus(); node.dispatchEvent(new Event('input',{bubbles:true})); }
function boardFromUrl(){ var m=location.pathname.match(/boards\/(\d+)/); return m?parseInt(m[1],10):null; }
function announce(msg){ var r=document.getElementById('plc-live-region'); if(r) r.textContent=msg; }
function confirmDialog(text,cb){ PLC.confirmDialog(t('Confirm'),text,{confirmLabel:t('Confirm')}).then(function(ok){ if(ok) cb(); }); }
/* S8 (FM-DP-03): client parse of the stored RRULE subset (display only -
   the server validates and canonicalises every write). */
function parseRecurrence(rule){
 var out={freq:'',interval:1,until:''};
 if(!rule) return out;
 String(rule).split(';').forEach(function(part){
  var kv=part.split('='), k=String(kv[0]||'').toUpperCase(), v=String(kv[1]||'').toUpperCase();
  if(k==='FREQ'&&['DAILY','WEEKLY','MONTHLY'].indexOf(v)>=0) out.freq=v;
  else if(k==='INTERVAL'&&/^\d+$/.test(v)) out.interval=Math.max(1,Math.min(30,parseInt(v,10)));
  else if(k==='UNTIL'&&/^\d{8}$/.test(v)) out.until=v.slice(0,4)+'-'+v.slice(4,6)+'-'+v.slice(6,8);
 });
 return out;
}
function dueBucket(c){ if(!c.dueAt) return 'none'; var d=new Date(String(c.dueAt).slice(0,10)+'T00:00:00'); if(isNaN(d.getTime())) return 'none'; var n=new Date(), today=new Date(n.getFullYear(),n.getMonth(),n.getDate()); var diff=Math.round((d-today)/86400000); if(diff<0) return 'overdue'; if(diff===0) return 'today'; if(diff<=7) return 'week'; return 'later'; }
function dueMatches(c){ if(!filterDue.length) return true; var b=dueBucket(c); return filterDue.some(function(f){ return f===b||(f==='week'&&b==='today'); }); }
function isRecent(c){ var ts=Date.parse(String(c.updatedAt||'').replace(' ','T')); return !isNaN(ts)&&ts>=Date.now()-86400000; }
function quickMatches(c){ if(!filterQuick.length) return true; var uid=currentUid(); return filterQuick.some(function(f){ if(f==='mine') return uid!=='' && (c.assignees||[]).indexOf(uid)>=0; if(f==='recent') return isRecent(c); if(f==='blocked') return !!c.blocked; return false; }); }
function searchMatches(c){
 if(searchQuery==='') return true;
 var q=searchQuery.toLowerCase();
 if(String(c.title||'').toLowerCase().indexOf(q)>=0) return true;
 return (c.labelIds||[]).some(function(id){ var lab=labels.filter(function(x){ return x.id===id; })[0]; return lab&&String(lab.title||'').toLowerCase().indexOf(q)>=0; });
}
function cardVisible(c){ return (!filterLabels.length||(c.labelIds||[]).some(function(id){ return filterLabels.indexOf(String(id))>=0; })) && (!filterAssignees.length||(c.assignees||[]).some(function(u){ return filterAssignees.indexOf(u)>=0; })) && dueMatches(c) && quickMatches(c) && searchMatches(c); }
/* Sort applies within each column; manual keeps the server order. */
function sortCards(list){
 if(sortMode==='position') return list;
 return list.slice().sort(function(a,b){
  if(sortMode==='due'){
   var ad=a.dueAt?String(a.dueAt).slice(0,10):'', bd=b.dueAt?String(b.dueAt).slice(0,10):'';
   if(ad===''&&bd==='') return 0; if(ad==='') return 1; if(bd==='') return -1;
   return ad<bd?-1:(ad>bd?1:0);
  }
  if(sortMode==='title') return String(a.title||'').localeCompare(String(b.title||''));
  if(sortMode==='updated'){ var au=String(a.updatedAt||''), bu=String(b.updatedAt||''); return au<bu?1:(au>bu?-1:0); }
  return 0;
 });
}
function filterActive(){ return !!(filterLabels.length||filterAssignees.length||filterDue.length||filterQuick.length||searchQuery!==''); }
function allCardsFlat(){ var out=[]; (boardData&&boardData.columns||[]).forEach(function(col){ (col.cards||[]).forEach(function(c){ out.push(c); }); }); return out; }
function updateFilterCount(){
 var countEl=qs('#plc-filter-count'); var clearBtn=qs('#plc-clear-filters');
 var flat=allCardsFlat(); var vis=flat.filter(cardVisible).length;
 if(countEl) countEl.textContent=filterActive()?t('Showing %s of %s cards',[vis,flat.length]):'';
 if(clearBtn) clearBtn.hidden=!filterActive();
}
/* ---- URL-synced filters (FM-CB-03, extended by FM-AW-01) ----
   fl = label ids · fa = assignee uids · fd = due buckets · fq = quick
   tokens. Values are sorted, deduplicated and comma-joined through
   URLSearchParams; every other param and the #hash are preserved.
   The URL is display state only: it is never sent to the server and its
   values only ever reach the DOM as text. */
var DUE_BUCKETS=['overdue','today','week','none'];
var QUICK_FILTERS=['mine','recent','blocked'];
function filterCompare(a,b){ var na=/^\d+$/.test(a), nb=/^\d+$/.test(b); if(na&&nb){ var d=parseInt(a,10)-parseInt(b,10); if(d!==0) return d; } return a<b?-1:(a>b?1:0); }
function sortedUnique(arr){ var seen=Object.create(null),out=[]; (arr||[]).forEach(function(v){ v=String(v); if(v!==''&&!seen[v]){ seen[v]=1; out.push(v); } }); return out.sort(filterCompare); }
function readFilterParams(){
 var params=new URLSearchParams(location.search);
 function list(k){ var v=params.get(k); return v?v.split(',').map(function(s){ return s.trim(); }).filter(Boolean):[]; }
 return { fl:list('fl'), fa:list('fa'), fd:list('fd'), fq:list('fq'), q:String(params.get('q')||''), sort:String(params.get('sort')||'') };
}
function writeFilterUrl(){
 try{
  var params=new URLSearchParams(location.search);
  /* A key whose URL value is still waiting for its data must not be
     rewritten yet: a toggle in ANOTHER category during that window would
     otherwise delete the pending fl/fa from the URL before it applied. */
  function waiting(key){ return pendingUrlFilters&&pendingUrlFilters[key]!==null; }
  function set(key,arr){ if(waiting(key)) return; var v=sortedUnique(arr); if(v.length) params.set(key,v.join(',')); else params.delete(key); }
  set('fl',filterLabels); set('fa',filterAssignees); set('fd',filterDue); set('fq',filterQuick);
  if(searchQuery!=='') params.set('q',searchQuery); else params.delete('q');
  if(sortMode!=='position') params.set('sort',sortMode); else params.delete('sort');
  var query=params.toString();
  history.replaceState(null,'',location.pathname+(query?'?'+query:'')+location.hash);
 }catch(e){ /* sandboxed frames may forbid replaceState: keep in-memory state */ }
}
function initFiltersFromUrl(){
 var p=readFilterParams();
 filterLabels=[]; filterAssignees=[];
 filterDue=sortedUnique(p.fd.filter(function(v){ return DUE_BUCKETS.indexOf(v)>=0; }));
 searchQuery=String(p.q||'').trim().slice(0,200);
 sortMode=['position','due','title','updated'].indexOf(p.sort)>=0?p.sort:'position';
 var si=qs('#plc-board-search'); if(si) si.value=searchQuery;
 var ss=qs('#plc-board-sort'); if(ss) ss.value=sortMode;
 var sc=qs('#plc-board-search-clear'); if(sc) sc.hidden=searchQuery==='';
 filterQuick=sortedUnique(p.fq.filter(function(v){ return QUICK_FILTERS.indexOf(v)>=0 && (v!=='mine'||currentUid()!==''); }));
 pendingUrlFilters={ fl:sortedUnique(p.fl.filter(function(v){ return /^\d+$/.test(v); })), fa:sortedUnique(p.fa) };
}
function maybeSettleUrlFilters(){
 if(!pendingUrlFilters||pendingUrlFilters.fl!==null||pendingUrlFilters.fa!==null) return;
 pendingUrlFilters=null;
 writeFilterUrl();
}
/* Data can change under an active filter (label deleted, share removed,
   user unassigned/archived): prune against the CURRENT board so a filter
   never points at something the board no longer knows. */
function pruneFilters(){
 if(pendingUrlFilters||!boardData) return;
 var knownL=Object.create(null); labels.forEach(function(l){ knownL[String(l.id)]=1; });
 var knownU=Object.create(null);
 (boardData.shares||[]).forEach(function(s){ if(s.ptype==='user') knownU[s.participantId]=1; });
 allCardsFlat().forEach(function(c){ (c.assignees||[]).forEach(function(u){ knownU[u]=1; }); });
 var before=sortedUnique(filterLabels).join(',')+'|'+sortedUnique(filterAssignees).join(',');
 filterLabels=filterLabels.filter(function(id){ return knownL[String(id)]; });
 filterAssignees=filterAssignees.filter(function(u){ return knownU[u]; });
 if(before!==sortedUnique(filterLabels).join(',')+'|'+sortedUnique(filterAssignees).join(',')) writeFilterUrl();
}
function applyUrlFiltersForBoard(){
 if(!pendingUrlFilters||pendingUrlFilters.fa===null) return;
 var known=Object.create(null);
 (boardData.shares||[]).forEach(function(s){ if(s.ptype==='user') known[s.participantId]=1; });
 allCardsFlat().forEach(function(c){ (c.assignees||[]).forEach(function(u){ known[u]=1; }); });
 filterAssignees=pendingUrlFilters.fa.filter(function(u){ return known[u]; });
 pendingUrlFilters.fa=null;
 maybeSettleUrlFilters();
}
function applyUrlFiltersForLabels(){
 if(!pendingUrlFilters||pendingUrlFilters.fl===null||!labelsLoaded) return;
 var known=Object.create(null); labels.forEach(function(l){ known[String(l.id)]=1; });
 filterLabels=pendingUrlFilters.fl.filter(function(id){ return known[String(id)]; });
 pendingUrlFilters.fl=null;
 maybeSettleUrlFilters();
}
function toggleIn(arr,v){ var i=arr.indexOf(v); if(i>=0) arr.splice(i,1); else arr.push(v); }
/* An explicit user action wins over URL values that are still waiting for
   their data, but only for the category that was acted on: toggling a quick
   or due pill must not discard a pending label/assignee filter. */
function toggleFilter(kind,val){
 if(pendingUrlFilters){ if(kind==='label') pendingUrlFilters.fl=null; else if(kind==='assignee') pendingUrlFilters.fa=null; maybeSettleUrlFilters(); }
 toggleIn(kind==='label'?filterLabels:(kind==='assignee'?filterAssignees:(kind==='due'?filterDue:filterQuick)),val); writeFilterUrl(); drawBoard(); }

function drawFilters(){
 var host=qs('#plc-board-filters'); if(!host||!boardData) return;
 var activeId=null, activeKind=null;
 var ae=document.activeElement;
 if(ae&&host.contains(ae)){ activeKind=ae.getAttribute('data-filter-kind'); activeId=ae.getAttribute('data-filter-value'); }
 host.innerHTML='';
 function pillGroup(kind,labelText,items,valueOf,textOf,colorOf){
   if(!items.length) return;
   var gid='plc-filter-'+kind+'-label';
   var grp=el('div',{class:'plc-pill-group',role:'group','aria-labelledby':gid},[]);
   grp.appendChild(el('span',{class:'plc-quick-filters__label',id:gid,text:labelText}));
   var bar=el('div',{class:'plc-filter-bar'},[]);
   items.forEach(function(it){
     var val=valueOf(it); var arr=kind==='label'?filterLabels:(kind==='assignee'?filterAssignees:(kind==='due'?filterDue:filterQuick)); var on=arr.indexOf(val)>=0;
     var btn=el('button',{type:'button',class:'plc-filter','data-filter-kind':kind,'data-filter-value':val,'aria-pressed':on?'true':'false',text:textOf(it)});
     if(colorOf) btn.setAttribute('data-color',colorOf(it)||'');
     btn.addEventListener('click',function(){ toggleFilter(kind,val); });
     bar.appendChild(btn);
   });
   grp.appendChild(bar);
   host.appendChild(grp);
 }
 pillGroup('quick',t('Quick filters'),(currentUid()?[['mine',t('Only my cards')]]:[]).concat([['recent',t('Recently updated')],['blocked',t('Blocked')]]),function(x){ return x[0]; },function(x){ return x[1]; },null);
 pillGroup('label',t('Labels'),labels,function(l){ return String(l.id); },function(l){ return l.title; },function(l){ return l.colorKey||''; });
 var seen=Object.create(null); (boardData.shares||[]).forEach(function(s){ if(s.ptype==='user') seen[s.participantId]=1; }); allCardsFlat().forEach(function(c){ (c.assignees||[]).forEach(function(u){ seen[u]=1; }); });
 var aNames=boardAssigneeNames(); pillGroup('assignee',t('Assignees'),Object.keys(seen).sort(),function(u){ return u; },function(u){ return aNames[u]||u; },null);
 /* Trello/Vikunja lesson: a board filter without due states cannot answer
    "what is late?" — the most common planning question. */
 pillGroup('due',t('Due date'),[['overdue',t('Overdue')],['today',t('Today')],['week',t('Next 7 days')],['none',t('No due date')]],function(x){ return x[0]; },function(x){ return x[1]; },null);
 if(activeKind&&activeId!==null){ var escId=(window.CSS&&CSS.escape)?CSS.escape(activeId):activeId; var again=host.querySelector('[data-filter-kind=\"'+activeKind+'\"][data-filter-value=\"'+escId+'\"]'); if(again) again.focus(); }
 updateFilterCount();
}
function clearFilters(){ pendingUrlFilters=null; filterLabels=[]; filterAssignees=[]; filterDue=[]; filterQuick=[]; searchQuery=''; sortMode='position'; var si=qs('#plc-board-search'); if(si) si.value=''; var sc=qs('#plc-board-search-clear'); if(sc) sc.hidden=true; var ss=qs('#plc-board-sort'); if(ss) ss.value='position'; writeFilterUrl(); drawBoard(); var f=qs('#plc-board-filters'); if(f){ var first=f.querySelector('button'); if(first) first.focus(); } }
function showBoardError(e){
 var loading=qs('#plc-board-loading'); if(loading) loading.hidden=true;
 var host=qs('#plc-board-error'); if(!host) return;
 host.innerHTML='';
 var msg=(e&&e.message)?String(e.message):t('Something went wrong.');
 var box=el('div',{class:'plc-callout plc-callout--danger',role:'alert',tabindex:'-1'},[
   el('p',{class:'plc-callout__title',text:t('Could not load this board.')}),
   el('p',{text:msg})
 ]);
 box.appendChild(el('button',{type:'button',class:'plc-btn plc-btn--secondary',text:t('Try again'),onclick:function(){ render(); }}));
 host.appendChild(box); host.hidden=false;
 try{ box.focus({preventScroll:true}); }catch(err){ box.focus(); }
}
function render(){
 if(!boardId) return;
 var loading=qs('#plc-board-loading'); if(loading) loading.hidden=false;
 var errHost=qs('#plc-board-error'); if(errHost){ errHost.hidden=true; errHost.innerHTML=''; }
 var aborter=(typeof AbortController!=='undefined')?new AbortController():null;
 var timedOut=false;
 var timer=window.setTimeout(function(){ timedOut=true; if(aborter) aborter.abort(); },8000);
 return api('/boards/'+boardId,aborter?{signal:aborter.signal}:{}).then(function(d){
   window.clearTimeout(timer);
   if(loading) loading.hidden=true;
   boardData=d; if(boardVersion===null&&typeof d.version==='string') boardVersion=d.version; shown={}; applyUrlFiltersForBoard(); drawBoard(); loadSavedViews(); loadActivity(); drawGuestPanel(); drawChainPanel();
   var manage=['owner','manager'].indexOf(boardData.board.role)>=0;
   var sb=qs('#plc-share-btn'); if(sb) sb.hidden=!manage;
   var ab=qs('#plc-board-actions-btn'); if(ab) ab.hidden=!manage;
   var ac=qs('#plc-add-column-btn'); if(ac) ac.hidden=!manage;
   openHashCard();
 }).catch(function(e){
   window.clearTimeout(timer);
   if(timedOut) showBoardError(new Error(t('Loading took too long. Please try again.')));
   else showBoardError(e);
 });
}
/* Labels race fix: cards draw label chips from `labels`, but the fetch used
   to resolve after first paint (chips missing until next render). Fetch once;
   on arrival re-draw so chips appear immediately. */
function ensureLabels(){ if(labelsPromise) return; labelsPromise=api('/boards/'+boardId+'/labels').then(function(ld){ labels=ld.labels||[]; labelsLoaded=true; applyUrlFiltersForLabels(); drawFilters(); drawBoard(); }).catch(function(){ labels=[]; labelsLoaded=true; applyUrlFiltersForLabels(); }); }
function badgeIcon(name){ var tpl=document.querySelector('template[data-plc-icon="'+name+'"]'); if(!tpl||!tpl.content) return null; return tpl.content.cloneNode(true); }
function badgeWithIcon(icon,cls,text){ var b=el('span',{class:cls}); var ic=badgeIcon(icon); if(ic) b.appendChild(ic); b.appendChild(document.createTextNode(text)); return b; }
/* Icon + screen-reader label + optional visible count. The sr label comes
   first so the badge reads "Attachments 2", never a bare "2". */
function iconBadge(icon,cls,visible,srLabel,dataBadge){ var b=el('span',{class:cls+(visible?'':' plc-badge--icon')}); var ic=badgeIcon(icon); if(ic) b.appendChild(ic); if(srLabel) b.appendChild(el('span',{class:'plc-sr-only',text:srLabel})); if(visible) b.appendChild(document.createTextNode(visible)); if(dataBadge) b.setAttribute('data-badge',dataBadge); return b; }
/* Due urgency reads like a person would say it (Trello's yellow/red cue),
   while the exact date stays in the tooltip and the detail meta row. */
function dueState(iso){
 var dateStr=String(iso||'').slice(0,10);
 var d=new Date(dateStr+'T00:00:00');
 if(isNaN(d.getTime())) return {cls:'plc-badge--neutral',text:t('Due')+' '+dateStr};
 var n=new Date(), today=new Date(n.getFullYear(),n.getMonth(),n.getDate());
 var diff=Math.round((d-today)/86400000);
 if(diff<0) return {cls:'plc-badge--danger',text:t('Overdue')};
 if(diff===0) return {cls:'plc-badge--warn',text:t('Due today')};
 if(diff===1) return {cls:'plc-badge--warn',text:t('Due tomorrow')};
 if(diff<=7) return {cls:'plc-badge--warn',text:t('Due soon')};
 return {cls:'plc-badge--neutral',text:t('Due')+' '+dateStr};
}
function avatarInitials(u){ var s=String(u||'').replace(/^[^a-zA-Z0-9]+/,''); return (s.slice(0,2)||'?').toUpperCase(); }
/* Principle 26: person fields render display names; uid stays the data key. */
function assigneeName(c,u){ return (c&&c.assigneeNames&&c.assigneeNames[u])||u; }
function boardAssigneeNames(){ var m=Object.create(null); (boardData&&boardData.shares||[]).forEach(function(s){ if(s.ptype==='user'&&s.participantLabel) m[s.participantId]=s.participantLabel; }); (boardData&&boardData.columns||[]).forEach(function(col){ (col.cards||[]).forEach(function(c){ Object.keys(c.assigneeNames||{}).forEach(function(u){ m[u]=c.assigneeNames[u]; }); }); }); return m; }
function humanSize(n){ n=Number(n)||0; if(n<1024) return n+' B'; if(n<1048576) return Math.round(n/1024)+' KB'; return (n/1048576).toFixed(1)+' MB'; }
function drawColumnSwitcher(){
 /* Mobile (≤768, §10): single-column view with column switcher pills above
    the fold. Desktop renders every column; the pills never exist there. */
 var host=qs('#plc-column-switcher'); if(!host) return;
 var cols=(boardData&&boardData.columns)||[];
 host.innerHTML='';
 if(!mobileMq.matches||cols.length<2){ host.hidden=true; return; }
 host.hidden=false;
 cols.forEach(function(col,idx){
  var btn=el('button',{type:'button',class:'plc-column-switcher__pill','aria-pressed':idx===mobileColumn?'true':'false',text:col.title+' ('+(col.cards||[]).length+')'});
  btn.addEventListener('click',function(){ mobileColumn=idx; drawBoard(); });
  host.appendChild(btn);
 });
 /* Scroll affordance: the pill row is horizontally scrollable but shows no
    scrollbar — a right-edge fade while more pills hide off-screen. */
 function syncFade(){ host.classList.toggle('plc-column-switcher--more', host.scrollLeft+host.clientWidth<host.scrollWidth-2); }
 if(!host._fadeBound){ host._fadeBound=true; host.addEventListener('scroll',syncFade,{passive:true}); }
 syncFade();
}
function drawBoard(){ var root=qs('#plc-board'); root.innerHTML=''; var b=boardData.board; document.title=b.title+' — PlanCheck';
 var tl=qs('#plc-timeline-link'); if(tl) tl.href=PLC.appBase()+'/boards/'+boardId+'/timeline';
 var bh=qs('#plc-board-heading'); if(bh) bh.textContent=b.title;
 ensureLabels();
 /* Prune BEFORE painting: a stale id must never paint a filtered board
    with no pressed pill explaining it. */
 pruneFilters();
 drawFilters();
 var cols=boardData.columns||[];
 if(mobileMq.matches&&mobileColumn>=cols.length) mobileColumn=0;
 drawColumnSwitcher();
 var boardEl=el('div',{class:'plc-kanban'},[]);
 var canEdit=['owner','manager','editor'].indexOf(b.role)>=0;
 /* A viewer has no drag, composer or column menu: the drag/add teacher copy
    would be a dead instruction. Never un-hide a dismissed hint. */
 var teacher=qs('#plc-teacher'); if(teacher&&!canEdit) teacher.hidden=true;
 cols.forEach(function(col,colIdx){
   var doneByTitle=/done|finished|complete|completed|erledigt|fertig|abgeschlossen/i.test(col.title);
   var doneTitle=!!col.isDone||doneByTitle;
   var colEl=el('section',{class:'plc-column'+(doneTitle?' plc-column--done':'')+(col.wipBreached?' plc-column--wip':''),'data-column-id':String(col.id),'aria-label':col.title+((doneTitle&&!doneByTitle)?' ('+t('Done')+')':'')},[]);
   var head=el('header',{class:'plc-column__header'},[el('span',{class:'plc-column__marker','aria-hidden':'true'}),el('h3',{text:col.title}),el('span',{class:'plc-badge plc-column__count',text:String(col.wipCount)+(col.wipLimit!=null?'/'+col.wipLimit:'')})]);
   /* Done is not colour-only: the accent already cycles by position, so a
      title that does not say "done" gets an explicit badge (the section's
      aria-label carries the state for AT in every case). */
   if(doneTitle&&!doneByTitle) head.appendChild(el('span',{class:'plc-badge plc-badge--success',text:t('Done')}));
   if(col.wipBreached) head.appendChild(el('span',{class:'plc-badge plc-badge--warn',text:t('WIP limit exceeded')}));
   var listId='plc-column-cards-'+col.id;
   var collapsed=(collapsedColumns||[]).indexOf(col.id)>=0;
   if(collapsed) colEl.classList.add('plc-column--collapsed');
   var collapseBtn=el('button',{type:'button',class:'plc-btn plc-btn--tertiary plc-btn--icon plc-column__collapse','aria-expanded':collapsed?'false':'true','aria-controls':listId,'aria-label':(collapsed?t('Expand column'):t('Collapse column'))+' '+col.title});
   var chev=badgeIcon('chevron-right'); if(chev) collapseBtn.appendChild(chev); else collapseBtn.textContent=collapsed?'\u25b8':'\u25be';
   collapseBtn.addEventListener('click',function(){ toggleColumnCollapsed(col.id); });
   head.appendChild(collapseBtn);
   if(b.role==='owner'||b.role==='manager') head.appendChild(columnMenu(col,colIdx));
   colEl.appendChild(head);
   var list=el('div',{class:'plc-column__cards',id:listId},[]); if(collapsed) list.hidden=true;
   var visible=sortCards(col.cards.filter(cardVisible));
   var lim=shown[col.id]||50; visible.slice(0,lim).forEach(function(c){ list.appendChild(cardEl(c,col,canEdit)); }); if(visible.length>lim) list.appendChild(el('button',{type:'button',class:'plc-btn plc-btn--tertiary',text:t('Show more')+' ('+(visible.length-lim)+')',onclick:function(){ shown[col.id]=lim+50; drawBoard(); }}));
   if(!visible.length) list.appendChild(el('p',{class:'plc-column__empty',text:filterActive()?t('No cards match these filters.'):(canEdit?t('Drop a card here, or add one.'):t('No cards yet'))}));
   if(canEdit){
     if(quickAddColumn===col.id) list.appendChild(quickAddComposer(col));
     else list.appendChild(el('button',{type:'button',class:'plc-btn plc-btn--tertiary plc-add-card',text:t('Add card'),onclick:function(){ quickAddColumn=col.id; drawBoard(); var qi=qs('#plc-quick-add-input'); if(qi) qi.focus(); }}));
   }
   colEl.appendChild(list);
   colEl.addEventListener('dragover',function(ev){ if(ev.dataTransfer) ev.dataTransfer.dropEffect='move'; ev.preventDefault(); colEl.classList.add('plc-column--dragover'); });
   colEl.addEventListener('dragleave',function(ev){ if(ev.relatedTarget&&colEl.contains(ev.relatedTarget)) return; colEl.classList.remove('plc-column--dragover'); });
   colEl.addEventListener('drop',function(ev){ ev.preventDefault(); colEl.classList.remove('plc-column--dragover'); var cid=ev.dataTransfer.getData('text/plain'); if(!cid) return; var after=null,before=null; var cards=Array.prototype.slice.call(list.querySelectorAll('.plc-card')); var idx=cards.length; var y=ev.clientY; for(var i=0;i<cards.length;i++){ var r=cards[i].getBoundingClientRect(); if(y<r.top+r.height/2){idx=i;break;} } if(idx>0){ var prev=cards[idx-1]; after=parseInt(prev.getAttribute('data-card-id'),10); } else if(cards.length){ /* dropping above the first card: the server appends when no hint is sent, so say "before first" explicitly */ before=parseInt(cards[0].getAttribute('data-card-id'),10); } var cardObj=findCard(parseInt(cid,10)); doMove(cardObj,col.id,after,before); });
   if(mobileMq.matches&&colIdx!==mobileColumn) colEl.hidden=true;
   boardEl.appendChild(colEl);
 });
 root.appendChild(boardEl);
 updateFilterCount();
 /* A re-render while the menu is open destroys the focused item; the menu
    itself is reopened from `columnMenuFor`, so put focus back on its
    trigger when focus was lost to <body> (never steal it from a real
    element the user moved to). */
 if(columnMenuFor!==null){ var ae=document.activeElement; if(!ae||ae===document.body){ var mt=qs('.plc-column[data-column-id="'+columnMenuFor+'"] .plc-column__menu-trigger'); if(mt) mt.focus(); } }
 /* The collapse toggle is rebuilt with the column: land on the new one. */
 if(pendingCollapseFocus!==null){ var ct=qs('.plc-column[data-column-id="'+pendingCollapseFocus+'"] .plc-column__collapse'); pendingCollapseFocus=null; if(ct) ct.focus(); }
 /* Below 768px columns stack via CSS (design-system principle 7:
    reflow, don't shrink/hide). No JS column hiding. */
}
function savedViewFilter(v){ return (v&&v.filter)||{}; }
function sameFilterList(a,b){ a=(a||[]).map(String).sort(); b=(b||[]).map(String).sort(); return a.join(',')===b.join(','); }
function isActiveView(v){ var f=savedViewFilter(v); return sameFilterList(f.labels,filterLabels)&&sameFilterList(f.assignees,filterAssignees)&&sameFilterList(f.due,filterDue)&&sameFilterList(f.quick,filterQuick); }
function applySavedView(v){ var f=savedViewFilter(v); filterLabels=(f.labels||[]).map(String); filterAssignees=(f.assignees||[]).map(String); filterDue=(f.due||[]).slice(); filterQuick=(f.quick||[]).slice(); pendingUrlFilters=null; writeFilterUrl(); drawBoard(); }
function loadSavedViews(){ if(!boardId) return Promise.resolve(); return api('/saved-views?boardId='+boardId).then(function(d){ savedViews=Array.isArray(d.views)?d.views:[]; drawSavedViews(); }).catch(function(){ savedViews=[]; drawSavedViews(); }); }
function startViewRename(v,row){
 row.innerHTML='';
 var input=el('input',{type:'text',class:'plc-input',maxlength:'100','aria-label':t('View name')}); input.value=v.name;
 var save=el('button',{type:'button',class:'plc-btn plc-btn--primary',text:t('Save')});
 save.addEventListener('click',function(){ save.disabled=true; api('/saved-views/'+v.id,{method:'PATCH',json:{name:input.value.trim()}}).then(loadSavedViews).catch(function(e){ save.disabled=false; PLC.handleError(e); }); });
 row.appendChild(input); row.appendChild(save); input.focus();
}
function drawSavedViews(){
 var host=qs('#plc-saved-views'); if(!host) return;
 var hadFocus=host.contains(document.activeElement);
 host.innerHTML='';
 var det=el('details',{class:'plc-details plc-saved-views__details'}); det.open=savedViewsOpen;
 det.appendChild(el('summary',{class:'plc-card-detail__disclosure-summary',text:t('Views')}));
 var body=el('div',{class:'plc-card-detail__disclosure-body'},[]);
 if(!savedViews.length) body.appendChild(el('p',{class:'plc-hint',text:t('No saved views yet.')}));
 savedViews.forEach(function(v){
  var row=el('div',{class:'plc-saved-views__row'},[]);
  var active=isActiveView(v);
  var apply=el('button',{type:'button',class:'plc-btn plc-btn--tertiary'+(active?' plc-saved-views__active':''),text:v.name,'aria-pressed':active?'true':'false'});
  apply.addEventListener('click',function(){ applySavedView(v); });
  row.appendChild(apply);
  var ren=el('button',{type:'button',class:'plc-btn plc-btn--tertiary plc-btn--icon','aria-label':t('Rename view')+' '+v.name,text:'\u270e'});
  ren.addEventListener('click',function(){ startViewRename(v,row); });
  row.appendChild(ren);
  var del=el('button',{type:'button',class:'plc-btn plc-btn--tertiary plc-btn--icon','aria-label':t('Delete view')+' '+v.name,text:'\u00d7'});
  del.addEventListener('click',function(){ confirmDialog(t('Delete this view?'),function(){ api('/saved-views/'+v.id,{method:'DELETE'}).then(loadSavedViews).catch(PLC.handleError); }); });
  row.appendChild(del);
  body.appendChild(row);
 });
 var saveRow=el('div',{class:'plc-saved-views__save',hidden:'1'},[]);
 var nameInput=el('input',{type:'text',class:'plc-input',maxlength:'100','aria-label':t('View name'),placeholder:t('View name')});
 var err=el('p',{class:'plc-field-error',role:'alert',hidden:'1'});
 var doSave=el('button',{type:'button',class:'plc-btn plc-btn--primary',text:t('Save')});
 var cancel=el('button',{type:'button',class:'plc-btn plc-btn--tertiary',text:t('Cancel')});
 doSave.addEventListener('click',function(){
  var name=nameInput.value.trim();
  if(!name){ err.textContent=t('Enter a view name.'); err.hidden=false; nameInput.focus(); return; }
  doSave.disabled=true;
  api('/saved-views',{method:'POST',json:{name:name,boardId:boardId,filter:{v:1,labels:filterLabels.map(Number),assignees:filterAssignees.slice(),due:filterDue.slice(),quick:filterQuick.slice()}}}).then(function(){ saveRow.hidden=true; nameInput.value=''; err.hidden=true; return loadSavedViews(); }).catch(function(e){
   doSave.disabled=false; var f=(e&&e.fields)||{};
   if(f.name==='view_name_taken'){ err.textContent=t('A view with this name already exists.'); err.hidden=false; }
   else PLC.handleError(e);
  });
 });
 cancel.addEventListener('click',function(){ saveRow.hidden=true; err.hidden=true; });
 var saveBtn=el('button',{type:'button',class:'plc-btn plc-btn--secondary',text:t('Save view')});
 saveBtn.addEventListener('click',function(){ saveRow.hidden=false; nameInput.focus(); });
 saveRow.appendChild(nameInput); saveRow.appendChild(err); saveRow.appendChild(doSave); saveRow.appendChild(cancel);
 body.appendChild(saveBtn); body.appendChild(saveRow);
 det.appendChild(body);
 det.addEventListener('toggle',function(){ savedViewsOpen=det.open; });
 host.appendChild(det);
 if(hadFocus){ var again=host.querySelector('summary'); if(again) again.focus(); }
}
/* S7 (FM-PV-06): archive browser - one keyset page at a time, restore in place. */
function openArchiveDialog(){
 var canEdit=['owner','manager','editor'].indexOf((boardData&&boardData.board.role)||'')>=0;
 var list=el('ul',{class:'plc-attention-list plc-list--plain'},[]);
 var empty=el('p',{class:'plc-hint',text:t('No archived cards.'),hidden:'1'});
 var err=el('p',{class:'plc-hint',role:'alert',hidden:'1'});
 var more=el('button',{type:'button',class:'plc-btn plc-btn--secondary',text:t('Load more'),hidden:'1'});
 var cursor=null, loading=false;
 function row(c){
  var li=el('li',{class:'plc-attention-item'},[]);
  li.appendChild(el('strong',{text:c.title}));
  li.appendChild(el('span',{class:'plc-attention-due',text:' \u00b7 '+(c.columnTitle||'')+' \u00b7 '+PLC.fmtDateTime(c.deletedAt)}));
  if(canEdit){
   var restore=el('button',{type:'button',class:'plc-btn plc-btn--tertiary',text:t('Restore')});
   restore.addEventListener('click',function(){
    restore.disabled=true;
    api('/cards/'+c.id+'/restore',{method:'POST'}).then(function(){ announce(t('Card restored')); render(); load(true); }).catch(function(e){ restore.disabled=false; PLC.handleError(e); });
   });
   li.appendChild(restore);
  }
  return li;
 }
 function load(reset){
  if(loading) return;
  loading=true; more.disabled=true; err.hidden=true;
  if(reset){ list.innerHTML=''; cursor=null; }
  api('/boards/'+boardId+'/archive?limit=25'+(cursor?'&before='+encodeURIComponent(cursor):'')).then(function(d){
   (Array.isArray(d.entries)?d.entries:[]).forEach(function(c){ list.appendChild(row(c)); });
   cursor=d.nextCursor||null;
   more.hidden=cursor===null;
   empty.hidden=list.children.length>0;
   more.disabled=false; loading=false;
  }).catch(function(){ loading=false; more.disabled=false; err.textContent=t('Could not load the archive.'); err.hidden=false; });
 }
 more.addEventListener('click',function(){ load(false); });
 PLC.openDialog({title:t('Archive'),body:el('div',{class:'plc-form'},[err,list,empty,more]),hideSubmit:true,cancelLabel:t('Close'),onOpen:function(){ load(true); }});
}
function findCard(id){ var found=null; (boardData.columns||[]).forEach(function(col){ col.cards.forEach(function(c){ if(c.id===id) found=c; }); }); return found; }
/* Column actions: one disclosure per column (FM-CB-02). State lives in
   `columnMenuFor`, not the DOM, so drawBoard() can rebuild the board and
   reopen the same menu. Escape closes and returns focus to the trigger;
   an outside click closes without stealing focus. */
function closeColumnMenu(returnFocus){
 var id=columnMenuFor; columnMenuFor=null;
 var menu=id!==null?document.getElementById('plc-column-menu-'+id):null;
 var trigger=menu&&menu.parentNode?menu.parentNode.querySelector('.plc-column__menu-trigger'):null;
 if(menu) menu.hidden=true;
 if(trigger){ trigger.setAttribute('aria-expanded','false'); if(returnFocus) trigger.focus(); }
}
function columnMenu(col,colIdx){
 var colsNow=boardData.columns;
 var wrap=el('div',{class:'plc-column__menu-wrap'},[]);
 var menuId='plc-column-menu-'+col.id;
 var trigger=el('button',{type:'button',class:'plc-btn plc-btn--tertiary plc-btn--icon plc-column__menu-trigger','aria-label':t('Column actions')+': '+col.title,'aria-expanded':'false','aria-controls':menuId,'aria-haspopup':'true'});
 var icon=badgeIcon('menu'); if(icon) trigger.appendChild(icon); else trigger.textContent='\u22ee';
 var menu=el('ul',{id:menuId,class:'plc-column__menu','aria-label':t('Column actions')+': '+col.title,hidden:'1'},[]);
 function addItem(label,action,opts){
  opts=opts||{};
  var btn=el('button',{type:'button',class:'plc-btn plc-btn--tertiary plc-column__menu-item'+(opts.danger?' plc-column__menu-item--danger':''),'data-column-action':action,text:label});
  if(opts.disabled) btn.disabled=true;
  btn.addEventListener('click',function(){ if(opts.disabled) return; closeColumnMenu(true); if(opts.run) opts.run(); });
  menu.appendChild(el('li',{},[btn]));
 }
 addItem(t('Column settings')+'\u2026','settings',{run:function(){ openColumnSettings(col); }});
 addItem(t('Move left'),'left',{disabled:colIdx===0,run:function(){ reorderColumn(colIdx,colIdx-1); }});
 addItem(t('Move right'),'right',{disabled:colIdx===colsNow.length-1,run:function(){ reorderColumn(colIdx,colIdx+1); }});
 addItem(t('Delete column')+'\u2026','delete',{danger:true,run:function(){ openColumnDelete(col); }});
 trigger.addEventListener('click',function(ev){
  ev.stopPropagation();
  if(columnMenuFor===col.id){ closeColumnMenu(true); return; }
  closeColumnMenu(false);
  columnMenuFor=col.id;
  menu.hidden=false;
  trigger.setAttribute('aria-expanded','true');
 });
 /* Tabbing out closes the disclosure: an open menu floating over cards
    while focus is elsewhere is a dead overlay (focus moving from the
    trigger into the menu stays inside wrap). relatedTarget null means the
    focused node was REMOVED (drawBoard re-render) - the spec requires the
    menu to survive that, so only a real move to an outside element closes. */
 wrap.addEventListener('focusout',function(ev){
  if(columnMenuFor!==col.id) return;
  var next=ev.relatedTarget;
  if(!next||wrap.contains(next)) return;
  window.setTimeout(function(){ if(columnMenuFor===col.id&&!wrap.contains(document.activeElement)) closeColumnMenu(false); },0);
 });
 if(columnMenuFor===col.id){ menu.hidden=false; trigger.setAttribute('aria-expanded','true'); }
 wrap.appendChild(trigger); wrap.appendChild(menu);
 return wrap;
}
function reorderColumn(from,to){
 var colsNow=boardData.columns;
 if(to<0||to>=colsNow.length) return;
 var ids=colsNow.map(function(x){ return x.id; });
 var moved=ids.splice(from,1)[0]; ids.splice(to,0,moved);
 api('/boards/'+boardId+'/columns/reorder',{method:'POST',json:{columnIds:ids}}).then(function(){
  announce(t('Columns reordered'));
  return render().then(function(){ var trg=qs('.plc-column[data-column-id="'+moved+'"] .plc-column__menu-trigger'); if(trg) trg.focus(); });
 }).catch(PLC.handleError);
}
function cardEl(c,col,canEdit){ var node=el('article',{class:'plc-card plc-kanban-card','data-card-id':String(c.id),tabindex:'0','aria-label':c.title,'aria-haspopup':'dialog'},[]);
 /* §10: dnd is a desktop affordance; below 768px the Move dialog is the path. */
 if(canEdit&&!mobileMq.matches){ node.draggable=true; node.addEventListener('dragstart',function(ev){ ev.dataTransfer.setData('text/plain',String(c.id)); ev.dataTransfer.effectAllowed='move'; node.classList.add('plc-kanban-card--dragging'); }); node.addEventListener('dragend',function(){ node.classList.remove('plc-kanban-card--dragging'); }); }
 /* A card is a card-shaped control: Enter/Space activate the primary
    action (open), matching standard activation semantics. Move lives in
    the detail dialog and in desktop drag. The ev.target guard keeps keys
    pressed inside a future inner control from being hijacked. */
 node.addEventListener('keydown',function(ev){ if(ev.target!==node) return; if(ev.key==='Enter'||ev.key===' '||ev.key==='Spacebar'){ ev.preventDefault(); openCard(c); } });
 node.addEventListener('click',function(){ openCard(c); });
 node.appendChild(el('h4',{text:c.title}));
 var badges=el('div',{class:'plc-badge-row'},[]);
 if(c.checklist&&c.checklist.total) badges.appendChild(badgeWithIcon('check-circle','plc-badge plc-badge--neutral',c.checklist.done+'/'+c.checklist.total));
 if(c.dueAt){ var ds=dueState(c.dueAt); var dueBadge=badgeWithIcon('calendar','plc-badge '+ds.cls,ds.text); dueBadge.setAttribute('title',String(c.dueAt).slice(0,10)); badges.appendChild(dueBadge); }
 if(c.bookedMinutes) badges.appendChild(badgeWithIcon('calendar-clock','plc-badge plc-badge--success',c.bookedMinutes+' min'));
 if(c.attachmentCount) badges.appendChild(iconBadge('paperclip','plc-badge plc-badge--neutral',String(c.attachmentCount),t('Attachments'),'attachments'));
 /* S4 (FM-CO-04): comment count. The shared `message` icon is not in this app's
    catalog, so the badge renders the text count + sr label (spec AC-4 fallback,
    never an empty badge). */
 if(c.commentCount) badges.appendChild(iconBadge('message','plc-badge plc-badge--neutral',String(c.commentCount),t('Comments'),'comments'));
 if(c.descriptionMd) badges.appendChild(iconBadge('file-text','plc-badge plc-badge--neutral','',t('Has description'),'description'));
 /* S5 (FM-SG-02): blocked is never colour-only - text + sr label, reason as title. */
 if(c.blocked){ var blockedBadge=badgeWithIcon('blocks','plc-badge plc-badge--danger',t('Blocked')); blockedBadge.setAttribute('data-badge','blocked'); if(c.blockedReason) blockedBadge.setAttribute('title',c.blockedReason); badges.appendChild(blockedBadge); }
 /* S8 (FM-DP-03): a recurring card says so with icon + sr label. */
 if(c.recurrence) badges.appendChild(iconBadge('repeat','plc-badge plc-badge--neutral','',t('Repeats'),'recurrence'));
 /* S8 (FM-DP-04): dependency signal, text + sr label, distinct from the manual Blocked badge. */
 if(c.blockedByCount) badges.appendChild(iconBadge('blocks','plc-badge plc-badge--warn',String(c.blockedByCount),t('Blocked by'),'blocked-by'));
 (c.assignees||[]).forEach(function(u){ var an=assigneeName(c,u); badges.appendChild(el('span',{class:'plc-avatar',title:an,'aria-hidden':'true',text:avatarInitials(an)})); });
 (c.labelIds||[]).forEach(function(id){ var lab=labels.filter(function(x){return x.id===id;})[0]; if(lab){ var lb=el('span',{class:'plc-badge plc-badge--info plc-badge--label','data-color':lab.colorKey||''}); lb.appendChild(el('span',{class:'plc-badge__dot','aria-hidden':'true'})); lb.appendChild(document.createTextNode(lab.title)); badges.appendChild(lb); } });
 node.appendChild(badges);
 return node; }
function openMove(card){ moveCard=card; var colSel=el('select',{id:'plc-move-column',name:'columnId','aria-label':t('Column')}); (boardData.columns||[]).forEach(function(col){ colSel.appendChild(el('option',{value:String(col.id),text:col.title,selected:col.id===card.columnId})); }); var posSel=el('select',{id:'plc-move-position',name:'position','aria-label':t('Position')}); var body=el('div',{class:'plc-form'},[el('div',{class:'plc-field'},[el('label',{class:'plc-label','for':'plc-move-column',text:t('Column')}),colSel]),el('div',{class:'plc-field'},[el('label',{class:'plc-label','for':'plc-move-position',text:t('Position')}),posSel])]); PLC.openDialog({title:t('Move card'),body:body,submitLabel:t('Move'),onSubmit:function(fd,dlgApi){ var colId=parseInt(fd.get('columnId'),10); var v=String(fd.get('position')||''); var after=v&&v.indexOf('before:')!==0?parseInt(v,10):null; var before=v&&v.indexOf('before:')===0?parseInt(v.slice(7),10):null; if(dlgApi) dlgApi.close(); return doMove(moveCard,colId,after,before); }}); fillPositions(true); }
function fillPositions(preferCurrent){ var colId=parseInt(qs('#plc-move-column').value,10); var pos=qs('#plc-move-position'); pos.innerHTML=''; var col=(boardData.columns||[]).filter(function(c){return c.id===colId;})[0]; if(!col) return; var siblings=col.cards.filter(function(c){ return !moveCard||c.id!==moveCard.id; }); siblings.forEach(function(c){ pos.appendChild(el('option',{value:String(c.id),text:t('After')+': '+c.title})); }); pos.appendChild(el('option',{value:'',text:t('At end')})); if(siblings.length) pos.appendChild(el('option',{value:'before:'+siblings[0].id,text:t('At start')})); /* Default = where the card already is; a bare "Move" must never silently reorder it. */ var want=''; if(preferCurrent&&moveCard&&colId===moveCard.columnId){ var idx=col.cards.map(function(c){return c.id;}).indexOf(moveCard.id); if(idx===0&&siblings.length) want='before:'+siblings[0].id; else if(idx>0&&idx<col.cards.length-1) want=String(col.cards[idx-1].id); } pos.value=want; }
document.addEventListener('change',function(ev){ if(ev.target&&ev.target.id==='plc-move-column') fillPositions(false); });
function openColumnDelete(col){
 deleteColumn=col;
 var others=(boardData.columns||[]).filter(function(c2){ return c2.id!==col.id; });
 var cardCount=(col.cards||[]).length;
 /* No destination AND cards to move: the server would 422 on submit. Say so
    up front and disable the action instead of a generic error toast. */
 var noHome=others.length===0&&cardCount>0;
 var sel=el('select',{id:'plc-column-delete-destination',name:'destinationColumnId','aria-label':t('Move cards to')});
 others.forEach(function(c2){ sel.appendChild(el('option',{value:String(c2.id),text:c2.title})); });
 var fields=[el('div',{class:'plc-field'},[el('label',{class:'plc-label','for':'plc-column-delete-destination',text:t('Move cards to')}),sel])];
 if(noHome) fields.push(el('p',{class:'plc-callout plc-callout--warning',text:t('This is the only column. Create another column first, or move the cards out.')}));
 var body=el('div',{class:'plc-form'},fields);
 PLC.openDialog({title:t('Delete column')+': '+col.title,body:body,submitLabel:t('Delete column'),danger:true,
  onOpen:function(api2){ if(!noHome) return; var sub=api2.dialog.querySelector('button[type=submit]'); if(sub){ sub.disabled=true; sub.setAttribute('aria-disabled','true'); } },
  onSubmit:function(fd,dlgApi){ var dest=fd.get('destinationColumnId')?parseInt(fd.get('destinationColumnId'),10):null; var target=deleteColumn; return api('/boards/'+boardId+'/columns/'+target.id,{method:'DELETE',json:{destinationColumnId:dest}}).then(function(){ if(dlgApi) dlgApi.close(); announce(t('Deleted')); return render().then(function(){ var trg=qs('.plc-column .plc-column__menu-trigger'); if(trg) trg.focus(); else { var add=qs('#plc-add-column-btn'); if(add) add.focus(); } }); }); }});
}
/* Column settings (FM-CB-02): title, WIP limit, done flag. Only changed
   fields are sent; wipLimit is sent as null (key present) when cleared
   because the server branches on array_key_exists. */
function openColumnSettings(col){
 var titleId='plc-column-settings-title', wipId='plc-column-settings-wip', doneId='plc-column-settings-done', wipHintId='plc-column-settings-wip-hint', doneHintId='plc-column-settings-done-hint';
 /* No native required/min here: the kernel's native-validity path would
    show the browser's generic bubble and skip the app's plain-language
    message + focus-to-field. Validation is app-owned in onSubmit. */
 var titleInput=el('input',{type:'text',id:titleId,name:'title',class:'plc-input',maxlength:'190',autocomplete:'off','aria-required':'true'});
 titleInput.value=col.title;
 var wipInput=el('input',{type:'number',id:wipId,name:'wipLimit',class:'plc-input',step:'1',inputmode:'numeric','aria-describedby':wipHintId});
 /* step=1 keeps the integer affordance, but the kernel runs the form's
    native validity check before onSubmit: a fractional value (2.5) would
    surface the browser's generic step-mismatch bubble and never reach the
    app's plain-language validation. Cancel that one native path and show
    the specified inline message instead; every other invalid control keeps
    the kernel behaviour. */
 wipInput.addEventListener('invalid',function(ev){ ev.preventDefault(); PLC.clearFieldError(wipInput); wipInput.setAttribute('aria-describedby',wipHintId); PLC.markFieldError(wipInput,t('WIP limit must be 1 or more.')); });
 if(col.wipLimit!=null) wipInput.value=String(col.wipLimit);
 var doneInput=el('input',{type:'checkbox',role:'switch',id:doneId,name:'isDone',class:'plc-switch-field__input','aria-describedby':doneHintId});
 doneInput.checked=!!col.isDone;
 var body=el('div',{class:'plc-form'},[
  el('div',{class:'plc-field'},[el('label',{class:'plc-label','for':titleId,text:t('Column title')}),titleInput]),
  el('div',{class:'plc-field'},[el('label',{class:'plc-label','for':wipId,text:t('WIP limit')}),wipInput,el('p',{class:'plc-hint',id:wipHintId,text:t('Leave empty for no limit.')})]),
  el('div',{class:'plc-switch-field'},[
   doneInput,
   el('label',{class:'plc-switch-field__label','for':doneId},[
    el('span',{class:'plc-switch-field__track','aria-hidden':'true'}),
    el('span',{class:'plc-switch-field__text'},[
     el('span',{text:t('Done column')}),
     el('span',{class:'plc-switch-field__hint',id:doneHintId,text:t('Cards in this column count as done.')})
    ])
   ])
  ])
 ]);
 PLC.openDialog({title:t('Column settings')+': '+col.title,body:body,submitLabel:t('Save'),onSubmit:function(fd,dlgApi){
  PLC.clearFieldError(titleInput); PLC.clearFieldError(wipInput);
  /* clearFieldError also drops a describedby it did not add; re-assert the
     persistent hint so the next marked error keeps it in the chain. */
  wipInput.setAttribute('aria-describedby',wipHintId);
  var newTitle=titleInput.value.trim();
  if(!newTitle){ PLC.markFieldError(titleInput,t('Enter a column title.')); titleInput.focus(); return false; }
  var wipRaw=String(wipInput.value).trim(); var newWip=null;
  if(wipRaw!==''){ if(!/^\d+$/.test(wipRaw)||parseInt(wipRaw,10)<1){ PLC.markFieldError(wipInput,t('WIP limit must be 1 or more.')); wipInput.focus(); return false; } newWip=parseInt(wipRaw,10); }
  var payload={};
  if(newTitle!==col.title) payload.title=newTitle;
  if(newWip!==col.wipLimit) payload.wipLimit=newWip;
  if(doneInput.checked!==!!col.isDone) payload.isDone=doneInput.checked;
  if(!Object.keys(payload).length) return;
  return api('/boards/'+boardId+'/columns/'+col.id,{method:'PATCH',json:payload}).then(function(){
   if(dlgApi) dlgApi.close();
   announce(t('Column updated'));
   return render().then(function(){ var trg=qs('.plc-column[data-column-id="'+col.id+'"] .plc-column__menu-trigger'); if(trg) trg.focus(); });
  }).catch(function(e){
   var f=(e&&e.fields)||{};
   if(f.title==='title_invalid'){ PLC.markFieldError(titleInput,t('Enter a column title.')); titleInput.focus(); return false; }
   if(f.wip_limit==='wip_invalid'){ PLC.markFieldError(wipInput,t('WIP limit must be 1 or more.')); wipInput.focus(); return false; }
   throw e;
  });
 }});
}
function doMove(card,colId,after,before){ if(!card) return Promise.resolve(); return api('/cards/'+card.id+'/move',{method:'POST',json:{columnId:colId,afterCardId:after,beforeCardId:before,expectedRevision:card.revision}}).then(function(d){ announce(t('Moved')+' "'+card.title+'"'+(d.wipExceeded?' · '+t('WIP limit exceeded'):'')); movedCardId=card.id; var rp=render(); if(rp&&rp.then) return rp.then(function(){ highlightMovedCard(); var n=qs('.plc-kanban-card[data-card-id="'+card.id+'"]'); if(n) n.focus(); }); highlightMovedCard(); }).catch(function(e){ if(e.status===409){ announce(t('This card was changed. Showing latest.')); render(); } else PLC.handleError(e); }); }
/* FM-CB-05: the moved card confirms itself once the re-render is done.
   animationend removes the class; the 600ms timer is the guaranteed
   fallback (reduced motion has no animation to end). */
function highlightMovedCard(){
 if(movedCardId===null) return;
 var card=qs('.plc-kanban-card[data-card-id="'+movedCardId+'"]'); movedCardId=null;
 if(!card) return;
 card.classList.add('plc-kanban-card--moved');
 var done=false;
 function clear(){ if(done) return; done=true; card.classList.remove('plc-kanban-card--moved'); }
 card.addEventListener('animationend',clear);
 window.setTimeout(clear,600);
}
function promptText(label){ return PLC.inputDialog(label,label,{submitLabel:t('Create')}); }
/* Inline capture, Trello-style: Enter adds and keeps the composer open for
   the next card, Escape returns focus to the Add-card trigger. A modal for
   one required field was pure friction. */
function quickAddComposer(col){
 var input=el('input',{type:'text',id:'plc-quick-add-input',class:'plc-input',maxlength:'500',autocomplete:'off','aria-label':t('Card title'),placeholder:t('Card title')});
 var add=el('button',{type:'button',class:'plc-btn plc-btn--primary',text:t('Add card')}); add.disabled=true;
 var cancel=el('button',{type:'button',class:'plc-btn plc-btn--tertiary',text:t('Cancel')});
 function closeComposer(){ quickAddColumn=null; drawBoard(); var trigger=qs('.plc-column[data-column-id="'+col.id+'"] .plc-add-card'); if(trigger) trigger.focus(); }
 function submit(){
  var title=input.value.trim(); if(!title) return;
  add.disabled=true;
  api('/boards/'+boardId+'/cards',{method:'POST',json:{columnId:col.id,title:title}}).then(function(){
   announce(t('Card added'));
   return render().then(function(){ var qi=qs('#plc-quick-add-input'); if(qi) qi.focus(); });
  }).catch(function(e){ add.disabled=false; PLC.handleError(e); });
 }
 input.addEventListener('input',function(){ add.disabled=!input.value.trim(); });
 input.addEventListener('keydown',function(ev){
  if(ev.key==='Enter'){ ev.preventDefault(); submit(); }
  else if(ev.key==='Escape'){ ev.preventDefault(); ev.stopPropagation(); closeComposer(); }
 });
 add.addEventListener('click',submit);
 cancel.addEventListener('click',closeComposer);
 return el('div',{class:'plc-quick-add'},[input,el('div',{class:'plc-quick-add__actions'},[cancel,add])]);
}
var cardDlg=null; // {api:{dialog,body,close}, card:object} — one card dialog at a time.
function openCard(card){ refreshCard(card.id); }
/* Deep links (#card-<id>) are emitted by the timeline, unified search and
   the Activity provider; honoring them here keeps those entry points from
   dead-ending on the board. */
function openHashCard(){ var m=String(location.hash||'').match(/^#card-(\d+)(?:-comment-(\d+))?$/); if(!m) return; pendingCommentId=m[2]?parseInt(m[2],10):null; refreshCard(parseInt(m[1],10)); }
window.addEventListener('hashchange',openHashCard);
// Refresh re-fills the OPEN dialog's body instead of stacking a new
// dialog on top (D-LANE-3): a stacked copy resurfaced underneath on
// close, e.g. the comment composer re-showing a stale card.
function refreshCard(cardId){
 api('/cards/'+cardId).then(function(d){
  var c=d.card;
  var fill=function(){
   if(cardDlg&&cardDlg.api.dialog.open){
    cardDlg.card=c;
    fillCardDialog(cardDlg.api,c);
    return;
   }
   var body=el('div',{id:'plc-card-dialog-body'});
   /* Detail view has nothing to submit — every action fires immediately —
      so the kernel renders Cancel only via hideSubmit: one Close button,
      initial focus lands on it, and Escape works from first paint. */
   var api2=PLC.openDialog({title:c.title,body:body,wide:true,hideSubmit:true,cancelLabel:t('Close')});
   cardDlg={api:api2,card:c};
   api2.dialog.addEventListener('close',function(){ cardDlg=null; if(/^#card-\d+(?:-comment-\d+)?$/.test(location.hash)){ try{ history.replaceState(null,'',location.pathname+location.search); }catch(e){} } });
   fillCardDialog(api2,c);
  };
  /* Label chips render from the board-load labels global; a label created
     in-session (or assigned via API) is absent there until reload, so the
     dialog silently dropped its chip. Refetch when this card references
     label ids the global does not know yet. */
  var unknownLabel=(c.labelIds||[]).some(function(id){ return !labels.some(function(l){ return l.id===id; }); });
  if(unknownLabel){
   return api('/boards/'+boardId+'/labels').then(function(ld){ labels=ld.labels||[]; }).catch(function(){}).then(fill);
  }
  fill();
 }).catch(PLC.handleError);
}
function fillCardDialog(api2,c){
 /* Refill only our own host (#plc-card-dialog-body from refreshCard).
    Clearing api2.body would eject that host from the DOM and bookTime()
    would then append its form to null. */
 var host=api2.body.querySelector('#plc-card-dialog-body')||api2.body; host.innerHTML='';
 var head=api2.dialog.querySelector('.plc-dialog__title'); if(head) head.textContent=c.title;
 var canEdit=['owner','manager','editor'].indexOf(c.role)>=0;
 var root=el('div',{class:'plc-card-detail'},[]);
 function section(title,headExtra){
  var s=el('section',{class:'plc-card-detail__section'},[]);
  var h=el('div',{class:'plc-card-detail__section-head'},[el('h3',{class:'plc-card-detail__title',text:title})]);
  if(headExtra) h.appendChild(headExtra);
  s.appendChild(h); root.appendChild(s); return s;
 }
 /* Summary: what this card is at a glance (chips), then the three things
    a member does from here. The old labelled meta grid stacked four
    full-width rows at 320px; rare fields (start, booked) stay in the edit
    and book-time surfaces where they are acted on. */
 var summary=el('div',{class:'plc-card-detail__summary'},[]);
 var chips=el('div',{class:'plc-card-detail__chips'},[]);
 chips.appendChild(el('span',{class:'plc-badge plc-badge--neutral',text:columnTitleById(c.columnId)||t('Column')}));
 if(c.dueAt){ var ds2=dueState(c.dueAt); chips.appendChild(el('span',{class:'plc-badge '+ds2.cls,text:ds2.text,title:String(c.dueAt).slice(0,10)})); }
 if(c.startAt) chips.appendChild(el('span',{class:'plc-badge plc-badge--neutral',text:t('Start')+': '+String(c.startAt).slice(0,10)}));
 if(c.blocked){ var bchip=el('span',{class:'plc-badge plc-badge--danger',text:t('Blocked')+(c.blockedReason?' \u00b7 '+c.blockedReason:'')}); if(c.blockedReason) bchip.setAttribute('title',c.blockedReason); chips.appendChild(bchip); }
 if(c.recurrence) chips.appendChild(el('span',{class:'plc-badge plc-badge--neutral',text:t('Repeats')}));
 if(c.estMinutes!=null) chips.appendChild(el('span',{class:'plc-badge plc-badge--neutral',text:t('Estimate')+': '+c.estMinutes+' '+t('Minutes')}));
 (c.assignees||[]).forEach(function(u){ var an=assigneeName(c,u); chips.appendChild(el('span',{class:'plc-card-detail__person'},[el('span',{class:'plc-avatar',title:an,'aria-hidden':'true',text:avatarInitials(an)}),el('span',{text:an})])); });
 var labObjs=(c.labelIds||[]).map(function(id){ return labels.filter(function(x){return x.id===id;})[0]||null; }).filter(function(x){return x!==null;});
 labObjs.forEach(function(lab){ var lb2=el('span',{class:'plc-badge plc-badge--info plc-badge--label','data-color':lab.colorKey||''}); lb2.appendChild(el('span',{class:'plc-badge__dot','aria-hidden':'true'})); lb2.appendChild(document.createTextNode(lab.title)); chips.appendChild(lb2); });
 summary.appendChild(chips);
 var me=currentUid();
 if(canEdit){
  var toolbar=el('div',{class:'plc-card-detail__toolbar'},[]);
  toolbar.appendChild(el('button',{type:'button',class:'plc-btn plc-btn--primary',text:t('Edit card'),onclick:function(){ openCardEdit(c); }}));
  toolbar.appendChild(el('button',{type:'button',class:'plc-btn plc-btn--secondary',text:t('Move card'),onclick:function(){ if(cardDlg&&cardDlg.api) cardDlg.api.close(); openMove(c); }}));
  if(me){
   var mine=(c.assignees||[]).indexOf(me)>=0;
   var assignBtn=el('button',{type:'button',class:'plc-btn plc-btn--secondary','aria-pressed':mine?'true':'false',text:t('Assign to me')});
   assignBtn.addEventListener('click',function(){
    assignBtn.disabled=true;
    var next=(c.assignees||[]).filter(function(u){ return u!==me; });
    if(!mine) next.push(me);
    api('/cards/'+c.id+'/assignees',{method:'PUT',json:{assignees:next,expectedRevision:c.revision}}).then(function(){ announce(mine?t('Unassigned from you'):t('Assigned to you')); refreshCard(c.id); render(); }).catch(function(e){ assignBtn.disabled=false; PLC.handleError(e); });
   });
   toolbar.appendChild(assignBtn);
  }
  summary.appendChild(toolbar);
 }
 /* Watching is a read preference: viewers may watch too (S4 FM-CO-01).
    The server is the authority; the button only reflects its answer. */
 var watchBtn=el('button',{type:'button',class:'plc-btn plc-btn--secondary','aria-pressed':c.watching?'true':'false'});
 var bell=badgeIcon('bell'); if(bell){ watchBtn.appendChild(bell); watchBtn.appendChild(document.createTextNode(' ')); }
 watchBtn.appendChild(document.createTextNode(c.watching?t('Watching'):t('Watch')));
 watchBtn.addEventListener('click',function(){
  watchBtn.disabled=true;
  api('/cards/'+c.id+'/watch',{method:c.watching?'DELETE':'POST'}).then(function(d){
   c.watching=!!d.watching; if(typeof d.watcherCount==='number') c.watcherCount=d.watcherCount;
   announce(c.watching?t('Watching this card'):t('Stopped watching'));
   refreshCard(c.id);
  }).catch(function(e){ watchBtn.disabled=false; PLC.handleError(e); });
 });
 var watchRow=el('div',{class:'plc-card-detail__actions-row'},[watchBtn]);
 if(c.watcherCount>0) watchRow.appendChild(el('span',{class:'plc-badge plc-badge--neutral'},[el('span',{class:'plc-sr-only',text:t('Watchers')}),document.createTextNode(String(c.watcherCount))]));
 summary.appendChild(watchRow);
 root.appendChild(summary);
 /* Description: readable when present, editable in place when the role
    allows it. The empty state is an affordance, not a heading plus a dead
    sentence. PATCH carries the revision this dialog rendered, so a
    concurrent change surfaces as 409 with the latest card. Title and meta
    stay in the edit modal (kernel header surgery — deliberate scope cut). */
 var dsec=section(t('Description'));
 var descHtmlNode=null;
 if(c.descriptionHtml){ descHtmlNode=el('div',{class:'plc-card-html',html:c.descriptionHtml}); dsec.appendChild(descHtmlNode); }
 if(canEdit){
  var descBtn=el('button',{type:'button',class:'plc-btn plc-btn--tertiary plc-card-detail__add',text:c.descriptionHtml?t('Edit description'):t('Add description')});
  descBtn.addEventListener('click',function(){
   if(descHtmlNode) descHtmlNode.hidden=true;
   descBtn.hidden=true;
   var ta=el('textarea',{class:'plc-textarea',name:'descriptionMd',id:'plc-card-desc-'+c.id,rows:'5','aria-label':t('Description')});
   ta.value=c.descriptionMd||'';
   var save=el('button',{type:'button',class:'plc-btn plc-btn--primary',text:t('Save')});
   var cancel=el('button',{type:'button',class:'plc-btn plc-btn--tertiary',text:t('Cancel')});
   function submit(){
    if(save.disabled) return;
    save.disabled=true;
    api('/cards/'+c.id,{method:'PATCH',json:{descriptionMd:ta.value===''?null:ta.value,expectedRevision:c.revision}}).then(function(){
     announce(t('Description saved')); refreshCard(c.id); render();
    }).catch(function(e){
     save.disabled=false;
     if(e.status===409){ announce(t('This card was changed. Showing latest.')); refreshCard(c.id); render(); }
     else PLC.handleError(e);
    });
   }
   save.addEventListener('click',submit);
   cancel.addEventListener('click',function(){ refreshCard(c.id); });
   ta.addEventListener('keydown',function(ev){
    if(ev.key==='Enter'&&(ev.ctrlKey||ev.metaKey)){ ev.preventDefault(); submit(); }
    else if(ev.key==='Escape'){ ev.preventDefault(); refreshCard(c.id); }
   });
   var wrap=el('div',{class:'plc-card-detail__editor'},[ta,el('p',{class:'plc-hint',text:t('Markdown is supported. Ctrl+Enter saves.')}),el('div',{class:'plc-card-detail__actions-row'},[cancel,save])]);
   dsec.appendChild(wrap);
   ta.focus();
  });
  /* The label carries the action: no extra row for an empty description. */
  dsec.children[0].appendChild(descBtn);
 } else if(!c.descriptionHtml) dsec.appendChild(el('p',{class:'plc-hint plc-card-detail__empty',text:t('No description yet.')}));
 /* Checklist — each item is a real <label> around its checkbox: the
    shared form-controls alignment only applies to label-wrapped
    checkboxes, and the label text is the control's accessible name
    (a bare input + text node had neither alignment nor a name). */
 var items=c.checkitems||[];
 if(items.length||canEdit){
  var doneN=items.filter(function(it){ return it.isDone; }).length;
  var csec=section(t('Checklist'),items.length?el('span',{class:'plc-card-detail__count',text:t('%s of %s done',[doneN,items.length])}):null);
  if(items.length){
   var fill=el('div',{class:'plc-card-detail__progress-fill'}); fill.style.width=Math.round(doneN*100/items.length)+'%';
   csec.appendChild(el('div',{class:'plc-card-detail__progress',role:'progressbar','aria-label':t('Checklist'),'aria-valuemin':'0','aria-valuemax':String(items.length),'aria-valuenow':String(doneN)},[fill]));
   var ul=el('ul',{class:'plc-checklist'},[]);
   items.forEach(function(it){
    var cb=el('input',{type:'checkbox'}); cb.checked=it.isDone; cb.disabled=!canEdit;
    cb.addEventListener('change',function(){ api('/cards/'+c.id+'/checkitems/'+it.id,{method:'PATCH',json:{isDone:cb.checked,expectedRevision:c.revision}}).then(function(){ refreshCard(c.id); render(); }).catch(function(e){ if(e.status===409){ announce(t('This card was changed. Showing latest.')); refreshCard(c.id); render(); } else PLC.handleError(e); }); });
    var lab=el('label',{class:'plc-checklist__label'+(it.isDone?' plc-checklist__label--done':'')},[cb,el('span',{class:'plc-checklist__text',text:it.title})]);
    var itemRow=el('li',{class:'plc-checklist__item'},[lab]);
    if(canEdit){
     var delIt=el('button',{type:'button',class:'plc-btn plc-btn--tertiary plc-btn--icon','aria-label':t('Delete checklist item')+' '+it.title,text:'\u00d7'});
     delIt.addEventListener('click',function(){ delIt.disabled=true; api('/cards/'+c.id+'/checkitems/'+it.id,{method:'DELETE'}).then(function(){ refreshCard(c.id); render(); }).catch(function(e){ delIt.disabled=false; PLC.handleError(e); }); });
     itemRow.appendChild(delIt);
    }
    ul.appendChild(itemRow);
   });
   csec.appendChild(ul);
  }
  if(canEdit){
   /* Inline add — one less stacked prompt dialog. */
   var newItemInput=el('input',{type:'text',class:'plc-input','aria-label':t('Checklist item'),placeholder:t('New checklist item'),maxlength:'500',autocomplete:'off'});
   var addBtn=el('button',{type:'button',class:'plc-btn plc-btn--secondary',text:t('Add checklist item')}); addBtn.disabled=true;
   function submitItem(){ var title=newItemInput.value.trim(); if(!title) return; addBtn.disabled=true; api('/cards/'+c.id+'/checkitems',{method:'POST',json:{title:title}}).then(function(){ refreshCard(c.id); render(); }).catch(function(e){ addBtn.disabled=false; PLC.handleError(e); }); }
   addBtn.addEventListener('click',submitItem);
   newItemInput.addEventListener('input',function(){ addBtn.disabled=!newItemInput.value.trim(); });
   newItemInput.addEventListener('keydown',function(ev){ if(ev.key==='Enter'){ ev.preventDefault(); submitItem(); } });
   csec.appendChild(el('div',{class:'plc-card-detail__add-row'},[newItemInput,addBtn]));
  }
 }
 /* Attachments (MH-05): list + upload + download + delete. The download
    endpoint is session-authenticated and always serves
    Content-Disposition: attachment (NN-11) — never inline. Collapsed by
    default: an empty upload form must not outrank the card's content. */
 var atts=c.attachments||[];
 if(atts.length||canEdit){
  var adet=el('details',{class:'plc-details plc-card-detail__disclosure'},[]);
  adet.appendChild(el('summary',{class:'plc-card-detail__disclosure-summary',text:t('Attachments')+(atts.length?' ('+atts.length+')':'')}));
  var asec=el('div',{class:'plc-card-detail__disclosure-body'},[]);
  if(atts.length){
   var alist=el('ul',{class:'plc-attachment-list'},[]);
   atts.forEach(function(a){
    var name=a.displayName||t('Attachment');
    var row=el('li',{class:'plc-attachment'},[]);
    /* fetch+blob download: the endpoint requires the session requesttoken,
       and putting it in an href would leak it into history/logs. */
    var dlBtn=el('button',{type:'button',class:'plc-attachment__name plc-btn plc-btn--tertiary',text:name});
    dlBtn.addEventListener('click',function(){ dlBtn.disabled=true; PLC.download('/cards/'+c.id+'/attachments/'+a.id+'/download').then(function(blob){ PLC.saveBlob(blob,name); }).catch(PLC.handleError).then(function(){ dlBtn.disabled=false; }); });
    row.appendChild(dlBtn);
    if(a.size!=null) row.appendChild(el('span',{class:'plc-attachment__size',text:humanSize(a.size)}));
    if(canEdit){
     var rm=el('button',{type:'button',class:'plc-btn plc-btn--tertiary plc-btn--icon','aria-label':t('Delete attachment')+' '+name,text:'\u00d7'});
     rm.addEventListener('click',function(){ rm.disabled=true; api('/cards/'+c.id+'/attachments/'+a.id,{method:'DELETE'}).then(function(){ refreshCard(c.id); }).catch(function(e){ rm.disabled=false; PLC.handleError(e); }); });
     row.appendChild(rm);
    }
    alist.appendChild(row);
   });
   asec.appendChild(alist);
  } else asec.appendChild(el('p',{class:'plc-hint plc-card-detail__empty',text:t('No attachments yet.')}));
  if(canEdit){
   var fileId='plc-attach-file-'+c.id;
   var fileInput=el('input',{type:'file',id:fileId,class:'plc-input',name:'file'});
   var upBtn=el('button',{type:'button',class:'plc-btn plc-btn--secondary',text:t('Upload attachment')});
   upBtn.addEventListener('click',function(){
    if(!fileInput.files||!fileInput.files.length){ fileInput.focus(); return; }
    var fd=new FormData(); fd.append('file',fileInput.files[0]);
    upBtn.disabled=true;
    api('/cards/'+c.id+'/attachments',{method:'POST',formData:fd}).then(function(){ refreshCard(c.id); }).catch(function(e){ upBtn.disabled=false; PLC.handleError(e); });
   });
   asec.appendChild(el('div',{class:'plc-card-detail__add-row'},[el('label',{class:'plc-label','for':fileId,text:t('Attach a file')}),fileInput,upBtn]));
  }
  adet.appendChild(asec);
  root.appendChild(adet);
 }
 /* Comments (Jira-style depth: rendered markdown, inline edit, mentions) */
 var comments=c.comments||[];
 var cmsec=section(t('Comments'),comments.length?el('span',{class:'plc-card-detail__count',text:String(comments.length)}):null);
 function editCommentInline(cm,commentEl){
  var ta2=el('textarea',{class:'plc-textarea',rows:'3','aria-label':t('Edit comment')}); ta2.value=cm.body||'';
  var save=el('button',{type:'button',class:'plc-btn plc-btn--primary',text:t('Save')});
  var cancel=el('button',{type:'button',class:'plc-btn plc-btn--tertiary',text:t('Cancel')});
  commentEl.innerHTML='';
  commentEl.appendChild(ta2);
  commentEl.appendChild(el('div',{class:'plc-card-detail__actions-row'},[cancel,save]));
  save.addEventListener('click',function(){ var v=ta2.value.trim(); if(!v){ ta2.focus(); return; } save.disabled=true; api('/cards/'+c.id+'/comments/'+cm.id,{method:'PATCH',json:{body:v}}).then(function(){ announce(t('Comment saved')); refreshCard(c.id); }).catch(function(e){ save.disabled=false; PLC.handleError(e); }); });
  cancel.addEventListener('click',function(){ refreshCard(c.id); });
  ta2.focus();
 }
 if(comments.length){
  var clist=el('div',{class:'plc-comments__list'},[]);
  var myUid=currentUid();
  comments.forEach(function(cm){
   var chead=el('p',{class:'plc-comment__head'},[el('strong',{text:cm.authorUid})]);
   if(cm.createdAt) chead.appendChild(el('span',{class:'plc-comment__time',text:String(cm.createdAt).slice(0,16).replace('T',' ')}));
   if(cm.editedAt) chead.appendChild(el('span',{class:'plc-comment__time',text:'\u00b7 '+t('edited')}));
   /* bodyHtml is server-rendered and sanitized markdown; never inject body. */
   var commentEl=el('article',{class:'plc-comment',id:'plc-comment-'+cm.id,tabindex:'-1'},[chead,el('div',{class:'plc-comment__body',html:cm.bodyHtml||PLC.esc(cm.body)})]);
   if(myUid!==''&&cm.authorUid===myUid){
    var eb=el('button',{type:'button',class:'plc-btn plc-btn--tertiary',text:t('Edit')});
    eb.addEventListener('click',function(){ editCommentInline(cm,commentEl); });
    commentEl.appendChild(eb);
   }
   /* Mirrors CardController::deleteComment: own comments, else manager+. */
   var canDeleteComment=myUid!==''&&(cm.authorUid===myUid||['owner','manager'].indexOf(c.role)>=0);
   if(canDeleteComment){
    var dc=el('button',{type:'button',class:'plc-btn plc-btn--tertiary plc-btn--icon','aria-label':t('Delete comment'),text:'\u00d7'});
    dc.addEventListener('click',function(){
     confirmDialog(t('Delete this comment?'),function(){
      dc.disabled=true;
      api('/cards/'+c.id+'/comments/'+cm.id,{method:'DELETE'}).then(function(){ refreshCard(c.id); }).catch(function(e){ dc.disabled=false; PLC.handleError(e); });
     });
    });
    commentEl.appendChild(dc);
   }
   /* S4 (FM-CO-03): stable per-comment anchor. The board deep link is the
      entry point: #card-<cardId>-comment-<commentId>. */
   var copyBtn=el('button',{type:'button',class:'plc-btn plc-btn--tertiary plc-btn--icon','aria-label':t('Copy link to comment')});
   var linkIcon=badgeIcon('external-link'); if(linkIcon) copyBtn.appendChild(linkIcon); else copyBtn.textContent='#';
   copyBtn.addEventListener('click',function(){
    var url=location.origin+location.pathname+'#card-'+c.id+'-comment-'+cm.id;
    function fallback(){ var inp=el('input',{type:'text',class:'plc-input',readonly:'readonly'}); inp.value=url; commentEl.appendChild(inp); inp.focus(); if(inp.select) inp.select(); announce(t('Press Ctrl+C to copy.')); }
    if(navigator.clipboard&&navigator.clipboard.writeText){ navigator.clipboard.writeText(url).then(function(){ announce(t('Link copied')); }).catch(fallback); }
    else fallback();
   });
   commentEl.appendChild(copyBtn);
   clist.appendChild(commentEl);
  });
  cmsec.appendChild(clist);
 }
 if(canEdit||c.role==='viewer'){
  var taId='plc-card-comment-'+c.id;
  var ta=el('textarea',{id:taId,class:'plc-textarea',rows:'2',placeholder:t('Write a comment…')});
  var postBtn=el('button',{type:'button',class:'plc-btn plc-btn--primary',text:t('Comment'),onclick:function(){ if(!ta.value.trim()){ ta.focus(); return; } postBtn.disabled=true; api('/cards/'+c.id+'/comments',{method:'POST',json:{body:ta.value}}).then(function(){ refreshCard(c.id); }).catch(function(e){ postBtn.disabled=false; PLC.handleError(e); }); }}); postBtn.disabled=true;
  ta.addEventListener('input',function(){ postBtn.disabled=!ta.value.trim(); });
  var mentionHost=el('div',{class:'plc-mention-picker',hidden:'1'});
  var mentionBtn=el('button',{type:'button',class:'plc-btn plc-btn--tertiary',text:t('Mention')});
  mentionBtn.addEventListener('click',function(){
   if(!mentionHost.hidden){ mentionHost.hidden=true; mentionHost.innerHTML=''; ta.focus(); return; }
   mentionHost.hidden=false; mentionHost.innerHTML='';
   var miId='plc-mention-input-'+c.id;
   var mi=el('input',{type:'text',id:miId,class:'plc-input',role:'combobox','aria-expanded':'false','aria-controls':'plc-mention-results-'+c.id,'aria-autocomplete':'list',autocomplete:'off'});
   var mr=el('ul',{id:'plc-mention-results-'+c.id,class:'plc-picker__results',role:'listbox','aria-label':t('User search results'),hidden:'1'});
   var mh=el('input',{type:'hidden'});
   PLC.initPicker({input:mi,results:mr,hidden:mh,single:true,search:searchUsers,emptyText:t('No matches'),errorText:t('Search unavailable — try again'),onPick:function(item){ if(!item) return; insertAtCaret(ta,'@'+item.id+' '); mentionHost.hidden=true; mentionHost.innerHTML=''; }});
   mentionHost.appendChild(el('div',{class:'plc-field plc-picker-field'},[el('label',{class:'plc-label','for':miId,text:t('Mention someone')}),mi,mr,el('p',{class:'plc-hint',text:t('Type at least 2 characters, then pick a person.')})]));
   mi.focus();
  });
  cmsec.appendChild(el('div',{class:'plc-field'},[el('label',{class:'plc-label','for':taId,text:t('Add a comment')}),ta]));
  cmsec.appendChild(el('div',{class:'plc-card-detail__actions-row'},[mentionBtn,postBtn]));
  cmsec.appendChild(mentionHost);
 }
 /* History: between Comments and Links, one GET on first expand, cached
    for the dialog's lifetime (promise, not only the result). */
 var historyState=cardDlg&&cardDlg.history;
 if(historyState&&historyState.cardId!==c.id) historyState=null;
 if(!historyState) historyState={cardId:c.id,promise:null,entries:null,error:false,open:false};
 if(cardDlg) cardDlg.history=historyState;
 var hsec=el('section',{class:'plc-card-detail__section'},[]);
 hsec.appendChild(historySection(c,historyState));
 root.appendChild(hsec);
 /* Links + bridge actions (editors) */
 if(canEdit){
  var linkN=(c.links||[]).length;
  var ldet=el('details',{class:'plc-details plc-card-detail__disclosure'},[]);
  ldet.appendChild(el('summary',{class:'plc-card-detail__disclosure-summary',text:t('Links')+(linkN?' ('+linkN+')':'')}));
  var lsec=el('div',{class:'plc-card-detail__disclosure-body'},[]);
  (c.links||[]).forEach(function(l){
   var linkRow=el('p',{class:'plc-card-detail__link'},[document.createTextNode(l.available?l.displayLabel:t('Unavailable'))]);
   var delLink=el('button',{type:'button',class:'plc-btn plc-btn--tertiary plc-btn--icon','aria-label':t('Delete link')+' '+(l.displayLabel||''),text:'\u00d7'});
   delLink.addEventListener('click',function(){ delLink.disabled=true; api('/cards/'+c.id+'/links/'+l.id,{method:'DELETE'}).then(function(){ refreshCard(c.id); }).catch(function(e){ delLink.disabled=false; PLC.handleError(e); }); });
   linkRow.appendChild(delLink);
   lsec.appendChild(linkRow);
  });
  var ltId='plc-card-link-target-'+c.id, lidId='plc-card-link-id-'+c.id, lidHintId=lidId+'-hint', lidErrId=lidId+'-error';
  var lt=el('select',{id:ltId,class:'plc-select'}); [['projectcheck','project','Project (ProjectCheck)'],['ticketcheck','ticket','Ticket (TicketCheck)'],['customercheck','customer','Customer (CustomerCheck)']].forEach(function(x){ lt.appendChild(el('option',{value:x[0]+':'+x[1],text:t(x[2])})); });
  var lid=el('input',{type:'text',id:lidId,class:'plc-input',autocomplete:'off',inputmode:'numeric',pattern:'[0-9]*','aria-describedby':lidHintId});
  var lidErr=el('p',{class:'plc-field-error',id:lidErrId,role:'alert',hidden:'1'});
  var lidHint=el('p',{class:'plc-hint',id:lidHintId,text:t('The number shown in the linked app.')});
  var lb=el('button',{type:'button',class:'plc-btn plc-btn--secondary',text:t('Link'),onclick:function(){ var parts=lt.value.split(':'); lb.disabled=true; api('/cards/'+c.id+'/links',{method:'POST',json:{targetApp:parts[0],targetType:parts[1],targetId:lid.value.trim()}}).then(function(){ refreshCard(c.id); }).catch(function(e){ lb.disabled=false; PLC.handleError(e); }); }}); lb.disabled=true;
  function syncLink(){
   var v=lid.value.trim(), ok=/^\d+$/.test(v), bad=v!==''&&!ok;
   lb.disabled=!ok;
   lid.setAttribute('aria-invalid',bad?'true':'false');
   lid.setAttribute('aria-describedby',bad?lidErrId:lidHintId);
   lidErr.hidden=!bad;
   lidErr.textContent=bad?t('Only digits are allowed.'):'';
   lidHint.hidden=bad;
  }
  lid.addEventListener('input',syncLink);
  lsec.appendChild(el('div',{class:'plc-card-detail__link-form'},[
   el('div',{class:'plc-field'},[el('label',{class:'plc-label','for':ltId,text:t('Item type')}),lt]),
   el('div',{class:'plc-field'},[el('label',{class:'plc-label','for':lidId,text:t('Item ID')}),lid,lidErr,lidHint]),
   lb
  ]));
  ldet.appendChild(lsec);
  root.appendChild(ldet);
 }
 /* Everything rare or destructive sits behind one disclosure: one click
    away, never weighing on the everyday scroll. */
 if(canEdit){
  var more=el('details',{class:'plc-details plc-card-detail__disclosure'},[]);
  more.appendChild(el('summary',{class:'plc-card-detail__disclosure-summary',text:t('More options')}));
  var mbody=el('div',{class:'plc-card-detail__disclosure-body'},[]);
  var actRow=el('div',{class:'plc-card-detail__action-row'},[]);
  if(c.bridgeAvailable){ actRow.appendChild(el('button',{type:'button',class:'plc-btn plc-btn--secondary',text:t('Book time'),onclick:function(){ bookTime(c); }})); }
  if(c.ticketAvailable){ var escKey='esc-'+c.id+'-'+Date.now()+'-'+Math.floor(Math.random()*1e9); var eb=el('button',{type:'button',class:'plc-btn plc-btn--secondary',text:t('Escalate to ticket'),onclick:function(){ confirmDialog(t('Create a ticket from this card?'),function(){ eb.disabled=true; api('/cards/'+c.id+'/escalate',{method:'POST',json:{idempotencyKey:escKey}}).then(function(){ announce(t('Ticket created')); refreshCard(c.id); }).catch(function(e){ eb.disabled=false; PLC.handleError(e); }); }); }}); actRow.appendChild(eb); }
  if(actRow.children.length) mbody.appendChild(actRow);
  mbody.appendChild(el('div',{class:'plc-card-detail__booktime-slot'},[]));
  /* Archiving is reversible in place: the detail dialog turns into an
     archived state with a Restore action, so an accidental archive is one
     click back instead of a dead end. */
  function showArchivedState(){
   host.innerHTML='';
   var wrap=el('div',{class:'plc-card-detail'},[]);
   wrap.appendChild(el('p',{class:'plc-hint',text:t('This card is archived. Restore it to keep working on it.')}));
   var undo=el('button',{type:'button',class:'plc-btn plc-btn--secondary',text:t('Restore card')});
   undo.addEventListener('click',function(){ undo.disabled=true; api('/cards/'+c.id+'/restore',{method:'POST'}).then(function(){ announce(t('Card restored')); render(); refreshCard(c.id); }).catch(function(e){ undo.disabled=false; PLC.handleError(e); }); });
   wrap.appendChild(undo);
   host.appendChild(wrap);
   /* Replacing the body dropped focus to <body>; Escape only works from
      inside the dialog, so land on the one action that matters here. */
   undo.focus();
  }
  /* S5 (FM-SG-01): blocked switch saves at once; the reason has its own Save.
     Editor+ only (mbody itself only renders for canEdit). */
  var blockedId='plc-card-blocked-'+c.id, blockedReasonId='plc-card-blocked-reason-'+c.id;
  var blockedSwitch=el('input',{type:'checkbox',role:'switch',id:blockedId,class:'plc-switch-field__input'});
  blockedSwitch.checked=!!c.blocked;
  var reasonInput=el('input',{type:'text',id:blockedReasonId,class:'plc-input',maxlength:'190',autocomplete:'off'});
  reasonInput.value=c.blockedReason||'';
  var reasonWrap=el('div',{class:'plc-field'},[el('label',{class:'plc-label','for':blockedReasonId,text:t('Reason (optional)')}),reasonInput]);
  reasonWrap.hidden=!c.blocked;
  var saveReason=el('button',{type:'button',class:'plc-btn plc-btn--secondary',text:t('Save')});
  saveReason.disabled=!c.blocked;
  function blockedConflict(e){
   if(e&&e.status===409){ announce(t('This card was changed. Showing latest.')); refreshCard(c.id); render(); return true; }
   return false;
  }
  blockedSwitch.addEventListener('change',function(){
   reasonWrap.hidden=!blockedSwitch.checked; saveReason.disabled=!blockedSwitch.checked;
   blockedSwitch.disabled=true;
   api('/cards/'+c.id,{method:'PATCH',json:{blocked:blockedSwitch.checked,expectedRevision:c.revision}}).then(function(){ refreshCard(c.id); render(); }).catch(function(e){ blockedSwitch.disabled=false; if(!blockedConflict(e)) PLC.handleError(e); });
  });
  saveReason.addEventListener('click',function(){
   var v=reasonInput.value.trim();
   if(v.length>190){ PLC.markFieldError(reasonInput,t('The reason is too long.')); return; }
   saveReason.disabled=true;
   api('/cards/'+c.id,{method:'PATCH',json:{blockedReason:v===''?null:v,expectedRevision:c.revision}}).then(function(){ refreshCard(c.id); render(); }).catch(function(e){
    saveReason.disabled=false;
    var f=(e&&e.fields)||{};
    if(f.blocked_reason==='blocked_reason_invalid'){ PLC.markFieldError(reasonInput,t('The reason is too long.')); return; }
    if(!blockedConflict(e)) PLC.handleError(e);
   });
  });
  mbody.appendChild(el('fieldset',{class:'plc-field'},[
   el('legend',{class:'plc-label',text:t('Blocked')}),
   el('div',{class:'plc-switch-field'},[blockedSwitch,el('label',{class:'plc-switch-field__label','for':blockedId},[el('span',{class:'plc-switch-field__track','aria-hidden':'true'}),el('span',{class:'plc-switch-field__text',text:t('Blocked')})])]),
   reasonWrap, saveReason
  ]));
  /* S8 (FM-DP-02): personal card templates - save the work shape, apply it
     to this card's column later. */
  var tplBtn=el('button',{type:'button',class:'plc-btn plc-btn--secondary',text:t('Save card as template')});
  tplBtn.addEventListener('click',function(){
   PLC.inputDialog(t('Save card as template'),t('Template name'),{submitLabel:t('Save')}).then(function(name){
    if(!name) return;
    return api('/templates',{method:'POST',json:{sourceId:c.id,name:name}}).then(function(){ announce(t('Template saved')); }).catch(PLC.handleError);
   });
  });
  mbody.appendChild(tplBtn);
  var tplHost=el('div',{class:'plc-field'},[]);
  var tplApplyBtn=el('button',{type:'button',class:'plc-btn plc-btn--secondary',text:t('Add from template')});
  tplApplyBtn.addEventListener('click',function(){
   tplApplyBtn.disabled=true;
   api('/templates').then(function(d){
    tplHost.innerHTML='';
    var cardTpls=(d.templates||[]).filter(function(x){ return x.kind==='card'; });
    if(!cardTpls.length){ tplHost.appendChild(el('p',{class:'plc-hint',text:t('No card templates yet.')})); tplApplyBtn.disabled=false; return; }
    var sel=el('select',{class:'plc-select','aria-label':t('Card template')});
    cardTpls.forEach(function(x){ sel.appendChild(el('option',{value:String(x.id),text:x.name})); });
    var apply=el('button',{type:'button',class:'plc-btn plc-btn--primary',text:t('Apply')});
    apply.addEventListener('click',function(){
     apply.disabled=true;
     api('/templates/'+sel.value+'/apply-card',{method:'POST',json:{boardId:boardId,columnId:c.columnId}}).then(function(r){
      announce(t('Template applied'));
      render();
      if(r&&r.card) refreshCard(r.card.id);
     }).catch(function(e){ apply.disabled=false; PLC.handleError(e); });
    });
    tplHost.appendChild(sel); tplHost.appendChild(apply);
   }).catch(function(e){ tplApplyBtn.disabled=false; PLC.handleError(e); });
  });
  mbody.appendChild(tplApplyBtn); mbody.appendChild(tplHost);
  /* S8 (FM-DP-04): dependencies - list both directions, remove, add one
    board card. The board payload carries the edges; after a mutation the
    board is re-rendered first so this list reads fresh data. */
 var depHost=el('div',{class:'plc-field'},[]);
 function drawDeps(){
  depHost.innerHTML='';
  depHost.appendChild(el('p',{class:'plc-label',text:t('Dependencies')}));
  var allDeps=(boardData&&boardData.deps)||[];
  var mine=allDeps.filter(function(d){ return d.fromCardId===c.id||d.toCardId===c.id; });
  if(!mine.length) depHost.appendChild(el('p',{class:'plc-hint',text:t('No dependencies yet.')}));
  mine.forEach(function(d){
   var otherId=d.fromCardId===c.id?d.toCardId:d.fromCardId;
   var other=findCard(otherId);
   var label=d.fromCardId===c.id?t('Blocks %s',[other?other.title:'#'+otherId]):t('Blocked by %s',[other?other.title:'#'+otherId]);
   var row=el('div',{class:'plc-card-detail__actions-row'},[el('span',{text:label})]);
   var rm=el('button',{type:'button',class:'plc-btn plc-btn--tertiary',text:t('Remove')});
   rm.addEventListener('click',function(){ rm.disabled=true; api('/cards/'+c.id+'/deps/'+d.id,{method:'DELETE'}).then(function(){ announce(t('Dependency removed')); return render().then(function(){ refreshCard(c.id); }); }).catch(function(e){ rm.disabled=false; PLC.handleError(e); }); });
   row.appendChild(rm); depHost.appendChild(row);
  });
  var sel=el('select',{class:'plc-select','aria-label':t('Add dependency')});
  sel.appendChild(el('option',{value:'',text:t('Choose a card')+'\u2026'}));
  allCardsFlat().forEach(function(x){ if(x.id!==c.id) sel.appendChild(el('option',{value:String(x.id),text:x.title})); });
  var add=el('button',{type:'button',class:'plc-btn plc-btn--secondary',text:t('Add dependency')});
  add.addEventListener('click',function(){ var to=parseInt(sel.value,10); if(!to) return; add.disabled=true;
   api('/cards/'+c.id+'/deps',{method:'POST',json:{toCardId:to}}).then(function(){ announce(t('Dependency added')); return render().then(function(){ refreshCard(c.id); }); }).catch(function(e){ add.disabled=false; var f=(e&&e.fields)||{}; if(f.toCardId==='dependency_cycle') announce(t('That would create a cycle.')); else PLC.handleError(e); });
  });
  depHost.appendChild(sel); depHost.appendChild(add);
 }
 drawDeps();
 mbody.appendChild(depHost);
 /* S7 (FM-PV-05): a duplicate is fresh work - same work data, new card. */
  var dupBtn=el('button',{type:'button',class:'plc-btn plc-btn--secondary',text:t('Duplicate card')});
  dupBtn.addEventListener('click',function(){ dupBtn.disabled=true; api('/cards/'+c.id+'/duplicate',{method:'POST'}).then(function(d){ announce(t('Card duplicated')); render(); if(d&&d.card) refreshCard(c.id); }).catch(function(e){ dupBtn.disabled=false; PLC.handleError(e); }); });
  mbody.appendChild(dupBtn);
  var del=el('button',{type:'button',class:'plc-btn plc-btn--danger',text:t('Archive card'),onclick:function(){ confirmDialog(t('Archive this card?'),function(){ api('/cards/'+c.id,{method:'DELETE',json:{expectedRevision:c.revision}}).then(function(){ announce(t('Card archived')); render(); showArchivedState(); }).catch(PLC.handleError); }); }});
  mbody.appendChild(el('div',{class:'plc-card-detail__danger'},[el('p',{class:'plc-hint plc-card-detail__empty',text:t('Archiving removes this card from the board.')}),del]));
  more.appendChild(mbody);
  root.appendChild(more);
 }
 host.appendChild(root);
 /* Contents were just replaced by code (refill) — any prior keystrokes
    no longer exist, so the dirty-close guard must not ask about them.
    Typing in the fresh form re-arms the guard via the form listener. */
 if(api2.markClean) api2.markClean();
 /* Refill removed the previously focused control (e.g. the Comment
    button just clicked) — focus drops to <body>, outside the dialog,
    where the kernel Escape handler cannot hear keys (dead Escape,
    live-verified). Land back on Close when focus was lost. */
 var ae=document.activeElement;
 if(!ae||ae===document.body||!api2.dialog.contains(ae)){ var cb=api2.dialog.querySelector('.plc-dialog__close'); if(cb&&typeof cb.focus==='function') cb.focus(); }
 /* `m` opens the card and lands in its comment box once the dialog is painted. */
 if(pendingCardFocus==='comment'){ pendingCardFocus=null; var cta=document.getElementById('plc-card-comment-'+c.id); if(cta&&typeof cta.focus==='function') cta.focus(); }
 /* #card-<id>-comment-<id>: scroll to the anchored comment, focus it and
    mark it for 2s. A deleted/foreign comment opens the card normally. */
 if(pendingCommentId!==null){ var wanted=pendingCommentId; pendingCommentId=null; var target=document.getElementById('plc-comment-'+wanted); if(target){ if(target.scrollIntoView) target.scrollIntoView({block:'center'}); if(typeof target.focus==='function') target.focus(); target.classList.add('plc-comment--target'); window.setTimeout(function(){ target.classList.remove('plc-comment--target'); },2000); } else announce(t('Comment not found.')); }
}
function searchUsers(q,signal){ return api('/users/search?q='+encodeURIComponent(q),signal?{signal:signal}:{}).then(function(d){ return (d.users||[]).map(function(u){ return {id:u.id,label:u.label||u.id}; }); }); }
function searchGroups(q,signal){ return api('/groups/search?q='+encodeURIComponent(q),signal?{signal:signal}:{}).then(function(d){ return (d.groups||[]).map(function(g){ return {id:g.id,label:g.label||g.id}; }); }); }
function shareRoleOptions(selected){
 return [['viewer',t('Viewer')],['editor',t('Editor')],['manager',t('Manager')]].map(function(x){ return el('option',{value:x[0],text:x[1],selected:x[0]===selected?'selected':null}); });
}
function openShareDialog(){
 if(!boardData) return;
 var b=boardData.board;
 if(b.role!=='owner'&&b.role!=='manager') return;
 var listHost=el('div',{class:'plc-share-list'});
 function reloadShares(){
  return api('/boards/'+boardId).then(function(d){ boardData.board=d.board; boardData.shares=d.shares; pruneFilters(); renderShares(); drawBoard(); });
 }
 function renderShares(){
  listHost.innerHTML='';
  listHost.appendChild(el('h3',{class:'plc-card-detail__title',text:t('People with access')}));
  listHost.appendChild(el('div',{class:'plc-share-row'},[
   el('span',{class:'plc-share-row__who',text:b.ownerUid}),
   el('span',{class:'plc-badge plc-badge--info',text:t('Owner')})
  ]));
  (boardData.shares||[]).forEach(function(s){
   var row=el('div',{class:'plc-share-row'},[]);
   row.appendChild(el('span',{class:'plc-share-row__who',text:(s.participantLabel||s.participantId)+(s.ptype==='group'?' ('+t('group')+')':'')}));
   var roleSel=el('select',{class:'plc-select','aria-label':t('Role for')+' '+(s.participantLabel||s.participantId)},shareRoleOptions(s.role));
   roleSel.addEventListener('change',function(){
    roleSel.disabled=true;
    api('/boards/'+boardId+'/shares',{method:'POST',json:{ptype:s.ptype,participantId:s.participantId,role:roleSel.value}}).then(reloadShares).catch(function(e){ roleSel.disabled=false; PLC.handleError(e); });
   });
   row.appendChild(roleSel);
   var rm=el('button',{type:'button',class:'plc-btn plc-btn--tertiary',text:t('Remove')});
   rm.addEventListener('click',function(){
    confirmDialog(t('Remove access for %s?',[s.participantLabel||s.participantId]),function(){
     rm.disabled=true;
     api('/boards/'+boardId+'/shares/'+s.id,{method:'DELETE'}).then(reloadShares).catch(function(e){ rm.disabled=false; PLC.handleError(e); });
    });
   });
   row.appendChild(rm);
   listHost.appendChild(row);
  });
 }
 var ptypeId='plc-share-ptype', roleId='plc-share-role', searchId='plc-share-search';
 var ptype=el('select',{id:ptypeId,class:'plc-select'},[el('option',{value:'user',text:t('User')}),el('option',{value:'group',text:t('Group')})]);
 var role=el('select',{id:roleId,class:'plc-select'},shareRoleOptions('viewer'));
 var hidden=el('input',{type:'hidden'});
 var input=el('input',{type:'text',id:searchId,class:'plc-input',role:'combobox','aria-expanded':'false','aria-controls':'plc-share-results','aria-autocomplete':'list',autocomplete:'off'});
 var results=el('ul',{id:'plc-share-results',class:'plc-picker__results',role:'listbox','aria-label':t('User search results'),hidden:'1'});
 var chips=el('div',{class:'plc-chip-list',role:'list','aria-label':t('Selected person or group')});
 var picker=PLC.initPicker({input:input,results:results,chips:chips,hidden:hidden,single:true,search:function(q,sig){ return ptype.value==='group'?searchGroups(q,sig):searchUsers(q,sig); },emptyText:t('No matches'),errorText:t('Search unavailable — try again')});
 var addBtn=el('button',{type:'button',class:'plc-btn plc-btn--primary',text:t('Add share')});
 addBtn.disabled=true;
 input.addEventListener('change',function(){ addBtn.disabled=!hidden.value; });
 ptype.addEventListener('change',function(){ picker.clear(); addBtn.disabled=true; });
 addBtn.addEventListener('click',function(){
  if(!hidden.value) return;
  addBtn.disabled=true;
  api('/boards/'+boardId+'/shares',{method:'POST',json:{ptype:ptype.value,participantId:hidden.value,role:role.value}}).then(function(){ picker.clear(); addBtn.disabled=false; reloadShares(); input.focus(); }).catch(function(e){ addBtn.disabled=false; PLC.handleError(e); });
 });
 var form=el('div',{class:'plc-share-add'},[
  el('div',{class:'plc-field'},[el('label',{class:'plc-label','for':ptypeId,text:t('Share with')}),ptype]),
  el('div',{class:'plc-field plc-picker-field'},[el('label',{class:'plc-label','for':searchId,text:t('Person or group')}),input,results,chips,el('p',{class:'plc-hint',text:t('Type at least 2 characters, then pick an entry.')})]),
  el('div',{class:'plc-field'},[el('label',{class:'plc-label','for':roleId,text:t('Role')}),role]),
  addBtn
 ]);
 PLC.openDialog({title:t('Share board'),body:el('div',{class:'plc-form'},[listHost,el('hr',{class:'plc-share-sep'}),form]),hideSubmit:true,cancelLabel:t('Close'),onOpen:function(){ renderShares(); }});
}
var LABEL_COLORS=['red','orange','yellow','green','blue','purple','gray'];
function openLabelsDialog(){
 var list=el('div',{class:'plc-share-list'});
 function renderList(){
  list.innerHTML='';
  list.appendChild(el('h3',{class:'plc-card-detail__title',text:t('Labels')}));
  if(!labels.length) list.appendChild(el('p',{class:'plc-hint',text:t('No labels yet.')}));
  labels.forEach(function(lab){
   var row=el('div',{class:'plc-share-row'},[]);
   var chip=el('span',{class:'plc-badge plc-badge--info plc-badge--label','data-color':lab.colorKey||''},[el('span',{class:'plc-badge__dot','aria-hidden':'true'}),document.createTextNode(lab.title)]);
   row.appendChild(chip);
   var rm=el('button',{type:'button',class:'plc-btn plc-btn--tertiary',text:t('Delete')});
   rm.addEventListener('click',function(){
    confirmDialog(t('Delete label %s?',[lab.title]),function(){
     rm.disabled=true;
     api('/boards/'+boardId+'/labels/'+lab.id,{method:'DELETE'}).then(reload).catch(function(e){ rm.disabled=false; PLC.handleError(e); });
    });
   });
   row.appendChild(rm);
   list.appendChild(row);
  });
 }
 function reload(){ return api('/boards/'+boardId+'/labels').then(function(d){ labels=d.labels||[]; pruneFilters(); renderList(); drawBoard(); var ae=document.activeElement; if(!ae||ae===document.body) title.focus(); }); }
 renderList();
 var titleId='plc-label-title', colorId='plc-label-color';
 var title=el('input',{type:'text',id:titleId,class:'plc-input',maxlength:'100'});
 var color=el('select',{id:colorId,class:'plc-select'},LABEL_COLORS.map(function(c){ return el('option',{value:c,text:t(c)}); }));
 var add=el('button',{type:'button',class:'plc-btn plc-btn--secondary',text:t('Create label')});
 add.addEventListener('click',function(){ var v=title.value.trim(); if(!v) return; add.disabled=true; api('/boards/'+boardId+'/labels',{method:'POST',json:{title:v,colorKey:color.value}}).then(function(){ title.value=''; add.disabled=false; reload(); }).catch(function(e){ add.disabled=false; PLC.handleError(e); }); });
 var form=el('div',{class:'plc-share-add'},[
  el('div',{class:'plc-field'},[el('label',{class:'plc-label','for':titleId,text:t('Label name')}),title]),
  el('div',{class:'plc-field'},[el('label',{class:'plc-label','for':colorId,text:t('Color')}),color]),
  add
 ]);
 PLC.openDialog({title:t('Manage labels'),body:el('div',{class:'plc-form'},[list,el('hr',{class:'plc-share-sep'}),form]),hideSubmit:true,cancelLabel:t('Close')});
}
function openBoardActions(){
 var b=boardData.board;
 var titleId='plc-board-title-input';
 var title=el('input',{type:'text',id:titleId,class:'plc-input',value:b.title,maxlength:'190'});
 var rename=el('button',{type:'button',class:'plc-btn plc-btn--secondary',text:t('Rename board')});
 rename.addEventListener('click',function(){ var v=title.value.trim(); if(!v) return; rename.disabled=true; api('/boards/'+boardId,{method:'PATCH',json:{title:v}}).then(function(d){ boardData.board=d.board; render(); rename.disabled=false; announce(t('Saved')); }).catch(function(e){ rename.disabled=false; PLC.handleError(e); }); });
 var labelsBtn=el('button',{type:'button',class:'plc-btn plc-btn--secondary',text:t('Manage labels')});
 /* Board lifecycle (spec §11.3): archived boards stay listed on the
    dashboard with a badge, so archiving is reversible from here. */
 var archiveBtn=el('button',{type:'button',class:'plc-btn plc-btn--secondary',text:b.archived?t('Restore board'):t('Archive board')});
 archiveBtn.addEventListener('click',function(){
  archiveBtn.disabled=true;
  api('/boards/'+boardId,{method:'PATCH',json:{archived:!b.archived}}).then(function(){
   location.href=PLC.appBase()+'/dashboard';
  }).catch(function(e){ archiveBtn.disabled=false; PLC.handleError(e); });
 });
 var nodes=[el('div',{class:'plc-field'},[el('label',{class:'plc-label','for':titleId,text:t('Board title')}),title,rename]),labelsBtn];
 /* S8 (FM-DP-02 board half): a board template is a per-board subset of the
    transfer payload; applying it from the dashboard creates a fresh board. */
 var tplBoardBtn=el('button',{type:'button',class:'plc-btn plc-btn--secondary',text:t('Save board as template')});
 tplBoardBtn.addEventListener('click',function(){
  tplBoardBtn.disabled=true;
  PLC.inputDialog(t('Save board as template'),t('Template name'),{submitLabel:t('Save')}).then(function(name){
   if(!name){ tplBoardBtn.disabled=false; return; }
   return api('/templates',{method:'POST',json:{kind:'board',sourceId:boardId,name:name}}).then(function(){ announce(t('Template saved')); tplBoardBtn.disabled=false; }).catch(function(e){ tplBoardBtn.disabled=false; PLC.handleError(e); });
  });
 });
 nodes.push(tplBoardBtn); nodes.push(archiveBtn);
 if(b.role==='owner'){
  var del=el('button',{type:'button',class:'plc-btn plc-btn--danger',text:t('Delete board')});
  del.addEventListener('click',function(){
   /* board-local confirmDialog(text, cb) helper — not the promise kernel form. */
   confirmDialog(t('Delete this board?')+' '+t('All columns, cards, comments and attachments in this board will be deleted. This cannot be undone.'),function(){
    del.disabled=true;
    api('/boards/'+boardId,{method:'DELETE'}).then(function(){ location.href=PLC.appBase()+'/dashboard'; }).catch(function(e){ del.disabled=false; PLC.handleError(e); });
   });
  });
  nodes.push(el('div',{class:'plc-card-detail__danger'},[el('p',{class:'plc-hint',text:t('Deleting a board removes everything in it for every member.')}),del]));
 }
 var api2=PLC.openDialog({title:t('Board actions'),body:el('div',{class:'plc-form'},nodes),hideSubmit:true,cancelLabel:t('Close')});
 labelsBtn.addEventListener('click',function(){ api2.close(); openLabelsDialog(); });
}
function openCardEdit(c){
 var ready=labels.length?Promise.resolve():api('/boards/'+boardId+'/labels').then(function(ld){ labels=ld.labels||[]; }).catch(function(){});
 ready.then(function(){
  var titleInput=el('input',{type:'text',name:'title',id:'plc-card-edit-title',class:'plc-input',required:'1',maxlength:'500',autocomplete:'off'});
  titleInput.value=c.title||'';
  var descInput=el('textarea',{name:'descriptionMd',id:'plc-card-edit-desc',rows:'6','aria-label':t('Description')});
  descInput.value=c.descriptionMd||'';
  var startInput=el('input',{type:'date',name:'startAt',id:'plc-card-edit-start',class:'plc-input'}); if(c.startAt) startInput.value=String(c.startAt).slice(0,10);
  var dueInput=el('input',{type:'date',name:'dueAt',id:'plc-card-edit-due',class:'plc-input'}); if(c.dueAt) dueInput.value=String(c.dueAt).slice(0,10);
  var estInput=el('input',{type:'number',name:'estMinutes',id:'plc-card-edit-est',class:'plc-input',min:'0'}); if(c.estMinutes!=null) estInput.value=String(c.estMinutes);
  /* S8 (FM-DP-03): repeat rule - the stored RRULE subset edited as three
     plain controls; the server canonicalises it again. */
  var rec=parseRecurrence(c.recurrence);
  var repeatSel=el('select',{id:'plc-card-edit-repeat',class:'plc-select'});
  [['','Never'],['DAILY','Daily'],['WEEKLY','Weekly'],['MONTHLY','Monthly']].forEach(function(x){ repeatSel.appendChild(el('option',{value:x[0],text:t(x[1])})); });
  repeatSel.value=rec.freq;
  var everyInput=el('input',{type:'number',id:'plc-card-edit-every',class:'plc-input',min:'1',max:'30',step:'1'});
  everyInput.value=String(rec.interval);
  var untilInput=el('input',{type:'date',id:'plc-card-edit-until',class:'plc-input'});
  untilInput.value=rec.until;
  function syncRepeat(){ everyInput.disabled=!repeatSel.value; untilInput.disabled=!repeatSel.value; }
  repeatSel.addEventListener('change',syncRepeat); syncRepeat();
  /* No card colour field: card colorKey is rendered nowhere (kanban card
     never reads it), and its hint copy-pasted "for the board" onto cards.
     The API field stays untouched; the dead input is gone. */
  var aInput=el('input',{type:'text',id:'plc-card-edit-assignees',role:'combobox','aria-expanded':'false','aria-controls':'plc-card-edit-assignees-results','aria-autocomplete':'list',autocomplete:'off'});
  var aResults=el('ul',{id:'plc-card-edit-assignees-results',class:'plc-picker__results',role:'listbox','aria-label':t('User search results'),hidden:'1'});
  var aChips=el('ul',{id:'plc-card-edit-assignees-chips',class:'plc-chip-list','aria-label':t('Assignees')});
  var aPicker=PLC.initPicker({input:aInput,results:aResults,chips:aChips,selected:(c.assignees||[]).map(function(u){ return {id:u,label:assigneeName(c,u)}; }),search:searchUsers,emptyText:t('No matches'),errorText:t('Search unavailable — try again')});
  // Labels: the picked set shows as removable chips; a select adds the
  // board labels not yet picked (chips recipe, no invented control).
  var picked={}; (c.labelIds||[]).forEach(function(id){ picked[id]=true; });
  var lChips=el('ul',{id:'plc-card-edit-labels-chips',class:'plc-chip-list','aria-label':t('Labels')});
  var lSelect=el('select',{id:'plc-card-edit-label-add','aria-label':t('Add label')});
  function drawLabelChips(){
   lChips.innerHTML='';
   labels.forEach(function(lab){
    if(!picked[lab.id]) return;
    var chip=el('li',{class:'plc-chip',role:'listitem'},[el('span',{class:'plc-chip__label',text:lab.title})]);
    var rm=el('button',{type:'button',class:'plc-chip__remove','aria-label':t('Remove')+' '+lab.title}); rm.textContent='\u00d7';
    rm.addEventListener('click',function(){ picked[lab.id]=false; drawLabelChips(); drawLabelOptions(); });
    chip.appendChild(rm); lChips.appendChild(chip);
   });
  }
  function drawLabelOptions(){
   lSelect.innerHTML='';
   lSelect.appendChild(el('option',{value:'',text:t('Add label')+'\u2026'}));
   labels.forEach(function(lab){ if(!picked[lab.id]) lSelect.appendChild(el('option',{value:String(lab.id),text:lab.title})); });
  }
  lSelect.addEventListener('change',function(){ var id=parseInt(lSelect.value,10); if(id){ picked[id]=true; drawLabelChips(); } drawLabelOptions(); });
  drawLabelChips(); drawLabelOptions();
  var more=el('details',{class:'plc-details'},[
   el('summary',{text:t('More options')}),
   el('div',{class:'plc-field'},[el('label',{class:'plc-label','for':'plc-card-edit-start',text:t('Start')}),startInput]),
   el('div',{class:'plc-field'},[el('label',{class:'plc-label','for':'plc-card-edit-due',text:t('Due')}),dueInput]),
   el('div',{class:'plc-field'},[el('label',{class:'plc-label','for':'plc-card-edit-est',text:t('Estimate')+' ('+t('Minutes')+')'}),estInput]),
   el('div',{class:'plc-field'},[el('label',{class:'plc-label','for':'plc-card-edit-repeat',text:t('Repeat')}),repeatSel]),
   el('div',{class:'plc-field'},[el('label',{class:'plc-label','for':'plc-card-edit-every',text:t('Every')}),everyInput]),
   el('div',{class:'plc-field'},[el('label',{class:'plc-label','for':'plc-card-edit-until',text:t('Until')}),untilInput])
  ]);
  var body=el('div',{class:'plc-form'},[
   el('div',{class:'plc-field'},[el('label',{class:'plc-label','for':'plc-card-edit-title',text:t('Card title')}),titleInput]),
   el('div',{class:'plc-field'},[el('label',{class:'plc-label','for':'plc-card-edit-desc',text:t('Description')}),descInput]),
   el('div',{class:'plc-field plc-picker-field'},[el('label',{class:'plc-label','for':'plc-card-edit-assignees',text:t('Assignees')}),aInput,aResults,aChips,el('p',{class:'plc-hint',text:t('Start typing a name, then pick the person. Type at least 2 characters.')})]),
   el('div',{class:'plc-field'},[el('label',{class:'plc-label','for':'plc-card-edit-label-add',text:t('Labels')}),lChips,lSelect]),
   more
  ]);
  PLC.openDialog({title:t('Edit card'),body:body,wide:true,submitLabel:t('Save'),onSubmit:function(fd){
   var newTitle=String(fd.get('title')||'').trim();
   if(!newTitle) return false;
   var fields={};
   if(newTitle!==(c.title||'')) fields.title=newTitle;
   var newDesc=descInput.value; if(newDesc!==(c.descriptionMd||'')) fields.descriptionMd=newDesc===''?null:newDesc;
   var norm=function(v){ return v?String(v).slice(0,10):null; };
   var newStart=startInput.value||null,newDue=dueInput.value||null;
   if(newStart!==norm(c.startAt)) fields.startAt=newStart;
   if(newDue!==norm(c.dueAt)) fields.dueAt=newDue;
   var newEst=estInput.value===''?null:parseInt(estInput.value,10);
   if(newEst!==(c.estMinutes==null?null:c.estMinutes)) fields.estMinutes=newEst;
   var newRule=null;
   if(repeatSel.value){
    var every=parseInt(everyInput.value,10); if(!(every>=1&&every<=30)) every=1;
    newRule='FREQ='+repeatSel.value+';INTERVAL='+every+(untilInput.value?';UNTIL='+untilInput.value.replace(/-/g,''):'');
   }
   if(newRule!==(c.recurrence||null)) fields.recurrence=newRule;
   var sel=aPicker.getSelected().map(function(x){ return String(x.id); });
   var same=function(a,b){ var x=a.slice().sort(),y=b.slice().sort(); return JSON.stringify(x)===JSON.stringify(y); };
   var assigneesChanged=!same(sel,(c.assignees||[]).map(String));
   var newLabelIds=labels.filter(function(l){ return !!picked[l.id]; }).map(function(l){ return l.id; });
   var labelsChanged=!same(newLabelIds.map(String),(c.labelIds||[]).map(String));
   var rev=c.revision;
   var chain=Promise.resolve();
   if(Object.keys(fields).length) chain=chain.then(function(){ return api('/cards/'+c.id,{method:'PATCH',json:Object.assign({expectedRevision:rev},fields)}).then(function(d){ rev=d.card.revision; }); });
   if(assigneesChanged) chain=chain.then(function(){ return api('/cards/'+c.id+'/assignees',{method:'PUT',json:{assignees:sel,expectedRevision:rev}}).then(function(d){ rev=d.card.revision; }); });
   if(labelsChanged) chain=chain.then(function(){ return api('/cards/'+c.id+'/labels',{method:'PUT',json:{labelIds:newLabelIds,expectedRevision:rev}}).then(function(d){ rev=d.card.revision; }); });
   return chain.then(function(){ refreshCard(c.id); render(); }).catch(function(e){
    if(e&&e.status===409){ announce(t('This card was changed. Showing latest.')); refreshCard(c.id); render(); }
    else throw e;
   });
  }});
 });
}
function bookTime(card){ api('/projects/search?q=').then(function(d){ var projects=d.projects||[]; var host0=qs('#plc-card-dialog-body'); var slot0=host0?host0.querySelector('.plc-card-detail__booktime-slot'):null; if(!projects.length){ var msg=t('No bookable project linked. Link a project first.'); announce(msg); if(slot0){ slot0.innerHTML=''; slot0.appendChild(el('p',{class:'plc-callout plc-callout--warning',role:'status',text:msg})); } return; } var host=qs('#plc-card-dialog-body'); var slot=host?host.querySelector('.plc-card-detail__booktime-slot'):null; if(!slot) return; slot.innerHTML='';
 var selId='plc-book-project', minsId='plc-book-minutes', dateId='plc-book-date', descId='plc-book-desc';
 var sel=el('select',{id:selId,class:'plc-select'}); projects.forEach(function(p){ sel.appendChild(el('option',{value:String(p.id),text:p.title})); }); var mins=el('input',{type:'number',id:minsId,class:'plc-input',min:'1'}); mins.value='30'; var date=el('input',{type:'date',id:dateId,class:'plc-input'}); date.value=PLC.todayYmd(); var desc=el('input',{type:'text',id:descId,class:'plc-input'});
 // Idempotency key: one per booking intent. Generated when this form is
 // built and regenerated ONLY when a field changes — a double-click or a
 // retry after a dropped response replays the same key (server dedupes to
 // one ProjectCheck entry), while editing minutes/project/date/desc is a
 // new intent and gets a new key. The old per-click Date.now() key made
 // every double-click book twice.
 var idemKey='idem-'+card.id+'-'+Date.now()+'-'+Math.floor(Math.random()*1e9);
 function regenKey(){ idemKey='idem-'+card.id+'-'+Date.now()+'-'+Math.floor(Math.random()*1e9); }
 var btn=el('button',{type:'button',class:'plc-btn plc-btn--primary',text:t('Book'),onclick:function(){ btn.disabled=true; api('/cards/'+card.id+'/book-time',{method:'POST',json:{projectId:parseInt(sel.value,10),durationMinutes:parseInt(mins.value,10),workDate:date.value,description:desc.value,idempotencyKey:idemKey}}).then(function(){ announce(t('Time booked')); refreshCard(card.id); render(); }).catch(function(e){ btn.disabled=false; PLC.handleError(e); }); }});
 function validateBook(){ btn.disabled=!(parseInt(sel.value,10)>0&&parseInt(mins.value,10)>0&&date.value); }
 [sel,mins,date,desc].forEach(function(f){ f.addEventListener('input',function(){ regenKey(); validateBook(); }); f.addEventListener('change',function(){ regenKey(); validateBook(); }); });
 validateBook();
 function bookField(id,label,control){ return el('div',{class:'plc-field'},[el('label',{class:'plc-label','for':id,text:label}),control]); }
 slot.appendChild(el('div',{class:'plc-card-detail__booktime-form'},[
  bookField(selId,t('Project'),sel),
  bookField(minsId,t('Minutes'),mins),
  bookField(dateId,t('Date'),date),
  bookField(descId,t('Description'),desc),
  el('div',{class:'plc-card-detail__actions-row'},[btn])
 ])); }).catch(PLC.handleError); }
/* FM-08 human-readable feed: never show the raw machine verb. Known verbs
   map to a sentence (translated); unknown verbs fall back to a humanized
   token so a future verb degrades gracefully instead of leaking "foo_bar". */
var VERB_LABELS={
 attachment_added:'Added an attachment', attachment_deleted:'Deleted an attachment',
 board_archived:'Archived the board', board_created:'Created the board', board_deleted:'Deleted the board',
 board_restored:'Restored the board', board_transferred:'Transferred the board', board_updated:'Updated the board',
 card_archived:'Archived a card', card_assignees_changed:'Changed card assignees', card_blocked:'Blocked a card', card_unblocked:'Unblocked a card', card_created:'Created a card',
 card_dependency_added:'Added a card dependency', card_dependency_removed:'Removed a card dependency', card_labels_changed:'Changed card labels', card_moved:'Moved a card', card_recurred:'Created the next repeat', card_updated:'Updated a card',
 checkitem_added:'Added a checklist item', checkitem_deleted:'Deleted a checklist item',
 checkitem_done:'Completed a checklist item', checkitem_reopened:'Reopened a checklist item',
 column_created:'Created a column', column_deleted:'Deleted a column', column_reordered:'Reordered columns', column_updated:'Updated a column',
 comment_added:'Commented', comment_deleted:'Deleted a comment', comment_edited:'Edited a comment',
 evidence_chain_disabled:'Disabled the evidence chain', evidence_chain_enabled:'Enabled the evidence chain',
 guest_comment_added:'Guest commented', guest_token_created:'Created a guest link', guest_token_revoked:'Revoked a guest link',
 label_created:'Created a label', label_deleted:'Deleted a label', label_updated:'Updated a label',
 link_created:'Linked an object', link_deleted:'Removed an object link',
 share_created:'Shared the board', share_removed:'Removed board access', share_updated:'Changed board access',
 ticket_escalated:'Escalated to a ticket', time_booked:'Booked time', wip_limit_breached:'WIP limit exceeded'
};
function humanizeVerb(v){ var s=String(v||'').replace(/_/g,' ').trim(); return s?s.charAt(0).toUpperCase()+s.slice(1):''; }
function own(o,k){ return Object.prototype.hasOwnProperty.call(o,k); }
function activityLabel(verb){ return own(VERB_LABELS,verb)?t(VERB_LABELS[verb]):humanizeVerb(verb); }
function cardTitleById(id){ var hit=null; (boardData&&boardData.columns||[]).forEach(function(col){ (col.cards||[]).forEach(function(c){ if(c.id===id) hit=c.title; }); }); return hit; }
/* Card History (FM-AW-02): read-only projection of the existing card
   activity endpoint. Lazy (one GET on first expand), cached for the
   dialog's lifetime as the PROMISE (double expand cannot double fetch),
   and only whitelisted payload fields ever reach the DOM. */
var HISTORY_EXCLUDED=['comment_added','comment_edited','comment_deleted','guest_comment_added'];
var CARD_FIELD_LABELS={title:'Title',description_md:'Description',start_at:'Start',due_at:'Due',est_minutes:'Estimate',color_key:'Color',recurrence:'Repeat'};
function columnTitleById(id){ var hit=null; (boardData&&boardData.columns||[]).forEach(function(col){ if(Number(col.id)===Number(id)) hit=col.title; }); return hit; }
function columnHistoryLabel(id){ return columnTitleById(id)||t('Column #%s',[id]); }
function historyAssigneeName(c,uid){ var known=(c&&c.assigneeNames)||{}; var names=boardAssigneeNames(); return own(known,uid)?known[uid]:(own(names,uid)?names[uid]:uid); }
function historyDetail(c,a){
 var p=a.payload||{};
 if(a.verb==='card_moved'){
  if(p.fromColumnId==null||p.toColumnId==null) return '';
  return t('Moved from %s to %s',[columnHistoryLabel(p.fromColumnId),columnHistoryLabel(p.toColumnId)]);
 }
 if(a.verb==='card_updated'){
  var fields=(Array.isArray(p.fields)?p.fields:[]).map(function(f){ return own(CARD_FIELD_LABELS,f)?t(CARD_FIELD_LABELS[f]):humanizeVerb(f); }).filter(Boolean);
  return fields.length?t('Updated: %s',[fields.join(', ')]):'';
 }
 if(a.verb==='card_assignees_changed'){
  var added=(Array.isArray(p.added)?p.added:[]).map(function(u){ return historyAssigneeName(c,u); });
  var removed=(Array.isArray(p.removed)?p.removed:[]).map(function(u){ return historyAssigneeName(c,u); });
  var parts=[];
  if(added.length) parts.push(t('Added %s',[added.join(', ')]));
  if(removed.length) parts.push(t('Removed %s',[removed.join(', ')]));
  return parts.join(' · ');
 }
 if(a.verb==='attachment_added') return p.displayName?t('Added attachment: %s',[p.displayName]):'';
 if(a.verb==='time_booked') return p.durationMinutes!=null?t('Booked %s min',[p.durationMinutes]):'';
 if(a.verb==='wip_limit_breached') return (p.count!=null&&p.limit!=null)?t('WIP limit exceeded (%s/%s)',[p.count,p.limit]):'';
 return '';
}
/* S2.1 (FM-IX-01): relative time for recent entries, exact time always kept
   in <time datetime> and in the title. Malformed/missing dates fall back to
   the absolute stamp (never a raw key, never a dash for a real entry). */
function fmtRelativeTime(iso){
 var str=String(iso||''); if(str==='') return '';
 var ts=Date.parse(str.replace(' ','T')); if(isNaN(ts)) return '';
 var diff=Date.now()-ts; if(diff<0) diff=0;
 var mins=Math.floor(diff/60000), hours=Math.floor(diff/3600000), days=Math.floor(diff/86400000);
 if(diff<60000) return t('just now');
 if(diff<3600000) return PLC.n('%n minute ago','%n minutes ago',mins).replace('%n',String(mins));
 if(diff<86400000) return PLC.n('%n hour ago','%n hours ago',hours).replace('%n',String(hours));
 if(diff<7*86400000) return PLC.n('%n day ago','%n days ago',days).replace('%n',String(days));
 return PLC.fmtDateTime(str);
}
function timeEl(iso){
 var raw=String(iso||''); if(raw==='') return null;
 var datetime=raw.replace(' ','T');
 var abs=PLC.fmtDateTime(raw);
 var rel=fmtRelativeTime(raw);
 return el('time',{class:'plc-activity__time',datetime:datetime,title:abs,text:rel||abs});
}
function historySection(c,state){
 var details=el('details',{class:'plc-details plc-card-history'},[]);
 var summary=el('summary',{text:t('History')});
 var host=el('div',{class:'plc-card-history__body','aria-live':'polite'},[]);
 /* S2.1 (FM-HX-01): retention hint outside the live region so expanding
    History does not announce it as an update every time. */
 var retention=el('p',{class:'plc-hint plc-card-history__retention',text:t('History is kept for 90 days.'),hidden:'1'});
 details.appendChild(summary);
 details.appendChild(host);
 details.appendChild(retention);
 function draw(){
  /* Re-rendering removes whatever was focused (e.g. the Try again button
     after a successful retry) → focus would fall to <body>, outside the
     dialog, where Escape cannot be heard (documented dead-Escape class).
     Rebuild, then land back on the summary if focus was lost. */
  var hadFocus=host.contains(document.activeElement);
  host.innerHTML=''; host.removeAttribute('aria-busy');
  retention.hidden=!(state.entries!==null&&!state.error);
  if(state.error){
   host.appendChild(el('p',{class:'plc-hint',text:t('Could not load history.')}));
   var retry=el('button',{type:'button',class:'plc-btn plc-btn--secondary',text:t('Try again')});
   retry.addEventListener('click',function(){ state.error=false; state.promise=null; state.entries=null; load(); });
   host.appendChild(retry);
   if(hadFocus) retry.focus();
   return;
  }
  if(state.entries===null){ if(state.promise){ host.setAttribute('aria-busy','true'); host.appendChild(el('p',{class:'plc-hint',text:t('Loading…')})); } if(hadFocus) summary.focus(); return; }
  /* S6 (FM-SV-05): hidden verbs are filtered after the comment exclusions;
     the server prunes unknown/critical values before they ever arrive. */
  var hiddenVerbs=(PLC.boot&&Array.isArray(PLC.boot.historyVerbsHidden))?PLC.boot.historyVerbsHidden:[];
  var entries=state.entries.filter(function(a){ return HISTORY_EXCLUDED.indexOf(a.verb)<0&&hiddenVerbs.indexOf(a.verb)<0; });
  var capped=state.entries.length>=200;
  if(!entries.length){ host.appendChild(el('p',{class:'plc-hint',text:t('No changes yet.')})); if(capped) host.appendChild(el('p',{class:'plc-hint',text:t('Showing the latest 200 changes.')})); if(hadFocus) summary.focus(); return; }
  var list=el('ul',{class:'plc-card-history__list'},[]);
  entries.forEach(function(a){
   var li=el('li',{class:'plc-card-history__entry'},[]);
   li.appendChild(el('strong',{text:a.actorName||a.actorUid||''}));
   var detail=historyDetail(c,a);
   li.appendChild(document.createTextNode(' · '+activityLabel(a.verb)+(detail?' · '+detail:'')));
   var tel=timeEl(a.createdAt);
   if(tel){ li.appendChild(document.createTextNode(' · ')); li.appendChild(tel); }
   list.appendChild(li);
  });
  host.appendChild(list);
  if(capped) host.appendChild(el('p',{class:'plc-hint',text:t('Showing the latest 200 changes.')}));
  if(hadFocus) summary.focus();
 }
 function load(){
  if(state.promise||state.entries){ draw(); return; }
  state.error=false;
  state.promise=api('/cards/'+c.id+'/activity').then(function(d){ state.entries=Array.isArray(d.activity)?d.activity:[]; state.promise=null; (state.draw||draw)(); }).catch(function(){ state.promise=null; state.error=true; (state.draw||draw)(); });
  draw();
 }
 /* The dialog can refill while the request is in flight; point the shared
    state at the latest section so the resolving promise updates the live
    host instead of a detached one (stuck "Loading…" class). */
 state.draw=draw;
 details.addEventListener('toggle',function(){ state.open=details.open; if(details.open) load(); });
 if(state.open){ details.open=true; load(); } else { draw(); }
 return details;
}
function loadActivity(){
 var panel=qs('#plc-activity-panel'); var details=qs('#plc-activity'); var list=qs('#plc-activity-list');
 if(!panel||!list) return;
 api('/boards/'+boardId+'/activity?limit=50').then(function(d){
   var entries=d.activity||[];
   if(!entries.length){ panel.hidden=true; if(details) details.open=false; list.innerHTML=''; return; }
   list.innerHTML='';
   entries.forEach(function(a){
    var line=el('li',{},[]);
    line.appendChild(el('strong',{text:a.actorName||a.actorUid||''}));
    line.appendChild(document.createTextNode(' · '+activityLabel(a.verb)));
    var ct=a.cardId?cardTitleById(a.cardId):null;
    if(ct) line.appendChild(document.createTextNode(' · '+ct));
    line.appendChild(el('time',{class:'plc-activity__time',datetime:String(a.createdAt||''),text:' · '+PLC.fmtDateTime(a.createdAt)}));
    list.appendChild(line);
   });
   panel.hidden=false;
   if(details) details.open=true;
 }).catch(function(){ panel.hidden=true; if(details) details.open=false; });
}
function drawChainPanel(){
 var host=qs('#plc-chain-body'); var panel=qs('#plc-chain-panel'); if(!host||!panel) return;
 var b=boardData.board;
 host.innerHTML=''; panel.hidden=true;
 function show(node){ host.appendChild(node); panel.hidden=false; }
 if(b.evidenceChain){ panel.hidden=false; var exp=el('button',{type:'button',class:'plc-btn plc-btn--tertiary',text:t('Export evidence log')}); exp.addEventListener('click',function(){ exp.disabled=true; PLC.download('/boards/'+boardId+'/chain/export').then(function(blob){ PLC.saveBlob(blob,'plancheck-evidence-board-'+boardId+'.json'); }).catch(PLC.handleError).then(function(){ exp.disabled=false; }); }); api('/boards/'+boardId+'/chain/verify').then(function(r){ show(el('p',{class:'plc-hint',text:r.ok?t('Evidence chain verified (%s)',[r.count]):t('Evidence chain broken at %s',[r.brokenAt])})); host.appendChild(exp); }).catch(function(){ panel.hidden=true; }); return; }
 if(!b.evidenceChainLicensed){ show(el('p',{class:'plc-locked'},[el('span',{text:t('Evidence chain is a licensed PLC2 feature.')}),document.createTextNode(' '),el('a',{href:'mailto:dev@software-by-design.de?subject='+encodeURIComponent('PlanCheck evidence chain')+'&body='+encodeURIComponent('via=plc-evidence'),text:t('Learn more')})])); return; }
 if(b.role==='owner'||b.role==='manager'){ show(el('button',{type:'button',class:'plc-btn plc-btn--secondary',text:t('Enable evidence chain'),onclick:function(){ api('/boards/'+boardId,{method:'PATCH',json:{evidenceChain:true}}).then(function(){ announce(t('Evidence chain enabled')); render(); }).catch(PLC.handleError); }})); }
}
function drawGuestPanel(){
 var panel=qs('#plc-guest-panel'); var details=qs('#plc-guest-details'); var body=qs('#plc-guest-body');
 if(!panel||!body) return;
 var b=boardData.board;
 var canManage=(b.role==='owner'||b.role==='manager');
 if(!canManage){ panel.hidden=true; body.innerHTML=''; return; }
 panel.hidden=false;
 function lockedLine(){
   body.innerHTML='';
   body.appendChild(el('p',{class:'plc-locked'},[el('span',{text:t('Guest portal is a licensed PLC2 feature.')}),document.createTextNode(' '),el('a',{href:'mailto:dev@software-by-design.de?subject='+encodeURIComponent('PlanCheck guest portal')+'&body='+encodeURIComponent('via=plc-guest'),text:t('Learn more')})]));
   if(details) details.open=false;
 }
 api('/boards/'+boardId+'/guest-tokens').then(function(d){
   if(d.licensed===false||d.portalEnabled===false){ lockedLine(); return; }
   body.innerHTML='';
   var tokens=d.tokens||[];
   tokens.forEach(function(tk){
    var row=el('div',{class:'plc-guest-token-row'},[]);
    var expires=tk.expiresAt?t('Expires')+' '+String(tk.expiresAt).slice(0,10):'';
    row.appendChild(el('span',{class:'plc-guest-token-meta',text:tk.label+(expires?' \u00b7 '+expires:'')+(tk.revokedAt?' ('+t('revoked')+')':'')}));
    if(!tk.revokedAt){
     var rv=el('button',{type:'button',class:'plc-btn plc-btn--tertiary',text:t('Revoke')});
     rv.addEventListener('click',function(){
      confirmDialog(t('Revoke this guest link?'),function(){
       rv.disabled=true;
       api('/boards/'+boardId+'/guest-tokens/'+tk.id,{method:'DELETE'}).then(function(){ announce(t('Revoked')); drawGuestPanel(); }).catch(function(e){ rv.disabled=false; PLC.handleError(e); });
      });
     });
     row.appendChild(rv);
    }
    body.appendChild(row);
   });
   if(!tokens.length) body.appendChild(el('p',{class:'plc-hint',text:t('No guest tokens yet.')}));
   if(guestPlainToken) body.appendChild(el('p',{class:'plc-token-plain'},[document.createTextNode(t('Show once')+': '),el('code',{text:guestPlainToken})]));
   var labId='plc-guest-label';
   var lab=el('input',{type:'text',id:labId,class:'plc-input'});
   var btn=el('button',{type:'button',class:'plc-btn plc-btn--secondary',text:t('Create guest token'),onclick:function(){ btn.disabled=true; api('/boards/'+boardId+'/guest-tokens',{method:'POST',json:{label:lab.value||t('Guest')}}).then(function(r){ guestPlainToken=r.plainToken; if(details) details.open=true; drawGuestPanel(); }).catch(function(e){ btn.disabled=false; PLC.handleError(e); }); }});
   body.appendChild(el('div',{class:'plc-field'},[el('label',{class:'plc-label','for':labId,text:t('Guest label')}),lab]));
   body.appendChild(btn);
   if(details) details.open=tokens.length>0;
 }).catch(lockedLine);
}
/* ================= S3 Speed (FM-SP-01..05) =================
   One document-level key handler, one KEYMAP source for dispatch AND the
   shortcut sheet. Single-key shortcuts never fire in an editable control,
   an open kernel dialog, during IME composition or with a modifier; the
   whole engine is disabled by the per-user setting (WCAG 2.1.4). */
var shortcutsEnabled=(PLC.prefs&&PLC.prefs.shortcutsEnabled!==undefined)?PLC.prefs.shortcutsEnabled!==false:!(PLC.boot&&PLC.boot.shortcutsEnabled===false);
/* Expose the spec's boot flag without editing the synced check-shell kernel:
   the value comes from the page boot state (same user setting as
   /api/settings/personal). */
PLC.prefs=PLC.prefs||{}; PLC.prefs.shortcutsEnabled=shortcutsEnabled;
var pendingCardFocus=null, pendingCommentId=null;
/* S7 (FM-PV-03): personal column-collapse memory; bounded server-side. */
var boardPrefs=(PLC.boot&&PLC.boot.boardPrefs)||{};
var collapsedColumns=null, pendingCollapseFocus=null;
function initCollapsedColumns(){ var entry=boardPrefs[String(boardId)]||{}; collapsedColumns=(entry.collapsed||[]).map(Number); }
var persistBoardPrefs=PLC.debounce(function(){
 var map={}; Object.keys(boardPrefs||{}).forEach(function(k){ map[k]=boardPrefs[k]; });
 map[String(boardId)]={collapsed:collapsedColumns.slice()};
 api('/settings/personal',{method:'POST',json:{boardPrefs:map}}).then(function(d){ boardPrefs=d.boardPrefs||map; }).catch(PLC.handleError);
},300);
function toggleColumnCollapsed(colId){
 var i=collapsedColumns.indexOf(colId);
 if(i>=0) collapsedColumns.splice(i,1); else collapsedColumns.push(colId);
 pendingCollapseFocus=colId;
 drawBoard();
 persistBoardPrefs();
}
function focusedCardNode(){
 var ae=document.activeElement;
 return (ae&&ae.classList&&ae.classList.contains('plc-kanban-card'))?ae:null;
}
function focusedCard(){
 var n=focusedCardNode(); if(!n) return null;
 return findCard(parseInt(n.getAttribute('data-card-id'),10))||null;
}
function visibleCardNodes(){
 var out=[];
 Array.prototype.forEach.call(document.querySelectorAll?document.querySelectorAll('.plc-kanban-card'):[],function(n){
  if(n.hidden) return;
  if(typeof n.getClientRects==='function'&&n.getClientRects().length===0) return;
  var p=n.parentNode; while(p){ if(p.hidden) return; p=p.parentNode; }
  out.push(n);
 });
 return out;
}
function focusCard(step){
 var cards=visibleCardNodes(); if(!cards.length) return false;
 var idx=cards.indexOf(focusedCardNode());
 var next;
 if(idx<0) next=step>0?0:cards.length-1;
 else { next=idx+step; if(next<0||next>=cards.length) return false; }
 cards[next].focus(); return true;
}
function openFocusedCard(){ var c=focusedCard(); if(!c) return false; openCard(c); return true; }
function assignMeOnFocusedCard(){
 var c=focusedCard(); var me=currentUid();
 if(!c||me==='') return false;
 if(!boardData||['owner','manager','editor'].indexOf(boardData.board.role)<0) return false;
 var mine=(c.assignees||[]).indexOf(me)>=0;
 var next=(c.assignees||[]).filter(function(u){ return u!==me; });
 if(!mine) next.push(me);
 api('/cards/'+c.id+'/assignees',{method:'PUT',json:{assignees:next,expectedRevision:c.revision}}).then(function(){
  announce(mine?t('Unassigned from you'):t('Assigned to you')); return render();
 }).catch(function(e){ if(e&&e.status===409){ announce(t('This card was changed. Showing latest.')); render(); } else PLC.handleError(e); });
 return true;
}
function commentOnFocusedCard(){ var c=focusedCard(); if(!c) return false; pendingCardFocus='comment'; openCard(c); return true; }
function newCardFromKeyboard(){
 if(!boardData||['owner','manager','editor'].indexOf(boardData.board.role)<0) return false;
 var c=focusedCard(); var colId=c?c.columnId:null;
 if(colId===null&&boardData&&boardData.columns&&boardData.columns.length) colId=boardData.columns[0].id;
 if(colId===null) return false;
 quickAddColumn=colId; drawBoard();
 var qi=qs('#plc-quick-add-input'); if(qi) qi.focus();
 return true;
}
var KEYMAP=[
 {key:'j',label:'Next card',group:'Navigation',scope:'board',run:function(){ return focusCard(1); }},
 {key:'k',label:'Previous card',group:'Navigation',scope:'board',run:function(){ return focusCard(-1); }},
 {key:'?',label:'Keyboard shortcuts',group:'Navigation',scope:'board',run:function(){ openShortcutsSheet(); return true; }},
 {key:'o',label:'Open card',group:'Card actions',scope:'card',run:openFocusedCard},
 {key:'i',label:'Assign me / unassign me',group:'Card actions',scope:'card',run:assignMeOnFocusedCard},
 {key:'m',label:'Comment on card',group:'Card actions',scope:'card',run:commentOnFocusedCard},
 {key:'n',label:'New card',group:'Card actions',scope:'board',run:newCardFromKeyboard},
 {key:'Ctrl/Cmd+K',label:'Command palette',group:'Command palette',scope:'palette',displayOnly:true}
];
function openShortcutsSheet(){
 var groups=Object.create(null), order=[];
 KEYMAP.forEach(function(entry){ if(!groups[entry.group]){ groups[entry.group]=[]; order.push(entry.group); } groups[entry.group].push(entry); });
 var body=el('div',{class:'plc-form'},[]);
 order.forEach(function(group){
  body.appendChild(el('h3',{class:'plc-card-detail__title',text:t(group)}));
  var list=el('ul',{class:'plc-card-history__list'},[]);
  groups[group].forEach(function(entry){ list.appendChild(el('li',{},[el('kbd',{text:entry.key}),document.createTextNode(' '),el('span',{text:t(entry.label)})])); });
  body.appendChild(list);
 });
 PLC.openDialog({title:t('Keyboard shortcuts'),body:body,hideSubmit:true,cancelLabel:t('Close')});
}
function isEditableTarget(tg){
 if(!tg||typeof tg.closest!=='function') return false;
 if(tg.closest('input, textarea, select, [contenteditable="true"]')) return true;
 return !!tg.closest('[role="listbox"], .plc-picker__results, .plc-dialog');
}
/* Palette: command listbox over the same filters/actions. Boards are loaded
   once on first open and cached (invalidated on board mutations). */
var paletteBoards=null, paletteBoardsPromise=null;
function paletteCommands(){
 var base=PLC.appBase();
 var cmds=[
  {label:t('Go to board'),run:function(){ location.href=base+'/boards/'+boardId; }},
  {label:t('Go to timeline'),run:function(){ location.href=base+'/boards/'+boardId+'/timeline'; }},
  {label:t('Go to overview'),run:function(){ location.href=base+'/overview'; }},
  {label:t('Go to dashboard'),run:function(){ location.href=base+'/dashboard'; }},
  {label:t('Create card'),run:newCardFromKeyboard},
  {label:t('Move focused card'),run:function(){ var c=focusedCard(); if(c) openMove(c); }}
 ];
 (paletteBoards||[]).forEach(function(b){ cmds.push({label:t('Switch to board %s',[b.title]),run:function(){ location.href=base+'/boards/'+b.id; }}); });
 return cmds;
}
function openPalette(){
 var inputId='plc-palette-input', listId='plc-palette-list';
 var input=el('input',{type:'text',id:inputId,class:'plc-input',role:'combobox','aria-expanded':'true','aria-controls':listId,'aria-autocomplete':'list','aria-activedescendant':'',autocomplete:'off','aria-label':t('Command palette')});
 var list=el('ul',{id:listId,class:'plc-picker__results',role:'listbox','aria-label':t('Commands')});
 var status=el('p',{class:'plc-hint',role:'status'});
 var active=0, filtered=[];
 function run(cmd){ if(!cmd) return; dlgApi.close(); cmd.run(); }
 function draw(){
  list.innerHTML='';
  var q=input.value.trim().toLowerCase();
  filtered=paletteCommands().filter(function(c){ return c.label.toLowerCase().indexOf(q)>=0; });
  if(active>=filtered.length) active=0;
  filtered.forEach(function(c,i){
   var li=el('li',{class:'plc-picker__result',role:'option',id:'plc-palette-opt-'+i,'aria-selected':i===active?'true':'false',text:c.label});
   li.addEventListener('mousedown',function(ev){ ev.preventDefault(); run(c); });
   list.appendChild(li);
  });
  if(!filtered.length) list.appendChild(el('li',{class:'plc-picker__empty',role:'option','aria-disabled':'true',text:t('No matching commands.')}));
  input.setAttribute('aria-activedescendant',filtered[active]?'plc-palette-opt-'+active:'');
 }
 function loadBoards(){
  if(paletteBoards!==null){ status.textContent=''; draw(); return; }
  if(paletteBoardsPromise) return;
  status.textContent=t('Loading…');
  paletteBoardsPromise=api('/boards').then(function(d){ paletteBoards=Array.isArray(d.boards)?d.boards:[]; paletteBoardsPromise=null; status.textContent=''; draw(); })
   .catch(function(){ paletteBoardsPromise=null; status.textContent=t('Could not load boards.'); var retry=el('button',{type:'button',class:'plc-btn plc-btn--secondary',text:t('Try again')}); retry.addEventListener('click',function(){ retry.remove(); loadBoards(); }); status.appendChild(document.createTextNode(' ')); status.appendChild(retry); });
 }
 input.addEventListener('input',function(){ active=0; draw(); });
 input.addEventListener('keydown',function(ev){
  if(ev.key==='ArrowDown'&&filtered.length){ ev.preventDefault(); active=Math.min(active+1,filtered.length-1); draw(); }
  else if(ev.key==='ArrowUp'&&filtered.length){ ev.preventDefault(); active=Math.max(active-1,0); draw(); }
  else if(ev.key==='Enter'){ ev.preventDefault(); run(filtered[active]); }
 });
 var body=el('div',{class:'plc-form'},[input,status,list]);
 var dlgApi=PLC.openDialog({title:t('Command palette'),body:body,wide:true,hideSubmit:true,cancelLabel:t('Close')});
 draw(); loadBoards();
}
document.addEventListener('keydown',function(ev){
 /* Palette first: Ctrl/Cmd+K is the one modifier shortcut, and it must not
    open inside a textarea (NN-SP-04). */
 if((ev.ctrlKey||ev.metaKey)&&!ev.altKey&&String(ev.key).toLowerCase()==='k'){
  if(isEditableTarget(ev.target)) return;
  ev.preventDefault(); openPalette(); return;
 }
 if(ev.defaultPrevented||ev.isComposing||ev.altKey||ev.metaKey||ev.ctrlKey) return;
 if(!shortcutsEnabled) return;
 if(isEditableTarget(ev.target)) return;
 if(document.querySelector('dialog.plc-dialog[open]')) return;
 var cardFocused=!!focusedCardNode();
 for(var i=0;i<KEYMAP.length;i++){
  var k=KEYMAP[i];
  if(k.displayOnly||k.key!==ev.key) continue;
  if(k.scope==='card'&&!cardFocused) continue;
  if(k.scope==='palette') continue;
  var ran=false; try{ ran=!!k.run(); }catch(e){ ran=false; }
  if(ran) ev.preventDefault();
  return;
 }
});
var shortcutsBtn=qs('#plc-shortcuts-btn');
if(shortcutsBtn) shortcutsBtn.addEventListener('click',openShortcutsSheet);

/* S8 (FM-DP-01): 30s version poll, only on a visible board with no open
   dialog/composer/menu and no request in flight. Backoff 30→60→120→300s,
   reset on success; a 404 stops polling. A change re-renders the board
   while keeping filters/search/sort/URL, restores the scroll offset and
   announces once - focus is never moved. */
var boardVersion=null, pollDelay=30000, pollTimer=null, versionInFlight=false;
function scheduleVersionPoll(){ if(pollTimer!==null) window.clearTimeout(pollTimer); pollTimer=window.setTimeout(checkVersion,pollDelay); }
function checkVersion(){
 pollTimer=null;
 if(!boardId||document.hidden) return;
 if(versionInFlight||qs('dialog.plc-dialog[open]')||quickAddColumn!==null||columnMenuFor!==null){ scheduleVersionPoll(); return; }
 versionInFlight=true;
 api('/boards/'+boardId+'/version').then(function(d){
  versionInFlight=false;
  var next=String(d.version||'');
  if(boardVersion!==null&&next!==boardVersion){ boardVersion=next; refreshFromVersion(); }
  else if(boardVersion===null) boardVersion=next;
  pollDelay=30000; scheduleVersionPoll();
 }).catch(function(e){
  versionInFlight=false;
  if(e&&e.status===404) return;
  pollDelay=Math.min(pollDelay*2,300000); scheduleVersionPoll();
 });
}
function refreshFromVersion(){
 var scrollY=window.scrollY||0;
 var done=render();
 function finish(){ try{ window.scrollTo(0,scrollY); }catch(e){} announce(t('Board updated.')); }
 if(done&&done.then) done.then(finish); else finish();
}
document.addEventListener('visibilitychange',function(){ if(!document.hidden){ pollDelay=30000; checkVersion(); } });

boardId=boardFromUrl();
initCollapsedColumns();
initFiltersFromUrl();
/* Back/forward between board URLs re-reads the filter params (the URL is
   the state; replaceState never adds an entry per toggle). */
window.addEventListener('popstate',function(){ initFiltersFromUrl(); if(!boardData) return; applyUrlFiltersForBoard(); if(labelsPromise) applyUrlFiltersForLabels(); drawBoard(); });
/* Column-menu dismissal: Escape returns focus to the trigger, an outside
   click closes without stealing focus. */
document.addEventListener('keydown',function(ev){ if(ev.key==='Escape'&&columnMenuFor!==null){ ev.stopPropagation(); closeColumnMenu(true); } });
document.addEventListener('click',function(ev){ if(columnMenuFor===null) return; var menu=document.getElementById('plc-column-menu-'+columnMenuFor); if(menu&&menu.parentNode&&menu.parentNode.contains(ev.target)) return; closeColumnMenu(false); });
var clearBtn=qs('#plc-clear-filters'); if(clearBtn) clearBtn.addEventListener('click',clearFilters);
/* S7 (FM-PV-04): search is debounced and filters client-side (zero requests);
   sort is a view of the same column data. Both persist through the URL. */
var searchInput=qs('#plc-board-search');
var applySearch=PLC.debounce(function(){
 if(!searchInput) return;
 searchQuery=String(searchInput.value||'').trim().slice(0,200);
 var sc=qs('#plc-board-search-clear'); if(sc) sc.hidden=searchQuery==='';
 writeFilterUrl(); drawBoard();
},150);
if(searchInput) searchInput.addEventListener('input',applySearch);
var searchClear=qs('#plc-board-search-clear');
if(searchClear) searchClear.addEventListener('click',function(){ if(searchInput) searchInput.value=''; searchQuery=''; sortMode='position'; var ssel=qs('#plc-board-sort'); if(ssel) ssel.value='position'; searchClear.hidden=true; writeFilterUrl(); drawBoard(); if(searchInput) searchInput.focus(); });
var sortSelect=qs('#plc-board-sort');
if(sortSelect) sortSelect.addEventListener('change',function(){ sortMode=['position','due','title','updated'].indexOf(sortSelect.value)>=0?sortSelect.value:'position'; writeFilterUrl(); drawBoard(); });
var shareBtn=qs('#plc-share-btn'); if(shareBtn) shareBtn.addEventListener('click',openShareDialog);
var actionsBtn=qs('#plc-board-actions-btn'); if(actionsBtn) actionsBtn.addEventListener('click',openBoardActions);
var archiveBtn=qs('#plc-archive-btn'); if(archiveBtn) archiveBtn.addEventListener('click',openArchiveDialog);
var onMqChange=function(){ if(boardData) drawBoard(); };
if(mobileMq.addEventListener) mobileMq.addEventListener('change',onMqChange);
else if(mobileMq.addListener) mobileMq.addListener(onMqChange);
qs('#plc-add-column-btn').addEventListener('click',function(){ if(!boardId) return; promptText(t('Column title')).then(function(title){ if(title) return api('/boards/'+boardId+'/columns',{method:'POST',json:{title:title}}); }).then(render).catch(PLC.handleError); });
qs('#plc-teacher-dismiss').addEventListener('click',function(){ qs('#plc-teacher').hidden=true; api('/settings/personal',{method:'POST',json:{teacherDismissed:true}}).catch(function(){}); });
render();
scheduleVersionPoll();
})();
