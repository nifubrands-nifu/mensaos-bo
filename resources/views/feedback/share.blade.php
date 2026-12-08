@extends('layouts.app')
@section('title', 'QR code and links')
@section('content')
@php($url = $f->url())
<h1>{{ $f->name }}: QR code and links</h1>
<p class="sub"><a href="{{ route('fb.forms') }}">← Forms</a> · {{ $f->site?->name ?? 'All outlets' }}</p>
@if(session('ok'))<p class="ok">{{ session('ok') }}</p>@endif
<div class="card" style="text-align:center"><div id="qr" style="display:inline-block"></div><p><b>Scan to tell us how we did</b></p>
<div style="display:flex;gap:6px;justify-content:center;flex-wrap:wrap"><button class="btn sm primary" id="dl" type="button">Download PNG</button><button class="btn sm" onclick="window.print()" type="button">Print</button></div></div>
<div class="card"><h3 style="margin-top:0">Link for Instagram, Facebook, WhatsApp, Google profile</h3><p class="muted small">Paste it in your bio or posts. The <code>src</code> tag lets you see where answers come from.</p>
@foreach(['Social and links' => $url, 'On a table or receipt (QR)' => $url.'?src=qr'] as $l => $u)<label>{{ $l }}</label><input readonly value="{{ $u }}" onclick="this.select()">@endforeach</div>
<div class="card"><h3 style="margin-top:0">Put the form on your own website</h3><p class="muted small">Paste this where the form should appear. It resizes itself.</p>
<label>One line (script)</label><textarea readonly rows="2" onclick="this.select()">&lt;script src="{{ route('fb.js', $f->slug) }}"&gt;&lt;/script&gt;</textarea>
<label>Or a plain frame</label><textarea readonly rows="3" onclick="this.select()">&lt;iframe src="{{ route('fb.embed', $f->slug) }}" title="Guest feedback" style="width:100%;max-width:560px;height:760px;border:0"&gt;&lt;/iframe&gt;</textarea></div>
<script src="{{ asset('app/member/qr.js') }}"></script>
<script>
(function(){const u=@json($url.'?src=qr'),box=document.getElementById('qr');box.innerHTML=mentorQR(u,240);
document.getElementById('dl').onclick=()=>{const px=720,svg=mentorQR(u,px),img=new Image();img.onload=()=>{const cv=document.createElement('canvas');cv.width=px;cv.height=px;const x=cv.getContext('2d');x.fillStyle='#fff';x.fillRect(0,0,px,px);x.imageSmoothingEnabled=false;x.drawImage(img,0,0,px,px);cv.toBlob(b=>{const a=document.createElement('a');a.href=URL.createObjectURL(b);a.download=@json($f->slug).'-feedback-qr.png';document.body.appendChild(a);a.click();a.remove();});};img.src='data:image/svg+xml;charset=utf-8,'+encodeURIComponent(svg);};})();
</script>
@endsection
