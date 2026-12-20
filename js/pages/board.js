(function(){'use strict'; if(!window.PLC) return; var t=PLC.t, api=PLC.api, el=PLC.el;
var boardId=null, boardData=null, labels=[], moveCard=null, shown={}, filterLabels=[], filterAssignees=[], deleteColumn=null, labelsPromise=null, quickAddColumn=null;
var mobileMq=window.matchMedia('(max-width: 768px)'), mobileColumn=0, guestPlainToken=null;
function qs(s){return document.querySelector(s);}
function boardFromUrl(){ var m=location.pathname.match(/boards\/(\d+)/); return m?parseInt(m[1],10):null; }
function announce(msg){ var r=document.getElementById('plc-live-region'); if(r) r.textContent=msg; }
function confirmDialog(text,cb){ PLC.confirmDialog(t('Confirm'),text,{confirmLabel:t('Confirm')}).then(function(ok){ if(ok) cb(); }); }
function cardVisible(c){ return (!filterLabels.length||(c.labelIds||[]).some(function(id){ return filterLabels.indexOf(String(id))>=0; })) && (!filterAssignees.length||(c.assignees||[]).some(function(u){ return filterAssignees.indexOf(u)>=0; })); }
function allCardsFlat(){ var out=[]; (boardData&&boardData.columns||[]).forEach(function(col){ (col.cards||[]).forEach(function(c){ out.push(c); }); }); return out; }
function updateFilterCount(){
 var countEl=qs('#plc-filter-count'); var clearBtn=qs('#plc-clear-filters');
 var flat=allCardsFlat(); var vis=flat.filter(cardVisible).length;
 if(countEl) countEl.textContent=(filterLabels.length||filterAssignees.length)?t('Showing %s of %s cards',[vis,flat.length]):'';
 if(clearBtn) clearBtn.hidden=!(filterLabels.length||filterAssignees.length);
}
function toggleIn(arr,v){ var i=arr.indexOf(v); if(i>=0) arr.splice(i,1); else arr.push(v); }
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
     var val=valueOf(it); var on=(kind==='label'?filterLabels:filterAssignees).indexOf(val)>=0;
     var btn=el('button',{type:'button',class:'plc-filter','data-filter-kind':kind,'data-filter-value':val,'aria-pressed':on?'true':'false',text:textOf(it)});
     if(colorOf) btn.setAttribute('data-color',colorOf(it)||'');
     btn.addEventListener('click',function(){
       if(kind==='label') toggleIn(filterLabels,val); else toggleIn(filterAssignees,val);
       drawBoard();
     });
     bar.appendChild(btn);
   });
   grp.appendChild(bar);
   host.appendChild(grp);
 }
 pillGroup('label',t('Labels'),labels,function(l){ return String(l.id); },function(l){ return l.title; },function(l){ return l.colorKey||''; });
 var seen={}; (boardData.shares||[]).forEach(function(s){ if(s.ptype==='user') seen[s.participantId]=1; }); allCardsFlat().forEach(function(c){ (c.assignees||[]).forEach(function(u){ seen[u]=1; }); });
 var aNames=boardAssigneeNames(); pillGroup('assignee',t('Assignees'),Object.keys(seen).sort(),function(u){ return u; },function(u){ return aNames[u]||u; },null);
 if(activeKind&&activeId!==null){ var again=host.querySelector('[data-filter-kind=\"'+activeKind+'\"][data-filter-value=\"'+activeId+'\"]'); if(again) again.focus(); }
 updateFilterCount();
}
function clearFilters(){ filterLabels=[]; filterAssignees=[]; drawBoard(); var f=qs('#plc-board-filters'); if(f){ var first=f.querySelector('button'); if(first) first.focus(); } }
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
   boardData=d; shown={}; drawBoard(); loadActivity(); drawGuestPanel(); drawChainPanel();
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
function ensureLabels(){ if(labelsPromise) return; labelsPromise=api('/boards/'+boardId+'/labels').then(function(ld){ labels=ld.labels||[]; drawFilters(); drawBoard(); }).catch(function(){ labels=[]; }); }
function badgeIcon(name){ var tpl=document.querySelector('template[data-plc-icon="'+name+'"]'); if(!tpl||!tpl.content) return null; return tpl.content.cloneNode(true); }
function badgeWithIcon(icon,cls,text){ var b=el('span',{class:cls}); var ic=badgeIcon(icon); if(ic) b.appendChild(ic); b.appendChild(document.createTextNode(text)); return b; }
/* Icon + screen-reader label + optional visible count. The sr label comes
   first so the badge reads "Attachments 2", never a bare "2". */
function iconBadge(icon,cls,visible,srLabel,dataBadge){ var b=el('span',{class:cls}); var ic=badgeIcon(icon); if(ic) b.appendChild(ic); if(srLabel) b.appendChild(el('span',{class:'plc-sr-only',text:srLabel})); if(visible) b.appendChild(document.createTextNode(visible)); if(dataBadge) b.setAttribute('data-badge',dataBadge); return b; }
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
function boardAssigneeNames(){ var m={}; (boardData&&boardData.columns||[]).forEach(function(col){ (col.cards||[]).forEach(function(c){ Object.keys(c.assigneeNames||{}).forEach(function(u){ m[u]=c.assigneeNames[u]; }); }); }); return m; }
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
}
function drawBoard(){ var root=qs('#plc-board'); root.innerHTML=''; var b=boardData.board; document.title=b.title+' — PlanCheck';
 var tl=qs('#plc-timeline-link'); if(tl) tl.href=PLC.appBase()+'/boards/'+boardId+'/timeline';
 var bh=qs('#plc-board-heading'); if(bh) bh.textContent=b.title;
 ensureLabels();
 drawFilters();
 var cols=boardData.columns||[];
 if(mobileMq.matches&&mobileColumn>=cols.length) mobileColumn=0;
 drawColumnSwitcher();
 var boardEl=el('div',{class:'plc-kanban'},[]);
 var canEdit=['owner','manager','editor'].indexOf(b.role)>=0;
 cols.forEach(function(col,colIdx){
   var doneTitle=/done|finished|complete|completed|erledigt|fertig|abgeschlossen/i.test(col.title);
   var colEl=el('section',{class:'plc-column'+(doneTitle?' plc-column--done':'')+(col.wipBreached?' plc-column--wip':''),'data-column-id':String(col.id),'aria-label':col.title},[]);
   var head=el('header',{class:'plc-column__header'},[el('span',{class:'plc-column__marker','aria-hidden':'true'}),el('h3',{text:col.title}),el('span',{class:'plc-badge plc-column__count',text:String(col.wipCount)+(col.wipLimit!=null?'/'+col.wipLimit:'')})]);
   if(col.wipBreached) head.appendChild(el('span',{class:'plc-badge plc-badge--warn',text:t('WIP limit exceeded')}));
   if(b.role==='owner'||b.role==='manager'){
     var colsNow=boardData.columns;
     var reorder=function(from,to){ if(to<0||to>=colsNow.length) return; var ids=colsNow.map(function(x){ return x.id; }); var moved=ids.splice(from,1)[0]; ids.splice(to,0,moved); api('/boards/'+boardId+'/columns/reorder',{method:'POST',json:{columnIds:ids}}).then(function(){ announce(t('Columns reordered')); render(); }).catch(PLC.handleError); };
     /* MH-02 column reorder: keyboard-reachable buttons, never dnd-only. */
     head.appendChild(el('button',{type:'button',class:'plc-btn plc-btn--tertiary plc-btn--icon','aria-label':t('Move column left')+' '+col.title,title:t('Move column left'),text:'\u2039',disabled:colIdx===0?'disabled':null,onclick:function(){ reorder(colIdx,colIdx-1); }}));
     head.appendChild(el('button',{type:'button',class:'plc-btn plc-btn--tertiary plc-btn--icon','aria-label':t('Move column right')+' '+col.title,title:t('Move column right'),text:'\u203a',disabled:colIdx===colsNow.length-1?'disabled':null,onclick:function(){ reorder(colIdx,colIdx+1); }}));
     var delBtn=el('button',{type:'button',class:'plc-btn plc-btn--tertiary plc-btn--icon plc-column__delete','aria-label':t('Delete column')+' '+col.title,title:t('Delete column')+' '+col.title,onclick:function(){ openColumnDelete(col); }}); var iconTpl=document.querySelector('template[data-plc-icon="trash-2"]'); if(iconTpl&&iconTpl.content) delBtn.appendChild(iconTpl.content.cloneNode(true)); else delBtn.textContent=t('Delete column'); head.appendChild(delBtn); }
   colEl.appendChild(head);
   var list=el('div',{class:'plc-column__cards'},[]);
   var visible=col.cards.filter(cardVisible);
   var lim=shown[col.id]||50; visible.slice(0,lim).forEach(function(c){ list.appendChild(cardEl(c,col,canEdit)); }); if(visible.length>lim) list.appendChild(el('button',{type:'button',class:'plc-btn plc-btn--tertiary',text:t('Show more')+' ('+(visible.length-lim)+')',onclick:function(){ shown[col.id]=lim+50; drawBoard(); }}));
   if(!visible.length) list.appendChild(el('p',{class:'plc-column__empty',text:t('No cards yet')}));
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
 /* Below 768px columns stack via CSS (design-system principle 7:
    reflow, don't shrink/hide). No JS column hiding. */
}
function findCard(id){ var found=null; (boardData.columns||[]).forEach(function(col){ col.cards.forEach(function(c){ if(c.id===id) found=c; }); }); return found; }
function cardEl(c,col,canEdit){ var node=el('article',{class:'plc-card plc-kanban-card','data-card-id':String(c.id),tabindex:'0','aria-label':c.title},[]);
 /* §10: dnd is a desktop affordance; below 768px the Move dialog is the path. */
 if(canEdit&&!mobileMq.matches){ node.draggable=true; node.addEventListener('dragstart',function(ev){ ev.dataTransfer.setData('text/plain',String(c.id)); ev.dataTransfer.effectAllowed='move'; node.classList.add('plc-kanban-card--dragging'); }); node.addEventListener('dragend',function(){ node.classList.remove('plc-kanban-card--dragging'); }); }
 /* Bare-card Enter opens Move (documented shortcut); Enter on inner
    buttons (Open/Move) must reach the button — ev.target is the button
    then, and hijacking it made detail unreachable by keyboard Enter. */
 node.addEventListener('keydown',function(ev){ if(ev.key==='Enter'&&ev.target===node){ ev.preventDefault(); openMove(c); } });
 node.addEventListener('click',function(){ openCard(c); });
 node.appendChild(el('h4',{text:c.title}));
 var badges=el('div',{class:'plc-badge-row'},[]);
 if(c.checklist&&c.checklist.total) badges.appendChild(badgeWithIcon('check-circle','plc-badge plc-badge--neutral',c.checklist.done+'/'+c.checklist.total));
 if(c.dueAt){ var ds=dueState(c.dueAt); var dueBadge=badgeWithIcon('calendar','plc-badge '+ds.cls,ds.text); dueBadge.setAttribute('title',String(c.dueAt).slice(0,10)); badges.appendChild(dueBadge); }
 if(c.bookedMinutes) badges.appendChild(badgeWithIcon('calendar-clock','plc-badge plc-badge--success',c.bookedMinutes+' min'));
 if(c.attachmentCount) badges.appendChild(iconBadge('paperclip','plc-badge plc-badge--neutral',String(c.attachmentCount),t('Attachments'),'attachments'));
 if(c.descriptionMd) badges.appendChild(iconBadge('file-text','plc-badge plc-badge--neutral','',t('Has description'),'description'));
 (c.assignees||[]).forEach(function(u){ var an=assigneeName(c,u); badges.appendChild(el('span',{class:'plc-avatar',title:an,'aria-hidden':'true',text:avatarInitials(an)})); });
 (c.labelIds||[]).forEach(function(id){ var lab=labels.filter(function(x){return x.id===id;})[0]; if(lab){ var lb=el('span',{class:'plc-badge plc-badge--info plc-badge--label','data-color':lab.colorKey||''}); lb.appendChild(el('span',{class:'plc-badge__dot','aria-hidden':'true'})); lb.appendChild(document.createTextNode(lab.title)); badges.appendChild(lb); } });
 node.appendChild(badges);
 if(canEdit){ var menu=el('div',{class:'plc-card__actions'},[]); menu.appendChild(el('button',{type:'button',class:'plc-btn plc-btn--tertiary',text:t('Move'),onclick:function(ev){ ev.stopPropagation(); openMove(c); }})); menu.appendChild(el('button',{type:'button',class:'plc-btn plc-btn--tertiary',text:t('Open'),onclick:function(ev){ev.stopPropagation(); openCard(c);}})); node.appendChild(menu); }
 return node; }
function openMove(card){ moveCard=card; var colSel=el('select',{id:'plc-move-column',name:'columnId','aria-label':t('Column')}); (boardData.columns||[]).forEach(function(col){ colSel.appendChild(el('option',{value:String(col.id),text:col.title,selected:col.id===card.columnId})); }); var posSel=el('select',{id:'plc-move-position',name:'position','aria-label':t('Position')}); var body=el('div',{class:'plc-form'},[el('div',{class:'plc-field'},[el('label',{class:'plc-label','for':'plc-move-column',text:t('Column')}),colSel]),el('div',{class:'plc-field'},[el('label',{class:'plc-label','for':'plc-move-position',text:t('Position')}),posSel])]); PLC.openDialog({title:t('Move card'),body:body,submitLabel:t('Move'),onSubmit:function(fd){ var colId=parseInt(fd.get('columnId'),10); var v=String(fd.get('position')||''); var after=v&&v.indexOf('before:')!==0?parseInt(v,10):null; var before=v&&v.indexOf('before:')===0?parseInt(v.slice(7),10):null; doMove(moveCard,colId,after,before); }}); fillPositions(true); }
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
  onSubmit:function(fd){ var dest=fd.get('destinationColumnId')?parseInt(fd.get('destinationColumnId'),10):null; var target=deleteColumn; return api('/boards/'+boardId+'/columns/'+target.id,{method:'DELETE',json:{destinationColumnId:dest}}).then(function(){ announce(t('Deleted')); render(); }); }});
}
function doMove(card,colId,after,before){ if(!card) return; api('/cards/'+card.id+'/move',{method:'POST',json:{columnId:colId,afterCardId:after,beforeCardId:before,expectedRevision:card.revision}}).then(function(d){ announce(t('Moved')+' "'+card.title+'"'); if(d.wipExceeded) announce(t('WIP limit exceeded')); render(); }).catch(function(e){ if(e.status===409){ announce(t('This card was changed. Showing latest.')); render(); } else PLC.handleError(e); }); }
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
function openHashCard(){ var m=String(location.hash||'').match(/^#card-(\d+)$/); if(m) refreshCard(parseInt(m[1],10)); }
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
   api2.dialog.addEventListener('close',function(){ cardDlg=null; if(/^#card-\d+$/.test(location.hash)){ try{ history.replaceState(null,'',location.pathname+location.search); }catch(e){} } });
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
 /* Meta as labelled fields (was one cryptic hint line that always
    showed a bare "0 Minutes"). Rows render only when they carry data. */
 var metaRows=[];
 function metaRow(label,node){ metaRows.push(el('div',{class:'plc-card-detail__meta-row'},[el('dt',{class:'plc-card-detail__meta-label',text:label}),node])); }
 var today=new Date().toISOString().slice(0,10);
 if(c.dueAt){ var ds2=dueState(c.dueAt); var overdue2=ds2.cls==='plc-badge--danger'; var dueNode=el('dd',{class:'plc-card-detail__meta-value'+(overdue2?' plc-card-detail__meta-value--overdue':'')},[]); dueNode.appendChild(document.createTextNode(String(c.dueAt).slice(0,10))); if(ds2.text!==(t('Due')+' '+String(c.dueAt).slice(0,10))) dueNode.appendChild(el('span',{class:'plc-badge '+ds2.cls,text:ds2.text})); metaRow(t('Due'),dueNode); }
 if(c.startAt) metaRow(t('Start'),el('dd',{class:'plc-card-detail__meta-value',text:String(c.startAt).slice(0,10)}));
 if(c.estMinutes!=null) metaRow(t('Estimate'),el('dd',{class:'plc-card-detail__meta-value',text:c.estMinutes+' '+t('Minutes')}));
 if(c.bookedMinutes) metaRow(t('Booked'),el('dd',{class:'plc-card-detail__meta-value',text:c.bookedMinutes+' '+t('Minutes')}));
 if(c.assignees&&c.assignees.length){ var aWrap=el('dd',{class:'plc-card-detail__meta-value plc-card-detail__assignees'},[]); c.assignees.forEach(function(u){ var an=assigneeName(c,u); var chip=el('span',{class:'plc-card-detail__assignee'}); chip.appendChild(el('span',{class:'plc-avatar',title:an,'aria-hidden':'true',text:avatarInitials(an)})); chip.appendChild(el('span',{text:an})); aWrap.appendChild(chip); }); metaRow(t('Assignees'),aWrap); }
 var labObjs=(c.labelIds||[]).map(function(id){ return labels.filter(function(x){return x.id===id;})[0]||null; }).filter(function(x){return x!==null;});
 if(labObjs.length){ var lWrap=el('dd',{class:'plc-card-detail__meta-value'},[]); labObjs.forEach(function(lab){ var lb2=el('span',{class:'plc-badge plc-badge--info plc-badge--label','data-color':lab.colorKey||''}); lb2.appendChild(el('span',{class:'plc-badge__dot','aria-hidden':'true'})); lb2.appendChild(document.createTextNode(lab.title)); lWrap.appendChild(lb2); }); metaRow(t('Labels'),lWrap); }
 if(metaRows.length) root.appendChild(el('dl',{class:'plc-card-detail__meta'},metaRows));
 /* Moving lives here too: the detail dialog is where a member already is when they decide the card belongs elsewhere. Close it first so the move dialog is not stacked under a stale card view. */
 if(canEdit) root.appendChild(el('div',{class:'plc-card-detail__actions-row'},[el('button',{type:'button',class:'plc-btn plc-btn--secondary',text:t('Move card'),onclick:function(){ if(cardDlg&&cardDlg.api) cardDlg.api.close(); openMove(c); }})]));
 /* Description — Edit card owns the section head (one CTA per action),
    not a loose button between description and checklist. */
 var editBtn=canEdit?el('button',{type:'button',class:'plc-btn plc-btn--secondary',text:t('Edit card'),onclick:function(){ openCardEdit(c); }}):null;
 if(c.descriptionHtml||editBtn){ var dsec=section(t('Description'),editBtn); if(c.descriptionHtml) dsec.appendChild(el('div',{class:'plc-card-html',html:c.descriptionHtml})); else dsec.appendChild(el('p',{class:'plc-hint plc-card-detail__empty',text:t('No description yet.')})); }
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
  } else csec.appendChild(el('p',{class:'plc-hint plc-card-detail__empty',text:t('No checklist items yet.')}));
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
    Content-Disposition: attachment (NN-11) — never inline. */
 var atts=c.attachments||[];
 if(atts.length||canEdit){
  var asec=section(t('Attachments'));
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
 }
 /* Comments */
 var comments=c.comments||[];
 var cmsec=section(t('Comments'));
 if(comments.length){
  var clist=el('div',{class:'plc-comments__list'},[]);
  var myUid=''; try{ myUid=(window.OC&&OC.getCurrentUser&&OC.getCurrentUser().uid)||''; }catch(e){}
  comments.forEach(function(cm){
   var chead=el('p',{class:'plc-comment__head'},[el('strong',{text:cm.authorUid})]);
   if(cm.createdAt) chead.appendChild(el('span',{class:'plc-comment__time',text:String(cm.createdAt).slice(0,16).replace('T',' ')}));
   var commentEl=el('article',{class:'plc-comment'},[chead,el('p',{class:'plc-comment__body',text:cm.body})]);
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
   clist.appendChild(commentEl);
  });
  cmsec.appendChild(clist);
 } else cmsec.appendChild(el('p',{class:'plc-hint plc-card-detail__empty',text:t('No comments yet.')}));
 if(canEdit||c.role==='viewer'){
  var taId='plc-card-comment-'+c.id;
  var ta=el('textarea',{id:taId,class:'plc-textarea',rows:'3',placeholder:t('Write a comment\u2026')});
  var postBtn=el('button',{type:'button',class:'plc-btn plc-btn--primary',text:t('Comment'),onclick:function(){ if(!ta.value.trim()){ ta.focus(); return; } postBtn.disabled=true; api('/cards/'+c.id+'/comments',{method:'POST',json:{body:ta.value}}).then(function(){ refreshCard(c.id); }).catch(function(e){ postBtn.disabled=false; PLC.handleError(e); }); }}); postBtn.disabled=true;
  ta.addEventListener('input',function(){ postBtn.disabled=!ta.value.trim(); });
  cmsec.appendChild(el('div',{class:'plc-field'},[el('label',{class:'plc-label','for':taId,text:t('Add a comment')}),ta]));
  cmsec.appendChild(el('div',{class:'plc-card-detail__actions-row'},[postBtn]));
 }
 /* Links + bridge actions (editors) */
 if(canEdit){
  var lsec=section(t('Links'));
  (c.links||[]).forEach(function(l){
   var linkRow=el('p',{class:'plc-card-detail__link'},[document.createTextNode(l.available?l.displayLabel:t('Unavailable'))]);
   var delLink=el('button',{type:'button',class:'plc-btn plc-btn--tertiary plc-btn--icon','aria-label':t('Delete link')+' '+(l.displayLabel||''),text:'\u00d7'});
   delLink.addEventListener('click',function(){ delLink.disabled=true; api('/cards/'+c.id+'/links/'+l.id,{method:'DELETE'}).then(function(){ refreshCard(c.id); }).catch(function(e){ delLink.disabled=false; PLC.handleError(e); }); });
   linkRow.appendChild(delLink);
   lsec.appendChild(linkRow);
  });
  var ltId='plc-card-link-target-'+c.id, lidId='plc-card-link-id-'+c.id;
  var lt=el('select',{id:ltId,class:'plc-select'}); [['projectcheck','project','Project (ProjectCheck)'],['ticketcheck','ticket','Ticket (TicketCheck)'],['customercheck','customer','Customer (CustomerCheck)']].forEach(function(x){ lt.appendChild(el('option',{value:x[0]+':'+x[1],text:t(x[2])})); });
  var lid=el('input',{type:'text',id:lidId,class:'plc-input',autocomplete:'off'});
  var lb=el('button',{type:'button',class:'plc-btn plc-btn--secondary',text:t('Link'),onclick:function(){ var parts=lt.value.split(':'); lb.disabled=true; api('/cards/'+c.id+'/links',{method:'POST',json:{targetApp:parts[0],targetType:parts[1],targetId:lid.value.trim()}}).then(function(){ refreshCard(c.id); }).catch(function(e){ lb.disabled=false; PLC.handleError(e); }); }}); lb.disabled=true;
  lid.addEventListener('input',function(){ lb.disabled=!lid.value.trim(); });
  lsec.appendChild(el('div',{class:'plc-card-detail__link-form'},[
   el('div',{class:'plc-field'},[el('label',{class:'plc-label','for':ltId,text:t('Target')}),lt]),
   el('div',{class:'plc-field'},[el('label',{class:'plc-label','for':lidId,text:t('Target ID')}),lid,el('p',{class:'plc-hint',text:t('Enter the ID of the existing object.')})]),
   lb
  ]));
  var actRow=el('div',{class:'plc-card-detail__action-row'},[]);
  if(c.bridgeAvailable){ actRow.appendChild(el('button',{type:'button',class:'plc-btn plc-btn--secondary',text:t('Book time'),onclick:function(){ bookTime(c); }})); }
  if(c.ticketAvailable){ var escKey='esc-'+c.id+'-'+Date.now()+'-'+Math.floor(Math.random()*1e9); var eb=el('button',{type:'button',class:'plc-btn plc-btn--secondary',text:t('Escalate to ticket'),onclick:function(){ confirmDialog(t('Create a ticket from this card?'),function(){ eb.disabled=true; api('/cards/'+c.id+'/escalate',{method:'POST',json:{idempotencyKey:escKey}}).then(function(){ announce(t('Ticket created')); refreshCard(c.id); }).catch(function(e){ eb.disabled=false; PLC.handleError(e); }); }); }}); actRow.appendChild(eb); }
  if(actRow.children.length) lsec.appendChild(actRow);
  lsec.appendChild(el('div',{class:'plc-card-detail__booktime-slot'},[]));
  /* Destructive last, visually separated — never inline with the
     everyday Book/Escalate actions. */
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
  var del=el('button',{type:'button',class:'plc-btn plc-btn--danger',text:t('Archive card'),onclick:function(){ confirmDialog(t('Archive this card?'),function(){ api('/cards/'+c.id,{method:'DELETE',json:{expectedRevision:c.revision}}).then(function(){ announce(t('Card archived')); render(); showArchivedState(); }).catch(PLC.handleError); }); }});
  root.appendChild(el('section',{class:'plc-card-detail__section plc-card-detail__danger'},[
   el('p',{class:'plc-hint plc-card-detail__empty',text:t('Archiving removes this card from the board.')}),del
  ]));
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
  return api('/boards/'+boardId).then(function(d){ boardData.board=d.board; boardData.shares=d.shares; renderShares(); drawFilters(); });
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
 function reload(){ return api('/boards/'+boardId+'/labels').then(function(d){ labels=d.labels||[]; renderList(); var ae=document.activeElement; if(!ae||ae===document.body) title.focus(); }); }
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
 var nodes=[el('div',{class:'plc-field'},[el('label',{class:'plc-label','for':titleId,text:t('Board title')}),title,rename]),labelsBtn,archiveBtn];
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
   el('div',{class:'plc-field'},[el('label',{class:'plc-label','for':'plc-card-edit-est',text:t('Estimate')+' ('+t('Minutes')+')'}),estInput])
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
 var sel=el('select',{id:selId,class:'plc-select'}); projects.forEach(function(p){ sel.appendChild(el('option',{value:String(p.id),text:p.title})); }); var mins=el('input',{type:'number',id:minsId,class:'plc-input',min:'1'}); mins.value='30'; var date=el('input',{type:'date',id:dateId,class:'plc-input'}); date.value=new Date().toISOString().slice(0,10); var desc=el('input',{type:'text',id:descId,class:'plc-input'});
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
 card_archived:'Archived a card', card_assignees_changed:'Changed card assignees', card_created:'Created a card',
 card_labels_changed:'Changed card labels', card_moved:'Moved a card', card_updated:'Updated a card',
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
function activityLabel(verb){ return VERB_LABELS[verb]?t(VERB_LABELS[verb]):humanizeVerb(verb); }
function cardTitleById(id){ var hit=null; (boardData&&boardData.columns||[]).forEach(function(col){ (col.cards||[]).forEach(function(c){ if(c.id===id) hit=c.title; }); }); return hit; }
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
boardId=boardFromUrl();
var clearBtn=qs('#plc-clear-filters'); if(clearBtn) clearBtn.addEventListener('click',clearFilters);
var shareBtn=qs('#plc-share-btn'); if(shareBtn) shareBtn.addEventListener('click',openShareDialog);
var actionsBtn=qs('#plc-board-actions-btn'); if(actionsBtn) actionsBtn.addEventListener('click',openBoardActions);
var onMqChange=function(){ if(boardData) drawBoard(); };
if(mobileMq.addEventListener) mobileMq.addEventListener('change',onMqChange);
else if(mobileMq.addListener) mobileMq.addListener(onMqChange);
qs('#plc-add-column-btn').addEventListener('click',function(){ if(!boardId) return; promptText(t('Column title')).then(function(title){ if(title) return api('/boards/'+boardId+'/columns',{method:'POST',json:{title:title}}); }).then(render).catch(PLC.handleError); });
qs('#plc-teacher-dismiss').addEventListener('click',function(){ qs('#plc-teacher').hidden=true; api('/settings/personal',{method:'POST',json:{teacherDismissed:true}}).catch(function(){}); });
render();
})();
