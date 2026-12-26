(function(){'use strict'; if(!window.PLC) return; var t=PLC.t, el=PLC.el, api=PLC.api;
function $(id){ return document.getElementById(id); }

/* Legacy single-page anchors → section pages (allowlisted static map only;
   raw hash text never alters the path). Browser keeps the fragment across
   the /settings → /settings/{section} redirect, so this runs on the target. */
var LEGACY={'plc-access-form':'access','plc-import-form':'import','plc-orphans':'administration','plc-license-key':'license'};
if(location.hash && LEGACY[location.hash.slice(1)]){
  var slug=LEGACY[location.hash.slice(1)];
  var seg=location.pathname.split('/settings/')[1];
  var current=seg?seg.split('/')[0]:'';
  if(current!==slug) location.replace(PLC.appBase()+'/settings/'+slug+location.hash);
}

/* Order matters in the catch handlers below: PLC.handleError first (its
   shared field-error pass clears all marks, then looks inputs up by the
   raw server field name — which never matches our config-key fields),
   then markServerFieldError re-marks by control id. Reverse order loses
   the inline mark (proven live, AC-3.3 ghost leg).
   Server 422 fields are keyed by config keys (access_allowed_users, …);
   map them back to the visible controls so the error renders inline
   (aria-invalid + .plc-field-error) in addition to the toast (AC-3.3). */
function markServerFieldError(e){
  if(!e||!e.fields) return false;
  var map={
    access_allowed_users:'plc-allowed-users-input',
    allowedUsers:'plc-allowed-users-input',
    access_allowed_groups:'plc-allowed-groups-input',
    allowedGroups:'plc-allowed-groups-input',
    app_admin_users:'plc-app-admins-input',
    appAdminUsers:'plc-app-admins-input',
    app_admin_group:'plc-app-admin-group-input',
    appAdminGroup:'plc-app-admin-group-input',
    licenseKey:'plc-license-key'
  };
  var marked=false;
  Object.keys(e.fields).forEach(function(k){
    var id=map[k]; if(!id) return;
    var input=$(id); if(!input) return;
    var code=String(e.fields[k]);
    var msg=(code==='entry_not_found'||code==='group_not_found')
      ? t('That entry does not exist. Pick the person again.')
      : String(e.fields[k]);
    PLC.markFieldError(input,msg);
    marked=true;
  });
  return marked;
}

function searchUsers(term,signal){ return api('/users/search?q='+encodeURIComponent(term),{signal:signal}).then(function(d){ return (d.users||[]).map(function(u){ return {id:String(u.id),label:String(u.label||u.id)}; }); }); }
function searchGroups(term,signal){ return api('/groups/search?q='+encodeURIComponent(term),{signal:signal}).then(function(d){ return (d.groups||[]).map(function(u){ return {id:String(u.id),label:String(u.label||u.id)}; }); }); }
function toSelected(ids){ return (ids||[]).map(function(id){ return {id:String(id),label:String(id)}; }); }

/* Single-select combobox with visible states (searching / no matches /
   unavailable), AbortController + generation guard so a stale response
   can never repopulate a shorter query. Full WAI-ARIA listbox pattern. */
function initSinglePicker(input, results, searchFn, handlers){
  handlers=handlers||{};
  var generation=0, aborter=null, chosen=null, activeIndex=-1, items=[];
  function hide(){ results.innerHTML=''; results.hidden=true; input.setAttribute('aria-expanded','false'); activeIndex=-1; }
  function show(){ results.hidden=false; input.setAttribute('aria-expanded','true'); }
  function stateRow(text,disabled){ results.innerHTML=''; var li=el('li',{class:'plc-picker__empty',role:'option','aria-disabled':'true',tabindex:'-1',text:text}); results.appendChild(li); show(); }
  function render(list){
    items=list; results.innerHTML=''; activeIndex=-1;
    list.forEach(function(item,i){
      var li=el('li',{class:'plc-picker__result',role:'option',id:input.id+'-opt-'+i,'aria-selected':'false',tabindex:'-1','data-id':String(item.id),text:item.label});
      li.addEventListener('mousedown',function(ev){ ev.preventDefault(); pick(item); });
      results.appendChild(li);
    });
    show();
  }
  function pick(item){
    chosen=item; generation++;
    input.value=item.label; hide();
    if(handlers.onPick) handlers.onPick(item);
    input.focus();
  }
  function clearChosen(notify){
    if(chosen && notify!==false && handlers.onClear) handlers.onClear(chosen);
    chosen=null;
  }
  var doSearch=PLC.debounce(function(){
    var term=input.value.trim();
    if(term.length<1){ hide(); return; }
    if(chosen && term===chosen.label) return;
    clearChosen(true);
    var gen=++generation;
    if(aborter) aborter.abort();
    aborter=new AbortController();
    stateRow(t('Searching…'),true);
    searchFn(term,aborter.signal).then(function(list){
      if(gen!==generation) return; // stale response guard
      if(!list.length){ stateRow(t('No matches')+' — '+t('try a different search')); return; }
      render(list);
    }).catch(function(e){
      if(gen!==generation||(e&&e.name==='AbortError')) return;
      stateRow(t('Search unavailable — try again'));
    });
  },250);
  input.addEventListener('input',function(){
    if(chosen && input.value.trim()!==chosen.label) clearChosen(true);
    doSearch();
  });
  input.addEventListener('keydown',function(ev){
    var opts=Array.prototype.slice.call(results.querySelectorAll('[data-id]'));
    if(ev.key==='ArrowDown'&&opts.length){ ev.preventDefault(); activeIndex=Math.min(activeIndex+1,opts.length-1); markActive(opts); }
    else if(ev.key==='ArrowUp'&&opts.length){ ev.preventDefault(); activeIndex=Math.max(activeIndex-1,0); markActive(opts); }
    else if(ev.key==='Enter'){
      if(activeIndex>=0&&opts[activeIndex]){ ev.preventDefault(); var hit=items.filter(function(x){ return String(x.id)===opts[activeIndex].getAttribute('data-id'); })[0]; if(hit) pick(hit); }
      else if(opts.length===1){ ev.preventDefault(); pick(items[0]); }
      else if(opts.length>1){ ev.preventDefault(); activeIndex=0; markActive(opts); }
    }
    else if(ev.key==='Escape'){ hide(); }
  });
  function markActive(opts){
    opts.forEach(function(o,i){ o.setAttribute('aria-selected', i===activeIndex?'true':'false'); });
    if(opts[activeIndex]) input.setAttribute('aria-activedescendant',opts[activeIndex].id);
    else input.removeAttribute('aria-activedescendant');
  }
  document.addEventListener('click',function(ev){ if(ev.target!==input&&!results.contains(ev.target)) hide(); });
  return {
    getChosen:function(){ return chosen; },
    setChosen:function(item){ var prev=chosen; chosen=item?{id:String(item.id),label:String(item.label||item.id)}:null; generation++; if(chosen) input.value=chosen.label; else if(prev) input.value=''; if(handlers.onPick&&chosen) handlers.onPick(chosen); },
    clear:function(){ clearChosen(true); input.value=''; hide(); }
  };
}

/* Settings topic tabs (§3.12): ←/→/Home/End move focus between the tab
   links. Activation stays Enter/Space on the focused link (real URLs, no
   JS needed to navigate). */
var tabsRow=document.querySelector('.plc-settings-tabs__row');
if(tabsRow){
  /* On narrow screens the row scrolls sideways — reveal the active tab so
     "where am I" is visible without hunting. Row-local scroll only. */
  var activeTab=tabsRow.querySelector('.plc-settings-tab[aria-current="page"]');
  if(activeTab&&tabsRow.scrollWidth>tabsRow.clientWidth){
    var rr=tabsRow.getBoundingClientRect(), tr=activeTab.getBoundingClientRect();
    if(tr.right>rr.right||tr.left<rr.left){
      tabsRow.scrollLeft+=tr.left-rr.left-(rr.width-tr.width)/2;
    }
  }
  tabsRow.addEventListener('keydown',function(ev){
    var tabs=Array.prototype.slice.call(tabsRow.querySelectorAll('.plc-settings-tab'));
    var i=tabs.indexOf(document.activeElement); if(i<0) return;
    var next=null;
    if(ev.key==='ArrowRight') next=tabs[(i+1)%tabs.length];
    else if(ev.key==='ArrowLeft') next=tabs[(i-1+tabs.length)%tabs.length];
    else if(ev.key==='Home') next=tabs[0];
    else if(ev.key==='End') next=tabs[tabs.length-1];
    if(next){ ev.preventDefault(); next.focus(); }
  });
}

function refreshRestrictedWarning(pickers){
  var modeEl=document.querySelector('input[name="accessMode"]:checked');
  /* Progressive disclosure: the allow-list pickers only matter in
     Restricted mode. Hidden != cleared — picked entries stay selected and
     are still sent on save, so flipping Open→Restricted loses nothing. */
  var restricted=!!modeEl&&modeEl.value==='restricted';
  ['plc-allowed-users-field','plc-allowed-groups-field'].forEach(function(id){
    var f=$(id); if(f) f.hidden=!restricted;
  });
  var warn=$('plc-access-restricted-warning'); if(!warn||!modeEl) return;
  var empty=pickers && pickers.users.getSelected().length===0 && pickers.groups.getSelected().length===0;
  warn.hidden=!(modeEl.value==='restricted'&&empty);
}

/* ---------- Access page ---------- */
var accessForm=$('plc-access-form');
if(accessForm){
  var pickers={
    users:PLC.initPicker({input:$('plc-allowed-users-input'),results:$('plc-allowed-users-results'),chips:$('plc-allowed-users-chips'),search:searchUsers,emptyText:t('No matches'),errorText:t('Search unavailable — try again'),onChange:function(){ refreshRestrictedWarning(pickers); }}),
    groups:PLC.initPicker({input:$('plc-allowed-groups-input'),results:$('plc-allowed-groups-results'),chips:$('plc-allowed-groups-chips'),search:searchGroups,emptyText:t('No matches'),errorText:t('Search unavailable — try again'),onChange:function(){ refreshRestrictedWarning(pickers); }}),
    admins:PLC.initPicker({input:$('plc-app-admins-input'),results:$('plc-app-admins-results'),chips:$('plc-app-admins-chips'),search:searchUsers,emptyText:t('No matches'),errorText:t('Search unavailable — try again')})
  };
  var groupPicker=null;
  var groupInput=$('plc-app-admin-group-input');
  if(groupInput){
    groupPicker=initSinglePicker(groupInput,$('plc-app-admin-group-results'),searchGroups,{
      onPick:function(item){ var s=$('plc-app-admin-group-selected'); if(s){ s.textContent=t('Selected')+': '+item.label; s.hidden=false; } var c=$('plc-app-admin-group-clear'); if(c) c.hidden=false; },
      onClear:function(){ var s=$('plc-app-admin-group-selected'); if(s) s.hidden=true; var c=$('plc-app-admin-group-clear'); if(c) c.hidden=true; }
    });
    var clearBtn=$('plc-app-admin-group-clear');
    if(clearBtn) clearBtn.addEventListener('click',function(){ groupPicker.clear(); groupInput.focus(); });
  }
  document.querySelectorAll('input[name="accessMode"]').forEach(function(r){ r.addEventListener('change',function(){ refreshRestrictedWarning(pickers); }); });
  var saveBtn=$('plc-save-access'); var guard=saveBtn?PLC.busyGuard(saveBtn):null;
  accessForm.addEventListener('submit',function(ev){
    ev.preventDefault();
    if(guard&&!guard.tryStart()) return;
    var modeEl=document.querySelector('input[name="accessMode"]:checked');
    var payload={
      accessMode:modeEl?modeEl.value:'open',
      allowedUsers:pickers.users.getSelected().map(function(x){ return x.id; }),
      allowedGroups:pickers.groups.getSelected().map(function(x){ return x.id; }),
      appAdminUsers:pickers.admins.getSelected().map(function(x){ return x.id; }),
      appAdminGroup:groupPicker&&groupPicker.getChosen()?groupPicker.getChosen().id:'',
      guestPortalEnabled:$('plc-guest-enabled')?$('plc-guest-enabled').checked:false
    };
    api('/settings/access',{method:'POST',json:payload}).then(function(){
      PLC.toast(t('Saved')); refreshRestrictedWarning(pickers);
    }).catch(function(e){ PLC.handleError(e); markServerFieldError(e); }).then(function(){ if(guard) guard.end(); });
  });
  api('/settings/access').then(function(d){
    var setMode=function(v){ var r=document.querySelector('input[name="accessMode"][value="'+v+'"]'); if(r) r.checked=true; };
    setMode(d.accessMode||'open');
    pickers.users.setSelected(toSelected(d.allowedUsers));
    pickers.groups.setSelected(toSelected(d.allowedGroups));
    pickers.admins.setSelected(toSelected(d.appAdminUsers));
    if(groupPicker&&d.appAdminGroup) groupPicker.setChosen({id:d.appAdminGroup,label:d.appAdminGroup});
    if($('plc-guest-enabled')) $('plc-guest-enabled').checked=!!d.guestPortalEnabled;
    refreshRestrictedWarning(pickers);
  }).catch(function(e){ PLC.handleError(e); });
}

/* ---------- Boards defaults ---------- */
var boardsForm=$('plc-boards-form');
if(boardsForm){
  var bGuard=PLC.busyGuard($('plc-save-boards'));
  boardsForm.addEventListener('submit',function(ev){
    ev.preventDefault(); if(!bGuard.tryStart()) return;
    api('/settings/access',{method:'POST',json:{evidenceChainDefault:$('plc-chain-default').checked,attachmentMaxMb:parseInt($('plc-attach-mb').value,10)||25}}).then(function(){ PLC.toast(t('Saved')); }).catch(PLC.handleError).then(function(){ bGuard.end(); });
  });
  api('/settings/access').then(function(d){
    if($('plc-chain-default')) $('plc-chain-default').checked=!!d.evidenceChainDefault;
    if($('plc-attach-mb')) $('plc-attach-mb').value=d.attachmentMaxMb;
  }).catch(function(e){ PLC.handleError(e); });
}

/* ---------- License ---------- */
var licenseForm=$('plc-license-form');
if(licenseForm){
  var lGuard=PLC.busyGuard($('plc-save-license'));
  function renderLicense(d){
    var host=$('plc-license-state'); if(!host||!d.license) return;
    host.innerHTML='';
    var lic=d.license;
    host.appendChild(PLC.badge(lic.licensed?'success':'warn', lic.licensed?t('Licensed'):t('Not licensed')));
    if(!lic.licensed&&lic.error&&lic.error!=='no_key') host.appendChild(document.createTextNode(' ('+lic.error+')'));
    if(lic.licensed&&lic.validUntil) host.appendChild(document.createTextNode(' · '+t('Valid until')+' '+String(lic.validUntil).slice(0,10)));
  }
  licenseForm.addEventListener('submit',function(ev){
    ev.preventDefault(); if(!lGuard.tryStart()) return;
    var key=$('plc-license-key').value;
    var payload=key.trim()?{licenseKey:key}:{};
    api('/settings/access',{method:'POST',json:payload}).then(function(d){
      $('plc-license-key').value=''; renderLicense(d); PLC.toast(t('Saved'));
    }).catch(function(e){ PLC.handleError(e); markServerFieldError(e); }).then(function(){ lGuard.end(); });
  });
  api('/settings/access').then(renderLicense).catch(function(){
    var host=$('plc-license-state'); if(host) host.textContent=t('Couldn’t check license status — try reloading the page.');
    var inp=$('plc-license-key'); if(inp) inp.disabled=true;
  });
}

/* ---------- Import ---------- */
var impForm=$('plc-import-form');
if(impForm){
  var iGuard=PLC.busyGuard($('plc-import-submit'));
  function importError(msg){
    var box=$('plc-import-inline-error'); if(box){ box.textContent=msg; box.hidden=false; }
    var inp=$('plc-import-file'); if(inp) inp.setAttribute('aria-invalid','true');
  }
  impForm.addEventListener('submit',function(ev){
    ev.preventDefault(); if(!iGuard.tryStart()) return;
    var box=$('plc-import-inline-error'); if(box){ box.hidden=true; box.textContent=''; }
    var inp=$('plc-import-file'); if(inp) inp.removeAttribute('aria-invalid');
    var fd=new FormData(impForm);
    api('/settings/import/deck',{method:'POST',formData:fd}).then(function(d){
      var host=$('plc-import-result'); host.innerHTML='';
      var report=d.report||{};
      var title=t('Board imported');
      host.appendChild(el('h3',{class:'plc-import-result__title',text:title}));
      if(d.boardId){
        var link=el('a',{href:PLC.appBase()+'/boards/'+d.boardId,text:t('Open the imported board')});
        host.appendChild(el('p',{},[link]));
      }
      if(d.alreadyImported) host.appendChild(el('p',{text:t('This file was already imported — nothing was created twice.')}));
      var lines=[];
      function count(key,label){ var v=report[key]; if(Array.isArray(v)&&v.length) lines.push(label+': '+v.length); }
      count('unresolvedAssignees',t('Assignees that could not be resolved'));
      count('grantedShares',t('People given view access'));
      count('skipped',t('Skipped entries'));
      count('failed',t('Failed entries'));
      count('skippedReferences',t('Attachments not imported'));
      lines.forEach(function(line){ host.appendChild(el('p',{class:'plc-hint',text:line})); });
      (report.unresolvedAssignees||[]).forEach(function(u){ host.appendChild(el('p',{class:'plc-hint',text:t('Could not resolve')+': '+String(u)})); });
      (report.grantedShares||[]).forEach(function(g){ host.appendChild(el('p',{class:'plc-hint',text:t('Given view access')+': '+String(g)})); });
      (report.skippedReferences||[]).forEach(function(a){ host.appendChild(el('p',{class:'plc-hint',text:t('Attachment not imported')+': '+String(a)})); });
      PLC.toast(t('Import complete'));
    }).catch(function(e){
      var msg=(e&&e.fields&&e.fields.file)?t('That file isn’t a Deck export. Choose the JSON file you exported from Deck, then try again.'):((e&&e.message)||t('Import failed — please try again.'));
      importError(msg); PLC.handleError(e);
    }).then(function(){ iGuard.end(); });
  });
  var sampleBtn=$('plc-import-sample');
  if(sampleBtn) sampleBtn.addEventListener('click',function(){
    api('/settings/import/sample').then(function(d){
      var pre=el('pre',{class:'plc-import-sample__pre',tabindex:'0','aria-label':t('Sample Deck format'),text:JSON.stringify(d.format||d,null,2)});
      /* Read-only view: hideSubmit renders the single Close footer. */
      PLC.openDialog({title:t('Sample Deck format'),body:pre,hideSubmit:true,cancelLabel:t('Close')});
    }).catch(PLC.handleError);
  });
}

/* ---------- Administration: orphan boards ---------- */
var orphans=$('plc-orphans');
if(orphans){
  function loadOrphans(){
    api('/settings/orphan-boards').then(function(d){
      orphans.innerHTML='';
      var list=d.boards||[];
      if(!list.length){ orphans.appendChild(el('p',{class:'plc-hint',text:t('No orphaned boards.')})); return; }
      list.forEach(function(b){
        var row=el('div',{class:'plc-orphan-row'},[]);
        row.appendChild(el('span',{text:b.title+' ('+b.ownerUid+')'}));
        var input=el('input',{type:'text',id:'plc-orphan-owner-'+b.id,name:'newOwnerUid',role:'combobox','aria-expanded':'false','aria-controls':'plc-orphan-results-'+b.id,'aria-autocomplete':'list',autocomplete:'off','aria-label':t('New owner')});
        var results=el('ul',{id:'plc-orphan-results-'+b.id,class:'plc-picker__results',role:'listbox','aria-label':t('User search results'),hidden:'1'});
        var btn=el('button',{type:'button',class:'plc-btn plc-btn--secondary',text:t('Transfer')});
        btn.disabled=true;
        var picker=initSinglePicker(input,results,searchUsers,{
          onPick:function(){ btn.disabled=false; },
          onClear:function(){ btn.disabled=true; }
        });
        btn.addEventListener('click',function(){
          var chosen=picker.getChosen(); if(!chosen) return;
          btn.disabled=true;
          api('/settings/orphan-boards/'+b.id+'/transfer',{method:'POST',json:{newOwnerUid:chosen.id}}).then(function(){ PLC.toast(t('Board transferred')); loadOrphans(); }).catch(function(e){ btn.disabled=false; PLC.handleError(e); });
        });
        var label=el('label',{'for':'plc-orphan-owner-'+b.id,text:t('New owner')});
        row.appendChild(label); row.appendChild(input); row.appendChild(results); row.appendChild(btn);
        orphans.appendChild(row);
      });
    }).catch(function(e){
      orphans.innerHTML='';
      var box=el('div',{class:'plc-callout plc-callout--danger',role:'alert'},[el('p',{text:t('Could not load orphaned boards.')})]);
      var retry=el('button',{type:'button',class:'plc-btn plc-btn--secondary',text:t('Try again'),onclick:function(){ loadOrphans(); }});
      box.appendChild(retry); orphans.appendChild(box);
    });
  }
  loadOrphans();
}

/* ---------- Personal ---------- */
var personalForm=$('plc-personal-form');
if(personalForm){
  var pGuard=PLC.busyGuard($('plc-save-personal'));
  function renderTeacher(d){
    var host=$('plc-teacher-state'); if(!host) return;
    host.textContent=d.teacherDismissed?t('The board tip is hidden. Show it again any time.'):t('The board tip is shown on your boards.');
  }
  /* S6 (FM-SV-05): the catalog comes from the server (one whitelist);
     critical verbs render disabled with a hint. */
  function historyHidden(){
    var host=$('plc-history-verbs'); var out=[];
    if(host) Array.prototype.forEach.call(host.querySelectorAll('input[type=checkbox]'),function(cb){ if(cb.checked) out.push(cb.value); });
    return out;
  }
  function renderHistoryVerbs(d){
    var host=$('plc-history-verbs'); if(!host) return;
    host.innerHTML='';
    var hidden=d.historyVerbsHidden||[];
    (d.historyVerbCatalog||[]).forEach(function(entry){
      var id='plc-history-verb-'+entry.verb;
      var cb=el('input',{type:'checkbox',id:id,value:entry.verb});
      cb.checked=entry.hideable&&hidden.indexOf(entry.verb)>=0;
      if(!entry.hideable) cb.disabled=true;
      var row=el('div',{class:'plc-form-row'},[el('label',{class:'plc-switch-label','for':id},[cb,document.createTextNode(' '+entry.label)])]);
      if(!entry.hideable) row.appendChild(el('p',{class:'plc-hint',text:t('This entry cannot be hidden.')}));
      host.appendChild(row);
    });
  }
  personalForm.addEventListener('submit',function(ev){
    ev.preventDefault(); if(!pGuard.tryStart()) return;
    api('/settings/personal',{method:'POST',json:{notifOptout:$('plc-notif-optout').checked,shortcutsEnabled:$('plc-shortcuts-enabled').checked,historyVerbsHidden:historyHidden()}}).then(function(d){ PLC.toast(t('Saved')); renderTeacher(d); renderHistoryVerbs(d); }).catch(PLC.handleError).then(function(){ pGuard.end(); });
  });
  var showBtn=$('plc-teacher-show');
  if(showBtn) showBtn.addEventListener('click',function(){
    showBtn.disabled=true;
    api('/settings/personal',{method:'POST',json:{teacherDismissed:false}}).then(function(d){ PLC.toast(t('Saved')); renderTeacher(d); }).catch(PLC.handleError).then(function(){ showBtn.disabled=false; });
  });
  var showAll=$('plc-history-verbs-show-all');
  if(showAll) showAll.addEventListener('click',function(){
    showAll.disabled=true;
    api('/settings/personal',{method:'POST',json:{historyVerbsHidden:[]}}).then(function(d){ renderHistoryVerbs(d); PLC.toast(t('Saved')); }).catch(PLC.handleError).then(function(){ showAll.disabled=false; });
  });
  api('/settings/personal').then(function(d){
    if($('plc-notif-optout')) $('plc-notif-optout').checked=!!d.notifOptout;
    if($('plc-shortcuts-enabled')) $('plc-shortcuts-enabled').checked=d.shortcutsEnabled!==false;
    renderHistoryVerbs(d);
    renderTeacher(d);
  }).catch(function(e){ PLC.handleError(e); });
}
})();
