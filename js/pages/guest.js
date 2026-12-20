(function(){'use strict'; function el(tag,attrs,children){ var n=document.createElement(tag); Object.keys(attrs||{}).forEach(function(k){ if(k==='text') n.textContent=attrs[k]; else if(k==='class') n.className=attrs[k]; else n.setAttribute(k,attrs[k]); }); (children||[]).forEach(function(c){ n.appendChild(typeof c==='string'?document.createTextNode(c):c); }); return n; }
function api(p,opts){ opts=opts||{}; var h={'Accept':'application/json'}; if(opts.json){h['Content-Type']='application/json';} var tok=sessionStorage.getItem('plc_guest_plain')||''; if(tok) h['X-PlanCheck-Guest']=tok; return fetch((window.OC&&OC.generateUrl?OC.generateUrl('/apps/plancheck'):'/index.php/apps/plancheck')+p,{method:opts.method||'GET',headers:h,body:opts.json?JSON.stringify(opts.json):undefined,credentials:'same-origin'}).then(function(r){ return r.json().then(function(b){ if(!r.ok||b.success===false) throw new Error((b.error&&b.error.code)||'error'); return b.data||b; }); }); }
/* Every user-facing string is rendered by PHP into data-l-* attributes on
   the board root (this page is standalone and loads no l10n bundle). Read
   them ONCE here: load() clears the root and would lose the attributes. */
var root=document.getElementById('plc-guest-board'), labels={};
if(root){ Object.keys(root.dataset||{}).forEach(function(k){ if(k.indexOf('l')===0) labels[k]=root.dataset[k]; }); }
function L(key,fallback){ var k='l'+key.charAt(0).toUpperCase()+key.slice(1); return labels[k]||fallback; }
var form=document.getElementById('plc-guest-exchange');
function load(){ api('/guest/api/board').then(function(d){
 var titles={};
 (d.columns||[]).forEach(function(col){ col.cards.forEach(function(c){ titles[c.id]=c.title; }); });
 root.innerHTML=''; root.appendChild(el('h2',{text:d.board.title}));
 (d.columns||[]).forEach(function(col){
  root.appendChild(el('h3',{text:col.title}));
  col.cards.forEach(function(c){
   var node=el('article',{class:'plc-card'},[el('h4',{text:c.title})]);
   (c.comments||[]).forEach(function(cm){ node.appendChild(el('p',{text:cm.authorUid+': '+cm.body})); });
   var ta=el('textarea',{'aria-label':L('comment','Comment'),class:'plc-textarea'});
   var btn=el('button',{type:'button',class:'plc-btn plc-btn--secondary',text:L('comment','Comment')});
   btn.addEventListener('click',function(){ api('/guest/api/cards/'+c.id+'/comments',{method:'POST',json:{body:ta.value}}).then(load).catch(function(e){ root.appendChild(el('p',{text:String(e)})); }); });
   node.appendChild(ta); node.appendChild(btn); root.appendChild(node);
  });
 });
 /* §12 guest activity subset: moves/done toggles only (server-filtered). */
 root.appendChild(el('h3',{text:L('activity','Activity')}));
 var acts=d.activity||[];
 if(!acts.length){ root.appendChild(el('p',{class:'plc-hint',text:L('noactivity','No activity yet.')})); }
 else {
  var ol=el('ol',{class:'plc-activity-list'});
  acts.forEach(function(a){
   var label=a.verb==='card_moved'?L('moved','Card moved'):(a.verb==='checkitem_done'?L('checkdone','Checklist item completed'):L('checkreopen','Checklist item reopened'));
   var ct=titles[a.cardId]||'';
   ol.appendChild(el('li',{text:label+(ct?': '+ct:'')+' \u00b7 '+String(a.createdAt||'').slice(0,16)}));
  });
  root.appendChild(ol);
 }
}).catch(function(){ /* need token */ }); }
if(form) form.addEventListener('submit',function(ev){ ev.preventDefault(); var tok=document.getElementById('plc-guest-token').value; sessionStorage.setItem('plc_guest_plain',tok); api('/guest/exchange',{method:'POST',json:{token:tok}}).then(load).catch(function(){ document.getElementById('plc-guest-board').textContent=L('notfound','Not found.'); }); });
load();
})();
