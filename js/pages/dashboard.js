(function(){'use strict'; if(!window.PLC) return; var t=PLC.t, el=PLC.el;
function $(id){ return document.getElementById(id); }
function boardUrl(id){ return PLC.appBase()+'/boards/'+id; }
var currentFilter='all';
var allBoards=[];

function openNewBoard(){
  var titleInput=el('input',{type:'text',name:'title',id:'plc-new-board-title',class:'plc-input',required:'1',autocomplete:'off','aria-label':t('Board title')});
  /* No colour field: board colorKey is stored/serialized by the API but
     rendered nowhere (tile/nav/header), so a free-text "colour key" here
     was dead friction. API contract stays — the field just sends title. */
  var body=el('div',{class:'plc-form'},[
    el('div',{class:'plc-field'},[
      el('label',{class:'plc-label','for':'plc-new-board-title',text:t('Board title')}),
      titleInput
    ])
  ]);
  PLC.openDialog({
    title:t('New board'),
    body:body,
    submitLabel:t('Create'),
    onSubmit:function(fd){
      var title=String(fd.get('title')||'').trim();
      if(!title) return false;
      var payload={title:title};
      return PLC.api('/boards',{method:'POST',json:payload}).then(function(d){
        var id=d.board&&d.board.id;
        if(id) location.href=boardUrl(id);
      });
    }
  });
}

function openFromTemplate(){
  PLC.api('/templates').then(function(d){
    var boardTpls=(d.templates||[]).filter(function(x){ return x.kind==='board'; });
    var host=el('div',{class:'plc-form'},[]);
    if(!boardTpls.length){
      host.appendChild(el('p',{class:'plc-hint',text:t('No board templates yet. Save a board as a template first.')}));
    } else {
      var selId='plc-board-template-select';
      var sel=el('select',{id:selId,class:'plc-select'});
      boardTpls.forEach(function(x){ sel.appendChild(el('option',{value:String(x.id),text:x.name})); });
      var apply=el('button',{type:'button',class:'plc-btn plc-btn--primary',text:t('Create board')});
      apply.addEventListener('click',function(){
        apply.disabled=true;
        PLC.api('/templates/'+sel.value+'/apply-board',{method:'POST'}).then(function(r){
          if(r&&r.board&&r.board.id) location.href=boardUrl(r.board.id);
        }).catch(function(e){ apply.disabled=false; PLC.handleError(e); });
      });
      host.appendChild(el('div',{class:'plc-field'},[el('label',{class:'plc-label','for':selId,text:t('Board template')}),sel]));
      host.appendChild(apply);
    }
    PLC.openDialog({title:t('New from template'),body:host,hideSubmit:true,cancelLabel:t('Close')});
  }).catch(PLC.handleError);
}

function filteredBoards(){
  if(currentFilter==='owned') return allBoards.filter(function(b){ return b.role==='owner'; });
  if(currentFilter==='shared') return allBoards.filter(function(b){ return b.role && b.role!=='owner'; });
  return allBoards;
}

function renderPills(){
  var host=$('plc-board-pills'); if(!host) return;
  host.innerHTML='';
  [
    {id:'all',label:t('All')},
    {id:'owned',label:t('Owned by me')},
    {id:'shared',label:t('Shared with me')}
  ].forEach(function(p){
    var active=currentFilter===p.id;
    var btn=el('button',{type:'button',class:'plc-filter',id:'plc-board-pill-'+p.id,text:p.label});
    btn.setAttribute('role','radio');
    btn.setAttribute('aria-checked',active?'true':'false');
    /* WAI-ARIA radio group: one tab stop, arrows move selection. */
    btn.tabIndex=active?0:-1;
    // role=radio inside the radiogroup host: aria-pressed/aria-current are
    // not allowed on radio (axe aria-allowed-attr, AC-7.3) — aria-checked
    // is the single source of truth for the active pill.
    btn.addEventListener('click',function(){ setFilter(p.id); });
    host.appendChild(btn);
  });
}

function setFilter(f){
  currentFilter=f;
  var url=new URL(location.href);
  if(f==='all') url.searchParams.delete('filter'); else url.searchParams.set('filter',f);
  history.replaceState(null,'',url.pathname+url.search+url.hash);
  renderPills();
  renderBoards();
}

function renderBoards(){
  var grid=$('plc-board-grid'); if(!grid) return;
  grid.innerHTML='';
  var list=filteredBoards();
  list.forEach(function(b){
    var inner=el('span',{class:'plc-board-tile__body'},[
      el('span',{class:'plc-board-tile__title',text:b.title||''})
    ]);
    var meta=[];
    if(b.role){
      var roleLabels={owner:t('Owner'),manager:t('Manager'),editor:t('Editor'),viewer:t('Viewer')};
      if(roleLabels[b.role]) meta.push(PLC.badge(b.role==='owner'?'info':'neutral',roleLabels[b.role]));
    }
    if(b.updatedAt) inner.appendChild(el('span',{class:'plc-board-tile__meta',text:t('Updated')+' '+PLC.fmtDate(b.updatedAt)}));
    if(b.archived) meta.push(PLC.badge('neutral',t('archived')));
    if(meta.length) inner.appendChild(el('span',{class:'plc-board-tile__badges'},meta));
    /* No aria-label: it overrode the richer visible text (title + updated +
       role badge) and violated WCAG 2.5.3 (label in name). Content names it. */
    var tile=el('a',{class:'plc-board-tile',href:boardUrl(b.id)},[inner]);
    grid.appendChild(tile);
  });
  var emptyMsg=$('plc-boards-empty-filter');
  if(emptyMsg) emptyMsg.hidden=list.length!==0;
  /* Both forms are complete catalog strings: no '(s)' suffix hacking, and
     translators see the singular as its own msgid. */
  var boardsCount=function(n){ return n===1?t('One board'):t('%s boards',[n]); };
  var countText=boardsCount(list.length);
  var c1=$('plc-boards-count'); if(c1) c1.textContent=boardsCount(allBoards.length);
  var c2=$('plc-board-filter-count'); if(c2) c2.textContent=countText;
}

function sortAttention(cards){
  var now=Date.now(), soon=now+7*86400000;
  function eff(c){ return c.dueAt?Date.parse(c.dueAt):null; }
  function bucket(c){
    var d=eff(c); if(d===null||isNaN(d)) return 3;
    if(d<now) return 0;
    if(d<=soon) return 1;
    return 2;
  }
  return cards.slice().sort(function(a,b){
    var ba=bucket(a), bb=bucket(b);
    if(ba!==bb) return ba-bb;
    var da=eff(a), db=eff(b);
    if(da!==null&&db!==null&&da!==db) return da-db;
    if((da===null)!==(db===null)) return da===null?1:-1;
    return String(a.title||'').localeCompare(String(b.title||''));
  });
}

function renderAttention(cards, boardTitles){
  var list=$('plc-attention-list'); if(!list) return;
  list.innerHTML='';
  var sorted=sortAttention(cards||[]);
  var shown=sorted.slice(0,5);
  var now=Date.now(), soon=now+7*86400000;
  shown.forEach(function(c){
    var d=c.dueAt?Date.parse(c.dueAt):null;
    var parts=[el('a',{class:'plc-attention-link',href:boardUrl(c.boardId)+'#card-'+c.id,text:c.title||''})];
    var bt=boardTitles[String(c.boardId)];
    if(bt) parts.push(el('span',{class:'plc-attention-board',text:bt}));
    if(c.dueAt){
      parts.push(el('span',{class:'plc-attention-due',text:PLC.fmtDate(c.dueAt)}));
      if(!isNaN(d)&&d<now) parts.push(PLC.badge('danger',t('Overdue')));
      else if(!isNaN(d)&&d<=soon) parts.push(PLC.badge('warn',t('Due')+' '+PLC.fmtDate(c.dueAt)));
    } else {
      parts.push(el('span',{class:'plc-attention-due',text:t('No due date')}));
    }
    list.appendChild(el('li',{class:'plc-attention-item'},parts));
  });
  var emptyEl=$('plc-attention-empty');
  if(emptyEl) emptyEl.hidden=sorted.length!==0;
  var moreEl=$('plc-attention-more');
  if(moreEl){
    if(sorted.length>5){
      moreEl.textContent=t('…and %s more',[sorted.length-5]);
      moreEl.hidden=false;
    } else moreEl.hidden=true;
  }
  var footerEl=$('plc-attention-footer');
  if(footerEl) footerEl.hidden=sorted.length===0;
  var openEl=$('plc-attention-open-overview');
  if(openEl) openEl.setAttribute('href',PLC.appBase()+'/overview');
}

function renderError(e){
  var loading=$('plc-dashboard-loading'); if(loading) loading.hidden=true;
  var host=$('plc-dashboard-error'); if(!host) return;
  host.innerHTML='';
  var msg=(e&&e.message)?String(e.message):t('Something went wrong.');
  var box=el('div',{class:'plc-callout plc-callout--danger',role:'alert',tabindex:'-1'},[
    el('p',{class:'plc-callout__title',text:t('Could not load your dashboard')}),
    el('p',{text:msg})
  ]);
  var retry=el('button',{type:'button',class:'plc-btn plc-btn--secondary',text:t('Try again'),onclick:function(){ load(); }});
  box.appendChild(retry);
  host.appendChild(box);
  host.hidden=false;
  try{ box.focus({preventScroll:true}); }catch(err){ box.focus(); }
}

function render(data){
  var loading=$('plc-dashboard-loading'); if(loading) loading.hidden=true;
  var err=$('plc-dashboard-error'); if(err){ err.hidden=true; err.innerHTML=''; }
  var boards=Array.isArray(data.boards)?data.boards:[];
  var mycards=Array.isArray(data.mycards)?data.mycards:[];
  allBoards=boards;

  var statsHost=$('plc-dashboard-stats');
  if(statsHost){
    statsHost.innerHTML='';
    var anchors=['#plc-boards',PLC.appBase()+'/overview','#plc-my-cards'];
    (Array.isArray(data.stats)?data.stats:[]).forEach(function(s,i){
      if(!s||s.label===undefined||s.label===null) return;
      var tile=el('a',{class:'plc-stat-tile',href:anchors[i]||'#plc-boards'},[
        el('span',{class:'plc-stat-tile__label',text:String(s.label)}),
        el('span',{class:'plc-stat-tile__value',text:String(s.value===undefined||s.value===null?'':s.value)})
      ]);
      statsHost.appendChild(tile);
    });
  }

  var isEmpty=boards.length===0&&mycards.length===0;
  var emptyEl=$('plc-dashboard-empty');
  if(emptyEl) emptyEl.hidden=!isEmpty;

  var boardsSec=$('plc-boards'), mySec=$('plc-my-cards');
  if(isEmpty){
    if(statsHost) statsHost.hidden=true;
    if(boardsSec) boardsSec.hidden=true;
    if(mySec) mySec.hidden=true;
    return;
  }
  if(statsHost) statsHost.hidden=false;
  if(mySec) mySec.hidden=false;
  if(boardsSec) boardsSec.hidden=false;

  var titles={};
  boards.forEach(function(b){ if(b&&b.id!==undefined) titles[String(b.id)]=String(b.title||''); });
  renderAttention(mycards,titles);

  var q=new URLSearchParams(location.search).get('filter');
  currentFilter=(q==='owned'||q==='shared')?q:'all';
  renderPills();
  renderBoards();

  if(location.hash==='#plc-my-cards'&&mySec) mySec.scrollIntoView();
  else if(location.hash==='#plc-boards'&&boardsSec) boardsSec.scrollIntoView();
}

var inflight=null;
function load(){
  var loading=$('plc-dashboard-loading'); if(loading) loading.hidden=false;
  var err=$('plc-dashboard-error'); if(err){ err.hidden=true; err.innerHTML=''; }
  var aborter=(typeof AbortController!=='undefined')?new AbortController():null;
  var timedOut=false;
  var timer=window.setTimeout(function(){ timedOut=true; if(aborter) aborter.abort(); },8000);
  var opts=aborter?{signal:aborter.signal}:{};
  inflight=PLC.api('/dashboard',opts).then(function(data){
    window.clearTimeout(timer);
    render(data||{});
  }).catch(function(e){
    window.clearTimeout(timer);
    if(timedOut){
      var te=new Error(t('Loading took too long. Please try again.'));
      renderError(te);
    } else {
      renderError(e);
    }
  });
  return inflight;
}

var nb=$('plc-new-board-btn'); if(nb) nb.addEventListener('click',openNewBoard);
var nft=$('plc-new-from-template-btn'); if(nft) nft.addEventListener('click',openFromTemplate);
var cf=$('plc-create-first-board'); if(cf) cf.addEventListener('click',openNewBoard);
/* Radio-group keyboard contract: arrows move selection, Home/End jump. */
var boardPills=$('plc-board-pills');
if(boardPills) boardPills.addEventListener('keydown',function(ev){
  var radios=Array.prototype.slice.call(boardPills.querySelectorAll('[role="radio"]'));
  var i=radios.indexOf(document.activeElement);
  if(i<0) return;
  var next=null;
  if(ev.key==='ArrowRight'||ev.key==='ArrowDown') next=radios[(i+1)%radios.length];
  else if(ev.key==='ArrowLeft'||ev.key==='ArrowUp') next=radios[(i-1+radios.length)%radios.length];
  else if(ev.key==='Home') next=radios[0];
  else if(ev.key==='End') next=radios[radios.length-1];
  if(!next) return;
  ev.preventDefault();
  next.click();
  var again=$('plc-board-pill-'+currentFilter);
  if(again) again.focus();
});

load();
})();
