@extends('layouts.app')
@section('title', 'Gate · '.$e->number)
@push('head')<link rel="manifest" href="{{ route('bq.gate.manifest', $e) }}" crossorigin="use-credentials"><meta name="theme-color" content="#21594d"><meta name="mobile-web-app-capable" content="yes"><meta name="apple-mobile-web-app-capable" content="yes">@endpush
@section('content')
@php($local = fn ($d) => $d?->copy()->setTimezone($tz))
<div class="toolbar"><div><h1>Gate</h1><p class="sub" style="margin:0"><a href="{{ route('bq.tickets', $e) }}">{{ $e->name }}</a> · {{ $local($e->starts_at)->format('D j M, H:i') }}</p></div><a class="btn" href="{{ route('bq.tickets', $e) }}">Back to tickets</a></div>
<div class="kpis"><div class="kpi ok"><div><small>Admitted</small><b id="adm">{{ $s['admitted'] }}</b></div><i>✓</i></div><div class="kpi"><div><small>Tickets sold</small><b id="sold">{{ $s['sold'] }}</b></div><i>🎟</i></div><div class="kpi warn"><div><small>Still to come</small><b id="left">{{ $s['sold'] - $s['admitted'] }}</b></div><i>◔</i></div></div>
<div class="row" style="gap:16px;flex-wrap:wrap;align-items:flex-start">
<div style="flex:2;min-width:300px"><div class="card">
<form id="f" autocomplete="off"><label>Scan or type the ticket code</label>
<div class="row" style="gap:8px"><input type="text" id="code" autofocus autocapitalize="characters" spellcheck="false" placeholder="Point a scanner here, or type the code" style="font-size:20px;letter-spacing:.08em;flex:1"><button class="btn primary">Check in</button></div></form>
<div style="margin-top:10px" class="pills"><button type="button" class="btn" id="cam">Use the camera</button><label style="margin:0;font-weight:500"><input type="checkbox" id="force" style="width:auto"> Allow outside event hours</label></div>
<video id="vid" playsinline muted style="display:none;width:100%;max-width:420px;border-radius:14px;margin-top:12px;background:#000"></video><p id="camnote" class="muted" style="display:none"></p>
<div id="res" class="gres idle"><b>Ready</b><span>Waiting for a ticket.</span></div></div></div>
<div style="flex:1;min-width:260px" class="card"><h3 style="margin-top:0">Just admitted</h3><div id="recent">
@forelse($recent as $t)<div style="margin-bottom:8px"><b>{{ $t->holder_name }}</b> <span class="chip ok">{{ $types[$t->ticket_type_id] ?? '' }}</span><br><small class="muted">{{ $t->code }} · {{ $local($t->used_at)->format('H:i') }}</small>@if($can)<form method="post" action="{{ route('bq.tickets.undo', $t) }}" class="inline" onsubmit="return confirm('Make this ticket valid again?')">@csrf <button class="chip mute" style="border:0;cursor:pointer">Undo</button></form>@endif</div>@empty<p class="muted">No one yet.</p>@endforelse</div></div></div>
<style>.gres{margin-top:16px;border-radius:16px;padding:22px;text-align:center;font-size:18px;border:2px solid var(--line)}.gres b{display:block;font-size:30px;font-family:var(--serif)}.gres.idle{background:#f6f8fb;color:var(--muted)}
.gres.ok{background:#dff3ea;border-color:#2f9e6b;color:#0f5a3b}.gres.bad{background:#fbe0dc;border-color:#d2483c;color:#8d2118}.gres.warn{background:#fdecd2;border-color:#e0a21b;color:#7a4b06}</style>
<script>
(function(){
var url='{{ route('bq.gate.scan', $e) }}',tok='{{ csrf_token() }}',input=document.getElementById('code'),res=document.getElementById('res'),busy=false,last='',lastAt=0;
function beep(ok){try{var c=new (window.AudioContext||window.webkitAudioContext)(),o=c.createOscillator(),g=c.createGain();o.connect(g);g.connect(c.destination);o.frequency.value=ok?880:220;g.gain.value=.08;o.start();o.stop(c.currentTime+(ok?.12:.35));}catch(e){}}
function show(cls,title,msg){res.className='gres '+cls;res.innerHTML='<b></b><span></span>';res.firstChild.textContent=title;res.lastChild.textContent=msg;}
function send(code){code=(code||'').trim();if(!code||busy)return;if(code===last&&Date.now()-lastAt<3000)return;busy=true;last=code;lastAt=Date.now();
 var b=new URLSearchParams();b.set('code',code);b.set('_token',tok);if(document.getElementById('force').checked)b.set('force','1');
 fetch(url,{method:'POST',headers:{'Accept':'application/json'},body:b}).then(function(r){return r.json();}).then(function(j){
  var t=j.ticket||{},who=(t.holder?t.holder+' · ':'')+(t.type||'')+(t.kind==='voucher'&&t.voucher_left_cents?' · voucher '+(t.voucher_left_cents/100).toFixed(2)+' to spend':'');
  if(j.result==='admitted'){show('ok','ADMIT',who);beep(true);var a=document.getElementById('adm');a.textContent=j.admitted;document.getElementById('sold').textContent=j.sold;document.getElementById('left').textContent=j.sold-j.admitted;}
  else if(j.result==='used'){show('warn','ALREADY USED',(who?who+' — ':'')+j.message);beep(false);}
  else{show('bad',({void:'VOID',unknown:'NOT FOUND',other_event:'WRONG EVENT',too_early:'TOO EARLY',too_late:'EVENT OVER'})[j.result]||'ERROR',j.message||'');beep(false);}
 }).catch(function(){show('bad','NO CONNECTION','Could not reach the server. Try again.');}).then(function(){busy=false;input.value='';input.focus();});}
document.getElementById('f').addEventListener('submit',function(e){e.preventDefault();send(input.value);});
var cam=document.getElementById('cam'),vid=document.getElementById('vid'),note=document.getElementById('camnote'),stream=null;
cam.addEventListener('click',function(){
 if(stream){stream.getTracks().forEach(function(t){t.stop();});stream=null;vid.style.display='none';cam.textContent='Use the camera';return;}
 if(!('BarcodeDetector' in window)||!navigator.mediaDevices){note.style.display='block';note.textContent='This browser cannot read QR codes with the camera. Use a handheld scanner or type the code.';return;}
 var det=new BarcodeDetector({formats:['qr_code']});
 navigator.mediaDevices.getUserMedia({video:{facingMode:'environment'}}).then(function(s){stream=s;vid.srcObject=s;vid.style.display='block';vid.play();cam.textContent='Stop the camera';
  (function loop(){if(!stream)return;det.detect(vid).then(function(c){if(c.length)send(c[0].rawValue);}).catch(function(){}).then(function(){setTimeout(loop,250);});})();
 }).catch(function(){note.style.display='block';note.textContent='The camera could not be opened. Check the browser permission.';});});
})();
if('serviceWorker' in navigator){navigator.serviceWorker.register('{{ asset('gate-sw.js') }}',{scope:'{{ rtrim(dirname(route('bq.gate', $e, false)), '/') }}/'}).catch(function(){});}
</script>
@endsection
