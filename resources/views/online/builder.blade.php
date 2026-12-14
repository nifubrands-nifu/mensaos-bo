@extends('layouts.app')
@section('title', 'Website builder')
@push('head')
<style>
.bld{display:grid;grid-template-columns:230px minmax(300px,380px) 1fr;gap:14px;align-items:start}
@media(max-width:1100px){.bld{grid-template-columns:1fr}}
.bld .col{background:var(--panel);border:1px solid var(--line);border-radius:11px;padding:12px}
.bld h3{font-size:13px;text-transform:uppercase;letter-spacing:.05em;color:var(--muted);margin:4px 0 8px}
.pg{display:flex;gap:6px;align-items:center;padding:7px 9px;border:1px solid var(--line);border-radius:8px;margin-bottom:6px;cursor:pointer;background:#fff}.pg.on{border-color:var(--accent);background:#eef4fb;font-weight:700}.pg span{flex:1;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
.pal{display:grid;grid-template-columns:1fr 1fr;gap:6px}.pal button{text-align:left;padding:7px 8px;border:1px solid var(--line);border-radius:8px;background:#fff;cursor:pointer;font-size:13px;font-weight:600}.pal button:hover{border-color:var(--accent)}.pal small{display:block;font-weight:400;color:var(--muted);font-size:11px;line-height:1.25}
.blk{border:1px solid var(--line);border-radius:9px;margin-bottom:8px;background:#fff}.blk.sel{border-color:var(--accent);box-shadow:0 0 0 2px #072d5922}.blk.over{border-top:3px solid var(--accent)}
.bh{display:flex;gap:6px;align-items:center;padding:7px 8px;cursor:pointer}.bh .grip{cursor:grab;color:var(--muted);padding:0 4px;user-select:none}.bh .nm{flex:1;min-width:0}.bh .nm b{display:block;font-size:13px}.bh .nm i{display:block;font-style:normal;font-size:12px;color:var(--muted);overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
.bh button,.tb button{border:1px solid var(--line);background:#fff;border-radius:6px;padding:2px 7px;cursor:pointer;font-size:13px}.bh button:disabled{opacity:.35;cursor:default}
.bb{padding:4px 10px 12px;border-top:1px solid var(--line)}.bb label{margin:9px 0 3px}.bb textarea{min-height:84px}
.it{border:1px dashed var(--line);border-radius:8px;padding:8px;margin:6px 0}.it .x{float:right}
.thumb{width:54px;height:40px;object-fit:cover;border-radius:6px;border:1px solid var(--line);vertical-align:middle;margin-left:6px}
.tb{display:flex;gap:8px;flex-wrap:wrap;align-items:center;margin-bottom:12px}.tb .st{color:var(--muted);font-size:13px}
.frm{width:100%;border:1px solid var(--line);border-radius:10px;background:#fff;height:calc(100vh - 210px);min-height:520px}.frmw{margin:0 auto;transition:max-width .2s}
.tpls{display:grid;grid-template-columns:repeat(auto-fill,minmax(168px,1fr));gap:10px}.tp{border:2px solid var(--line);border-radius:10px;overflow:hidden;cursor:pointer;background:#fff;text-align:left;padding:0}.tp.on{border-color:var(--accent)}
.tp .sw{height:62px;display:flex;align-items:flex-end;padding:6px 8px;font:700 13px/1 Georgia,serif}.tp .sw i{display:inline-block;width:14px;height:14px;border-radius:50%;margin-left:auto}.tp .t{padding:8px}.tp .t b{display:block;font-size:13px}.tp .t small{color:var(--muted);font-size:11.5px;line-height:1.3;display:block}
dialog{border:0;border-radius:12px;max-width:860px;width:calc(100% - 24px);padding:18px;box-shadow:0 20px 60px #0006}dialog::backdrop{background:#0a1a3a88}
</style>
@endpush
@section('content')
<h1>Website builder</h1>
<p class="sub"><a href="{{ route('online.edit', [$w, 'tab' => 'site']) }}">← {{ $w->name }}</a> · <a href="{{ route('online.edit', [$w, 'tab' => 'design']) }}">Logo, cover and gallery pictures</a>@if($data['live']) · <a href="{{ $data['urls']['site'] }}" target="_blank" rel="noopener">View the live website</a>@endif</p>
@if(! $data['live'])<p class="muted">The website is not live yet: switch on <b>Website pages</b> and tick <b>Website is on</b>, then it appears at its address. You can build it first.</p>@endif
<div class="tb">
<button type="button" id="tplBtn" class="btn">Template: <b id="tplName"></b> · change</button>
<span style="flex:1"></span>
<span class="st" id="st"></span>
@if($data['canEdit'])<button type="button" class="btn primary" id="saveBtn">Save</button>@else<span class="muted">You can look but not save.</span>@endif
</div>
<div class="bld">
<div class="col"><h3>Pages</h3><div id="pages"></div>
@if($data['canEdit'])<button type="button" class="btn sm" id="addPage">+ Add a page</button>@endif
<div id="pageForm" style="display:none"><label>Page name</label><input type="text" id="pgTitle" maxlength="60"><label class="check"><input type="checkbox" id="pgNav"> Show in the top menu</label><label>Address of the page</label><input type="text" id="pgSlug" maxlength="40"><p class="muted" style="font-size:12px;margin:4px 0">Lower-case letters, digits and hyphens.</p><button type="button" class="btn sm" id="pgDel">Delete this page</button></div>
@if($data['canEdit'])<h3 style="margin-top:16px">Add a block</h3><div class="pal" id="pal"></div>@endif</div>
<div class="col"><h3 id="blkHead">Blocks</h3><div id="blocks"></div></div>
<div class="col"><div class="tb"><button type="button" class="btn sm" id="dsk">Desktop</button><button type="button" class="btn sm" id="mob">Phone</button><span class="st">Click a part of the preview to edit it. The preview is not saved until you press Save.</span></div><div class="frmw" id="frmw"><iframe class="frm" id="frm" sandbox="allow-scripts" title="Website preview"></iframe></div></div>
</div>
<dialog id="tpl"><h2 style="margin:0 0 4px">Choose a template</h2><p class="muted" style="margin:0 0 12px">A template sets the look: colours, fonts and the way the top of the page is laid out. Your words and pictures stay.</p><div class="tpls" id="tpls"></div>
<label class="check" style="margin-top:14px"><input type="checkbox" id="tplReset"> Also replace my home page blocks with this template's starter layout</label>
<p style="margin-top:14px;text-align:right"><button type="button" class="btn" id="tplClose">Cancel</button> <button type="button" class="btn primary" id="tplOk">Use this template</button></p></dialog>
<script type="application/json" id="bd">{!! json_encode($data, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE) !!}</script>
@endsection
@push('scripts')
<script>
(function(){
const D=JSON.parse(document.getElementById('bd').textContent),CSRF=@json(csrf_token());
const S={tpl:D.tpl,home:D.home,pages:D.pages,cur:'home',sel:null,dirty:false,pickTpl:D.tpl};
const $=id=>document.getElementById(id);
const el=(t,a,...k)=>{const e=document.createElement(t);for(const x in a||{}){if(x==='class')e.className=a[x];else if(x.startsWith('on'))e.addEventListener(x.slice(2),a[x]);else if(a[x]!==null&&a[x]!==undefined)e.setAttribute(x,a[x]);}k.flat().forEach(c=>{if(c!=null)e.append(c.nodeType?c:document.createTextNode(c));});return e;};
const uid=()=>Math.random().toString(36).slice(2,10).replace(/[^a-z0-9]/g,'a').padEnd(8,'a');
const blocks=()=>S.cur==='home'?S.home:(S.pages.find(p=>p.slug===S.cur)||{blocks:[]}).blocks;
const CAN=D.canEdit;
function setSt(t){$('st').textContent=t}
function touch(){S.dirty=true;setSt('Unsaved changes');preview()}
function summary(b){const d=D.defs[b.type];const v=b.heading||b.title||b.label||b.body||b.sub||(b.items&&b.items[0]&&(b.items[0].title||b.items[0].q||b.items[0].quote))||'';return String(v).slice(0,70)||d.hint}
function imgSel(f,b){
  const s=el('select',{onchange:e=>{b[f.k]=e.target.value;th.src=url(b[f.k]);th.style.display=b[f.k]?'':'none';touch()}});
  s.append(el('option',{value:''},f.none||'None'));
  D.images.forEach(i=>s.append(el('option',{value:i.sha,selected:b[f.k]===i.sha?'':null},(i.caption||i.role)+' ('+i.role+')')));
  const url=sha=>(D.images.find(i=>i.sha===sha)||{}).url||'';
  const th=el('img',{class:'thumb',src:url(b[f.k]),alt:''});th.style.display=b[f.k]?'':'none';
  if(!CAN)s.disabled=true;
  return el('div',{},s,th, D.images.length?null:el('p',{class:'muted',style:'font-size:12px'},'No pictures yet. Add them under the Design tab.'));
}
function field(f,b){
  const lab=el('label',{},f.l);
  if(f.t==='text'){return [lab,el('input',{type:'text',maxlength:f.max,value:b[f.k]||'',disabled:CAN?null:'',oninput:e=>{b[f.k]=e.target.value;touch()}})]}
  if(f.t==='area'){const a=el('textarea',{maxlength:f.max,disabled:CAN?null:'',oninput:e=>{b[f.k]=e.target.value;touch()}});a.value=b[f.k]||'';return [lab,a]}
  if(f.t==='select'){const s=el('select',{disabled:CAN?null:'',onchange:e=>{b[f.k]=e.target.value;touch()}});f.o.forEach(o=>s.append(el('option',{value:o[0],selected:String(b[f.k])===String(o[0])?'':null},o[1])));return [lab,s]}
  if(f.t==='image'){return [lab,imgSel(f,b)]}
  if(f.t==='items'){
    b[f.k]=b[f.k]||[];const wrap=el('div');
    const draw=()=>{wrap.replaceChildren();b[f.k].forEach((r,i)=>{const it=el('div',{class:'it'});
      if(CAN)it.append(el('button',{type:'button',class:'x',onclick:()=>{b[f.k].splice(i,1);draw();touch()}},'✕'));
      f.row.forEach(c=>{it.append(el('label',{},c.l));const ar=c.max>100;const inp=el(ar?'textarea':'input',ar?{maxlength:c.max,disabled:CAN?null:'',oninput:e=>{r[c.k]=e.target.value;touch()}}:{type:'text',maxlength:c.max,value:r[c.k]||'',disabled:CAN?null:'',oninput:e=>{r[c.k]=e.target.value;touch()}});if(ar)inp.value=r[c.k]||'';it.append(inp)});
      wrap.append(it)});
      if(CAN&&b[f.k].length<f.n)wrap.append(el('button',{type:'button',class:'btn sm',onclick:()=>{const r={};f.row.forEach(c=>r[c.k]='');b[f.k].push(r);draw();touch()}},'+ Add'));};
    draw();return [lab,wrap];
  }
  return [];
}
function renderBlocks(){
  const list=blocks(),box=$('blocks');box.replaceChildren();
  $('blkHead').textContent=S.cur==='home'?'Home page blocks':'Blocks of this page';
  if(!list.length)box.append(el('p',{class:'muted'},'No blocks yet. Add one from the list on the left.'));
  list.forEach((b,i)=>{
    const d=D.defs[b.type];if(!d)return;
    const card=el('div',{class:'blk'+(S.sel===b.id?' sel':''),'data-id':b.id});
    const move=(n)=>{const j=i+n;if(j<0||j>=list.length)return;[list[i],list[j]]=[list[j],list[i]];renderBlocks();touch()};
    const head=el('div',{class:'bh',onclick:e=>{if(e.target.closest('button'))return;S.sel=S.sel===b.id?null:b.id;renderBlocks()}},
      CAN?el('span',{class:'grip',title:'Drag to move',draggable:'true',ondragstart:e=>{e.dataTransfer.setData('text/plain',b.id);e.dataTransfer.effectAllowed='move'}},'⠿'):null,
      el('span',{class:'nm'},el('b',{},d.label),el('i',{},summary(b))),
      CAN?[el('button',{type:'button',title:'Move up',disabled:i===0?'':null,onclick:()=>move(-1)},'▲'),el('button',{type:'button',title:'Move down',disabled:i===list.length-1?'':null,onclick:()=>move(1)},'▼'),
        el('button',{type:'button',title:'Duplicate',onclick:()=>{if(list.length>=D.max.blocks)return alert('A page can have up to '+D.max.blocks+' blocks.');const c=JSON.parse(JSON.stringify(b));c.id=uid();list.splice(i+1,0,c);S.sel=c.id;renderBlocks();touch()}},'⧉'),
        el('button',{type:'button',title:'Delete',onclick:()=>{if(!confirm('Delete this block?'))return;list.splice(i,1);S.sel=null;renderBlocks();touch()}},'🗑')]:null);
    card.append(head);
    if(CAN){card.addEventListener('dragover',e=>{e.preventDefault();card.classList.add('over')});card.addEventListener('dragleave',()=>card.classList.remove('over'));
      card.addEventListener('drop',e=>{e.preventDefault();card.classList.remove('over');const id=e.dataTransfer.getData('text/plain'),from=list.findIndex(x=>x.id===id);if(from<0||id===b.id)return;const [m]=list.splice(from,1);list.splice(list.findIndex(x=>x.id===b.id),0,m);renderBlocks();touch()})}
    if(S.sel===b.id){const body=el('div',{class:'bb'});d.fields.forEach(f=>body.append(field(f,b)));
      body.append(el('label',{},'Background'));const s=el('select',{disabled:CAN?null:'',onchange:e=>{b.bg=e.target.value;touch()}});Object.entries(D.backgrounds).forEach(([k,l])=>s.append(el('option',{value:k,selected:(b.bg||'none')===k?'':null},l)));body.append(s);card.append(body)}
    box.append(card);
  });
}
function renderPages(){
  const box=$('pages');box.replaceChildren();
  const add=(id,label)=>box.append(el('div',{class:'pg'+(S.cur===id?' on':''),onclick:()=>{S.cur=id;S.sel=null;renderAll()}},el('span',{},label)));
  add('home','Home');S.pages.forEach(p=>add(p.slug,p.title||'(untitled)'));
  const cp=S.pages.find(p=>p.slug===S.cur);$('pageForm').style.display=cp&&CAN?'':'none';
  if(cp){$('pgTitle').value=cp.title;$('pgNav').checked=!!cp.nav;$('pgSlug').value=cp.slug}
  if($('addPage'))$('addPage').style.display=S.pages.length>=D.max.pages?'none':'';
}
function renderPal(){const p=$('pal');if(!p)return;p.replaceChildren();Object.entries(D.defs).forEach(([k,d])=>p.append(el('button',{type:'button',title:d.hint,onclick:()=>{const l=blocks();if(l.length>=D.max.blocks)return alert('A page can have up to '+D.max.blocks+' blocks.');const b={id:uid(),type:k,bg:'none'};d.fields.forEach(f=>{b[f.k]=f.t==='items'?[]:(f.t==='select'?String(f.d||f.o[0][0]):'')});
  const s={text:{heading:'A heading',body:'Write something about your venue here.'},quote:{body:'A short, lovely thing a guest said.',author:'A guest'},button:{label:'See the menu',target:'menu'},cta_banner:{heading:'Ready when you are',label:'Order online',target:'order'},image_text:{heading:'A heading',body:'Write something about your venue here.'},gallery:{heading:'Gallery'},events:{heading:'Upcoming events'},contact_info:{heading:'Find us'},highlights:{items:[{title:'A highlight',text:'A short line about it.'}]},offers:{heading:'Offers and specials',items:[{tag:'New',title:'An offer',text:'What guests get.'}]},testimonials:{heading:'What guests say',items:[{quote:'Something a real guest said.',name:'A guest'}]},faq:{heading:'Good to know',items:[{q:'Do I need to book?',a:'Walk-ins are welcome; booking is best at weekends.'}]}}[k]||{};
  Object.assign(b,s);l.push(b);S.sel=b.id;renderBlocks();touch();setTimeout(()=>{const n=document.querySelector('.blk.sel');n&&n.scrollIntoView({block:'nearest'})},30)}},el('span',{},d.label),el('small',{},d.hint))))}
function renderTpl(){$('tplName').textContent=(D.templates[S.tpl]||{}).name||''}
let pt=null,seq=0;
function preview(){clearTimeout(pt);pt=setTimeout(async()=>{const my=++seq;try{
  const r=await fetch(D.urls.preview,{method:'POST',headers:{'Content-Type':'application/json','X-CSRF-TOKEN':CSRF,'Accept':'application/json'},body:JSON.stringify({layout:{home:S.home,pages:S.pages},template:S.tpl,which:S.cur})});
  if(!r.ok)throw 0;const j=await r.json();if(my!==seq)return;
  const hook='<scr'+'ipt>document.addEventListener("click",function(e){e.preventDefault();var n=e.target.closest("[data-bid]");if(n)parent.postMessage({bid:n.getAttribute("data-bid")},"*")},true);var k=sessionStorage;</scr'+'ipt><style>[data-bid]{cursor:pointer}[data-bid]:hover{outline:2px dashed #3b82f6;outline-offset:-2px}</style>';
  const f=$('frm');let y=0;try{y=f.contentWindow.scrollY}catch(_){}
  f.srcdoc=j.html.replace('</body>',hook+'</body>');
}catch(_){setSt('Preview could not load')}},450)}
window.addEventListener('message',e=>{if(e.source!==$('frm').contentWindow||!e.data||!e.data.bid)return;const id=String(e.data.bid);if(blocks().some(b=>b.id===id)){S.sel=id;renderBlocks();const n=document.querySelector('.blk.sel');n&&n.scrollIntoView({block:'center',behavior:'smooth'})}});
function renderAll(){renderPages();renderBlocks();renderTpl();preview()}
$('dsk').onclick=()=>{$('frmw').style.maxWidth=''};$('mob').onclick=()=>{$('frmw').style.maxWidth='390px'};
if($('addPage'))$('addPage').onclick=()=>{if(S.pages.length>=D.max.pages)return;let n=1,slug;do{slug='page-'+n++}while(S.pages.some(p=>p.slug===slug));S.pages.push({title:'New page',slug:slug,nav:true,blocks:[]});S.cur=slug;S.sel=null;renderAll();touch()};
$('pgTitle').oninput=e=>{const p=S.pages.find(p=>p.slug===S.cur);if(p){p.title=e.target.value;renderPages();touch()}};
$('pgNav').onchange=e=>{const p=S.pages.find(p=>p.slug===S.cur);if(p){p.nav=e.target.checked;touch()}};
$('pgSlug').onchange=e=>{const p=S.pages.find(p=>p.slug===S.cur);if(!p)return;const v=e.target.value.toLowerCase().replace(/[^a-z0-9-]+/g,'-').replace(/^-+|-+$/g,'').slice(0,40);if(!v||S.pages.some(x=>x!==p&&x.slug===v)){e.target.value=p.slug;return}p.slug=v;S.cur=v;renderAll();touch()};
$('pgDel').onclick=()=>{if(!confirm('Delete this page and its blocks?'))return;S.pages=S.pages.filter(p=>p.slug!==S.cur);S.cur='home';S.sel=null;renderAll();touch()};
// templates
const dlg=$('tpl');
$('tplBtn').onclick=()=>{S.pickTpl=S.tpl;$('tplReset').checked=false;const g=$('tpls');g.replaceChildren();Object.entries(D.templates).forEach(([k,t])=>{
  const sw=el('div',{class:'sw',style:'background:'+t.color+';color:'+(t.dark||t.color.toLowerCase()<'#888888'?'#fff':'#111')},'Aa',el('i',{style:'background:'+t.accent}));
  const c=el('button',{type:'button',class:'tp'+(k===S.pickTpl?' on':''),onclick:()=>{S.pickTpl=k;g.querySelectorAll('.tp').forEach(x=>x.classList.remove('on'));c.classList.add('on')}},sw,el('div',{class:'t'},el('b',{},t.name),el('small',{},t.blurb)));g.append(c)});dlg.showModal()};
$('tplClose').onclick=()=>dlg.close();
$('tplOk').onclick=()=>{S.tpl=S.pickTpl;if($('tplReset').checked&&CAN){S.home=JSON.parse(JSON.stringify(D.starters[S.tpl]));S.sel=null}dlg.close();if(S.cur==='home')renderBlocks();renderTpl();touch()};
if(!CAN){$('tplOk').disabled=true}
// save
const sb=$('saveBtn');if(sb)sb.onclick=async()=>{sb.disabled=true;setSt('Saving…');try{
  const r=await fetch(D.urls.save,{method:'POST',headers:{'Content-Type':'application/json','X-CSRF-TOKEN':CSRF,'Accept':'application/json'},body:JSON.stringify({layout:{home:S.home,pages:S.pages},template:S.tpl})});
  if(!r.ok)throw 0;const j=await r.json();S.home=j.layout.home;S.pages=j.layout.pages;if(S.cur!=='home'&&!S.pages.some(p=>p.slug===S.cur))S.cur='home';S.dirty=false;setSt('Saved');renderAll();
}catch(_){setSt('Could not save. Check your connection and try again.')}sb.disabled=false};
window.addEventListener('beforeunload',e=>{if(S.dirty){e.preventDefault();e.returnValue=''}});
renderPal();renderAll();
})();
</script>
@endpush
