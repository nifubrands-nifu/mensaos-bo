@extends('layouts.app')
@section('title', 'QR codes')
@section('content')
@php($base = $w->domain ? 'https://'.preg_replace('#^https?://#', '', $w->domain) : $w->url())
<h1>QR codes: {{ $w->name }}</h1>
<p class="sub"><a href="{{ route('online.index') }}">← Websites</a> · {{ \App\Models\Website::MODES[$w->mode] }} · {{ $w->site->name }}</p>
@if($w->domain)<p class="muted">The codes use your own domain ({{ $w->domain }}). Make sure it points at this Back Office and serves <code>/w/{{ $w->slug }}</code>; otherwise clear the domain on the website's Main tab.</p>@endif
<div class="card"><label>Image size: <span id="sz">{{ $w->qr_size }}</span> px (64 to 512)</label><input type="range" id="size" min="64" max="512" step="16" value="{{ $w->qr_size }}" style="max-width:360px">
<div style="margin-top:10px;display:flex;gap:6px;flex-wrap:wrap"><button class="btn sm primary" id="all" type="button">Download all (zip of PNG)</button><button class="btn sm" onclick="window.print()" type="button">Print</button></div></div>
<div id="grid" style="display:flex;flex-wrap:wrap;gap:14px;margin-top:14px"></div>
<script src="{{ asset('app/member/qr.js') }}"></script>
<script>
(function(){
  const base=@json($base), mode=@json($w->mode), sections=@json($tables), slug=@json($w->slug);
  const items=[];
  if(mode==='dine_in'){items.push({label:'General (guest enters name and table)',group:'General QR code',url:base});sections.forEach(s=>s.tables.forEach(t=>items.push({label:t,group:s.section,url:base+'?table='+encodeURIComponent(t)})));}
  else items.push({label:@json($w->name),group:'Menu',url:base});
  const grid=document.getElementById('grid'),size=document.getElementById('size'),sz=document.getElementById('sz');
  if(mode==='dine_in'&&items.length===1){const p=document.createElement('p');p.className='muted';p.textContent='No tables yet, so only the general code is shown. Add floor sections with tables under Catalog > Floor & table numbering for per-table codes.';grid.before(p);}
  function draw(){
    sz.textContent=size.value;grid.replaceChildren();let last='';
    items.forEach(it=>{
      if(it.group!==last&&mode==='dine_in'){const h=document.createElement('h3');h.style.cssText='width:100%;margin:10px 0 0';h.textContent=it.group;grid.appendChild(h);last=it.group;}
      const c=document.createElement('div');c.className='card';c.style.cssText='margin:0;text-align:center;padding:12px';
      c.innerHTML=mentorQR(it.url,+size.value)+'<div style="font-weight:700;margin-top:6px">'+it.label.replace(/</g,'&lt;')+'</div>';
      const b=document.createElement('button');b.className='btn sm';b.type='button';b.textContent='Download';b.onclick=()=>png(it).then(blob=>save(blob,fname(it)+'.png'));c.appendChild(b);grid.appendChild(c);
    });
  }
  const fname=it=>slug+'-'+it.label.replace(/[^A-Za-z0-9_-]+/g,'_');
  function png(it){return new Promise(res=>{const px=+size.value,svg=mentorQR(it.url,px),img=new Image();img.onload=()=>{const cv=document.createElement('canvas');cv.width=px;cv.height=px;const x=cv.getContext('2d');x.fillStyle='#fff';x.fillRect(0,0,px,px);x.imageSmoothingEnabled=false;x.drawImage(img,0,0,px,px);cv.toBlob(res,'image/png');};img.src='data:image/svg+xml;charset=utf-8,'+encodeURIComponent(svg);});}
  function save(blob,name){const a=document.createElement('a');a.href=URL.createObjectURL(blob);a.download=name;document.body.appendChild(a);a.click();setTimeout(()=>{URL.revokeObjectURL(a.href);a.remove();},500);}
  // a store-only zip, so every code downloads in one file without a server round trip
  const crcT=(()=>{const t=[];for(let n=0;n<256;n++){let c=n;for(let k=0;k<8;k++)c=c&1?0xEDB88320^(c>>>1):c>>>1;t[n]=c>>>0;}return t;})();
  const crc=u=>{let c=0xFFFFFFFF;for(let i=0;i<u.length;i++)c=crcT[(c^u[i])&255]^(c>>>8);return (c^0xFFFFFFFF)>>>0;};
  function zip(files){const enc=new TextEncoder(),parts=[],cen=[];let off=0;
    files.forEach(f=>{const n=enc.encode(f.name),c=crc(f.data),h=new DataView(new ArrayBuffer(30));h.setUint32(0,0x04034b50,true);h.setUint16(4,20,true);h.setUint32(14,c,true);h.setUint32(18,f.data.length,true);h.setUint32(22,f.data.length,true);h.setUint16(26,n.length,true);
      parts.push(h.buffer,n,f.data);const d=new DataView(new ArrayBuffer(46));d.setUint32(0,0x02014b50,true);d.setUint16(4,20,true);d.setUint16(6,20,true);d.setUint32(16,c,true);d.setUint32(20,f.data.length,true);d.setUint32(24,f.data.length,true);d.setUint16(28,n.length,true);d.setUint32(42,off,true);cen.push(d.buffer,n);off+=30+n.length+f.data.length;});
    const cs=cen.reduce((a,b)=>a+b.byteLength,0),e=new DataView(new ArrayBuffer(22));e.setUint32(0,0x06054b50,true);e.setUint16(8,files.length,true);e.setUint16(10,files.length,true);e.setUint32(12,cs,true);e.setUint32(16,off,true);
    return new Blob([...parts,...cen,e.buffer],{type:'application/zip'});}
  document.getElementById('all').onclick=async()=>{const fs=[];for(const it of items){const b=await png(it);fs.push({name:fname(it)+'.png',data:new Uint8Array(await b.arrayBuffer())});}save(zip(fs),slug+'-qr-codes.zip');};
  size.oninput=draw;draw();
})();
</script>
<style>@media print{nav,.sidebar,header,.btn,.card:first-of-type,.sub,h1{display:none!important}#grid .card{break-inside:avoid;border:1px solid #ccc}}</style>
@endsection
