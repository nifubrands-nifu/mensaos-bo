<!doctype html>
<html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<meta name="robots" content="noindex"><title>Reserve a table — {{ $site->name }}</title>@include('public._style')@include('public._brand_head')
<style>
main.wide{max-width:760px}
.steps{display:grid;gap:14px;margin-top:16px}
.step{background:var(--card);border:1px solid var(--line);border-radius:var(--r,14px);padding:18px 18px 16px;box-shadow:0 1px 2px rgba(7,13,34,.04),0 8px 24px -12px rgba(7,13,34,.12)}
.step>h2{display:flex;align-items:center;gap:10px;margin:0 0 4px;font:700 1.05rem/1.2 var(--head,"Space Grotesk",Inter,system-ui,sans-serif)}
.step>h2 .n{flex:0 0 auto;display:inline-grid;place-items:center;width:28px;height:28px;border-radius:50%;background:var(--accent);color:var(--accent-ink);font-size:.85rem}
.step>.sub{margin:0 0 10px 38px;color:var(--muted);font-size:14px}
.chips{display:flex;flex-wrap:wrap;gap:8px;margin-top:8px}
.chip{padding:9px 14px;border:1.5px solid var(--line);border-radius:99px;background:var(--card);color:var(--ink);font:600 14px/1 inherit;cursor:pointer;transition:all .12s}
.chip:hover{border-color:var(--accent)}.chip[aria-pressed=true]{background:var(--accent);border-color:var(--accent);color:var(--accent-ink);box-shadow:0 4px 12px -4px var(--accent)}
.party{display:flex;align-items:center;gap:14px;margin-top:8px}.party button{width:44px;height:44px;border-radius:50%;border:1.5px solid var(--line);background:var(--card);color:var(--ink);font-size:22px;cursor:pointer}
.party output{min-width:70px;text-align:center;font:700 1.6rem/1 var(--head,inherit)}.party output small{display:block;font:500 12px/1.4 inherit;color:var(--muted)}
.sr{position:absolute;width:1px;height:1px;overflow:hidden;clip:rect(0 0 0 0)}
.slot{border-radius:99px;padding:10px 16px;font-weight:600}
.areas{display:flex;gap:8px;overflow-x:auto;padding-bottom:6px;scrollbar-width:thin}.areas .chip{flex:0 0 auto}
.legend{display:flex;flex-wrap:wrap;gap:14px;font-size:13px;color:var(--muted);margin:10px 0 0}.legend i{display:inline-block;width:14px;height:14px;border-radius:4px;border:2px solid var(--accent);vertical-align:-2px;margin-right:6px;background:var(--card)}
.legend i.sel{background:var(--accent)}.legend i.tk{border-style:dashed;opacity:.5;background:repeating-linear-gradient(45deg,transparent 0 3px,var(--line) 3px 5px)}
.plan{position:relative;width:100%;aspect-ratio:16/10;margin-top:10px;border:1px solid var(--line);border-radius:var(--r,14px);overflow:hidden;
 background:radial-gradient(circle at 20% 10%,color-mix(in srgb,var(--accent) 7%,transparent),transparent 55%),repeating-linear-gradient(0deg,transparent 0 31px,var(--line) 31px 32px),repeating-linear-gradient(90deg,transparent 0 31px,var(--line) 31px 32px),var(--bg);box-shadow:inset 0 0 0 6px var(--card),inset 0 0 0 7px var(--line)}
.plan .hint{position:absolute;left:50%;bottom:10px;transform:translateX(-50%);background:var(--ink);color:var(--bg);font-size:12.5px;padding:6px 12px;border-radius:99px;white-space:nowrap;opacity:.92;pointer-events:none}
.tb{position:absolute;transform:translate(-50%,-50%);min-width:48px;min-height:48px;padding:5px 7px;border:2px solid var(--accent);background:var(--card);color:var(--ink);font:700 13px/1.1 inherit;cursor:pointer;text-align:center;border-radius:10px;box-shadow:0 3px 8px -3px rgba(7,13,34,.25);transition:transform .12s,box-shadow .12s}
.tb.round{border-radius:99px}.tb small{display:block;font-weight:500;font-size:10.5px;opacity:.75}
.tb:not([disabled]):hover{transform:translate(-50%,-50%) scale(1.07)}
.tb[aria-pressed=true]{background:var(--accent);color:var(--accent-ink);box-shadow:0 6px 16px -4px var(--accent);transform:translate(-50%,-50%) scale(1.08)}
.tb[disabled]{cursor:not-allowed}.tb.tk{opacity:.42;border-style:dashed;background:repeating-linear-gradient(45deg,var(--card) 0 4px,var(--line) 4px 6px);box-shadow:none}.tb.nt{opacity:.7;cursor:default;box-shadow:none}
.picked{margin:10px 0 0;padding:10px 12px;border-radius:var(--rb,10px);background:color-mix(in srgb,var(--accent) 12%,var(--card));font-size:14px}
.skip{margin:8px 0 0;font-size:13px;color:var(--muted)}
.bar{position:sticky;bottom:0;margin:16px -16px -48px;padding:12px 16px calc(14px + env(safe-area-inset-bottom));background:color-mix(in srgb,var(--card) 92%,transparent);backdrop-filter:blur(8px);border-top:1px solid var(--line);display:flex;align-items:center;gap:12px}
.bar .sumtxt{flex:1;font-size:13.5px;line-height:1.35;color:var(--muted)}.bar .sumtxt b{display:block;color:var(--ink);font-size:15px}
.bar .btn{margin:0;width:auto;padding:13px 24px;flex:0 0 auto}
@media (max-width:520px){.bar{flex-direction:column;align-items:stretch}.bar .btn{width:100%}.tb{min-width:42px;min-height:42px;font-size:12px}}
</style></head>
<body><main class="wide">
@php($imgUrl = fn ($i) => route('book.image', [$site->code, $i->sha1]))
@include('public._brand_hero', ['title' => $site->name, 'hero_extra' => '<p>Reserve a table</p>'])
@if($s['welcome'])<p>{{ $s['welcome'] }}</p>@endif
@if(session('ok'))<p class="ok">{{ session('ok') }}</p>@endif
<form method="post" action="{{ route('book.store', $site->code) }}" id="f" novalidate>@csrf
<input type="hidden" name="key" value="{{ $key }}"><input type="hidden" name="time" id="time" value="{{ old('time') }}">
<div class="hp" aria-hidden="true"><label>Website<input type="text" name="website" tabindex="-1" autocomplete="off"></label></div>
@if($errors->has('form'))<p class="err" role="alert">{{ $errors->first('form') }}</p>@endif
<div class="steps">
<section class="step"><h2><span class="n">1</span>When are you coming?</h2><p class="sub">Pick the day and how many of you there will be.</p>
 <label for="party" class="sr">Guests</label><select name="party_size" id="party" class="sr" tabindex="-1">@for($i=1;$i<=$s['max_party'];$i++)<option value="{{ $i }}" {{ (int) old('party_size', 2) === $i ? 'selected' : '' }}>{{ $i }}</option>@endfor</select>
 <div class="party" aria-label="Number of guests"><button type="button" id="pm" aria-label="One fewer guest">−</button><output id="pv" aria-live="polite">2<small>guests</small></output><button type="button" id="pp" aria-label="One more guest">+</button></div>
 <label for="date">Date</label><input type="date" name="date" id="date" min="{{ $today }}" max="{{ $max }}" value="{{ old('date', $today) }}" required>
 <div class="chips" id="quickdays" aria-label="Quick dates"></div>
 @error('date')<p class="err">{{ $message }}</p>@enderror
 @if($areas->count())<label for="venue" class="sr">Area</label><select name="venue_id" id="venue" class="sr" tabindex="-1"><option value="">No preference</option>@foreach($areas as $a)<option value="{{ $a->id }}" {{ (string) old('venue_id') === (string) $a->id ? 'selected' : '' }}>{{ $a->name }}</option>@endforeach</select>
 <label>Where would you like to sit?</label><div class="areas" id="areapills" role="group" aria-label="Area"></div>@endif
</section>
<section class="step"><h2><span class="n">2</span>What time?</h2><p class="sub" id="slotsub">Times that still have room for your party.</p>
 <div class="slots" id="slots" role="group" aria-label="Available times" aria-live="polite"><span class="muted">Loading times…</span></div>@error('time')<p class="err">{{ $message }}</p>@enderror</section>
@if($s['choose_tables'] && $areas->count())
<section class="step" id="floorBox" hidden><h2><span class="n">3</span>Choose your table <span class="muted" style="font-weight:400;font-size:.85rem">(optional)</span></h2><p class="sub">Tap a table, or several to sit together.</p>
 <div class="areas" id="floortabs" role="tablist" aria-label="Floor areas"></div>
 <div class="plan" id="plan" role="group" aria-label="Floor plan"></div>
 <div class="legend"><span><i></i>Free</span><span><i class="sel"></i>Your choice</span><span><i class="tk"></i>Taken</span></div>
 <p class="picked" id="picked" aria-live="polite"></p><p class="skip">Prefer not to choose? Skip this: we will seat you when you arrive.</p><div id="tids"></div>@error('table_ids')<p class="err">{{ $message }}</p>@enderror
</section>@endif
<section class="step"><h2><span class="n">{{ $s['choose_tables'] && $areas->count() ? 4 : 3 }}</span>Your details</h2><p class="sub">So we can confirm and look after you.</p>
 <label for="n">Your name</label><input id="n" name="guest_name" value="{{ old('guest_name') }}" maxlength="100" autocomplete="name" required>@error('guest_name')<p class="err">{{ $message }}</p>@enderror
 <div class="row"><div><label for="p">Phone</label><input id="p" name="phone" value="{{ old('phone') }}" maxlength="40" inputmode="tel" autocomplete="tel" required>@error('phone')<p class="err">{{ $message }}</p>@enderror</div>
 <div><label for="e">Email (optional)</label><input id="e" name="email" type="email" value="{{ old('email') }}" maxlength="120" autocomplete="email">@error('email')<p class="err">{{ $message }}</p>@enderror</div></div>
 <label for="no">Anything we should know? (optional)</label><textarea id="no" name="notes" rows="2" maxlength="255" placeholder="Birthday, high chair, allergies…">{{ old('notes') }}</textarea>
 <fieldset style="border:0;padding:0;margin:12px 0 0"><legend style="font-weight:600;font-size:14px">Send my confirmation by</legend>@foreach(\App\Services\GuestMessageService::CHANNELS as $k => $l)@if(! empty($s['channels'][$k]))<label class="check"><input type="checkbox" name="notify[]" value="{{ $k }}" {{ in_array($k, (array) old('notify', $k === 'email' ? [] : ['sms']), true) ? 'checked' : '' }}> {{ $l }}</label>@endif @endforeach</fieldset>
 <p id="quote" class="muted" aria-live="polite"></p>@if($s['deposit_instructions'])<p class="muted" style="font-size:13px">If a deposit is needed: {{ $s['deposit_instructions'] }}</p>@endif
 <p class="muted" style="font-size:13px;margin-bottom:0">{{ $s['auto_confirm'] ? 'Your booking is confirmed straight away.' : 'We will confirm your request shortly.' }} Your details are used only for this reservation.</p>
</section>
</div>
<div class="bar"><div class="sumtxt" id="sum" aria-live="polite"><b>Pick a time</b>to continue</div><button class="btn" id="go" disabled>Book this table</button></div>
</form>
<script>
(function(){
  const d=document.getElementById('date'),p=document.getElementById('party'),box=document.getElementById('slots'),t=document.getElementById('time'),go=document.getElementById('go'),v=document.getElementById('venue'),q=document.getElementById('quote'),sum=document.getElementById('sum');
  const pv=document.getElementById('pv'),fmt=new Intl.DateTimeFormat(undefined,{weekday:'short',day:'numeric',month:'short'});
  const dayOf=s=>{const[a,b,c]=s.split('-').map(Number);return new Date(a,b-1,c);};
  const iso=x=>x.getFullYear()+'-'+String(x.getMonth()+1).padStart(2,'0')+'-'+String(x.getDate()).padStart(2,'0');
  /* guests stepper */
  function paintParty(){const n=parseInt(p.value,10);pv.firstChild.nodeValue=n;pv.querySelector('small').textContent=n===1?'guest':'guests';}
  document.getElementById('pm').onclick=()=>{if(p.selectedIndex>0){p.selectedIndex--;p.dispatchEvent(new Event('change'));}};
  document.getElementById('pp').onclick=()=>{if(p.selectedIndex<p.options.length-1){p.selectedIndex++;p.dispatchEvent(new Event('change'));}};
  /* quick dates */
  const qd=document.getElementById('quickdays');
  function paintDays(){qd.replaceChildren();const base=dayOf(d.min),end=dayOf(d.max);for(let i=0;i<5;i++){const x=new Date(base);x.setDate(base.getDate()+i);if(x>end)break;const b=document.createElement('button');b.type='button';b.className='chip';b.textContent=i===0?'Today':i===1?'Tomorrow':fmt.format(x);b.dataset.d=iso(x);b.setAttribute('aria-pressed',d.value===b.dataset.d?'true':'false');b.onclick=()=>{d.value=b.dataset.d;d.dispatchEvent(new Event('change'));};qd.appendChild(b);}}
  /* area pills mirror the hidden area select */
  const ap=document.getElementById('areapills');
  function paintAreas(){if(!v||!ap)return;ap.replaceChildren();[...v.options].forEach(o=>{const b=document.createElement('button');b.type='button';b.className='chip';b.textContent=o.value?o.textContent:'Anywhere';b.setAttribute('aria-pressed',v.value===o.value?'true':'false');b.onclick=()=>{v.value=o.value;v.dispatchEvent(new Event('change'));};ap.appendChild(b);});}
  async function quote(){q.textContent='';if(!t.value)return;try{const r=await fetch(@json(route('book.quote',$site->code))+'?date='+encodeURIComponent(d.value)+'&time='+encodeURIComponent(t.value)+'&party='+encodeURIComponent(p.value)+(v&&v.value?'&venue_id='+encodeURIComponent(v.value):'')+[...document.querySelectorAll('#tids input')].map(i=>'&table_ids[]='+encodeURIComponent(i.value)).join(''),{headers:{Accept:'application/json'}});const j=await r.json();q.textContent=j.deposit?j.text+' You will have '+j.pay_within_hours+' hours after confirmation to pay.':'';}catch(e){}}
  /* floor plan */
  const fb=document.getElementById('floorBox'),plan=document.getElementById('plan'),tids=document.getElementById('tids'),pk=document.getElementById('picked'),ft=document.getElementById('floortabs');
  let chosen=new Map(),chosenVenue=null,fseq=0,FL=null,tab=null;
  function summary(){const n=parseInt(p.value,10);let seats=0,l=[];chosen.forEach(x=>{seats+=x.seats;l.push(x.label)});
    const when=d.value?fmt.format(dayOf(d.value)):'';const ok=t.value&&(!chosen.size||seats>=n);
    sum.innerHTML='';const b=document.createElement('b');b.textContent=t.value?(when+' · '+t.value):'Pick a time';sum.appendChild(b);
    sum.appendChild(document.createTextNode(n+(n===1?' guest':' guests')+(l.length?' · table '+l.join(' + '):'')+(t.value&&chosen.size&&seats<n?' — add another table':'')));
    go.disabled=!ok;}
  function showPicked(){if(!pk)return;tids.replaceChildren();setTimeout(quote,0);chosen.forEach((x,id)=>{const i=document.createElement('input');i.type='hidden';i.name='table_ids[]';i.value=id;tids.appendChild(i);});
    const need=parseInt(p.value,10);let seats=0,l=[];chosen.forEach(x=>{seats+=x.seats;l.push(x.label)});
    pk.textContent=chosen.size?('Selected '+l.join(' + ')+' · seats '+seats+(seats<need?' — add another table, your party is '+need:' ✓')):'No table chosen yet.';summary();}
  function drawPlan(){if(!fb||!FL)return;plan.replaceChildren();const vn=FL.venues.find(x=>x.id===tab)||FL.venues[0];if(!vn)return;tab=vn.id;
    ft.replaceChildren();if(FL.venues.length>1){FL.venues.forEach(x=>{const b=document.createElement('button');b.type='button';b.className='chip';b.setAttribute('role','tab');b.setAttribute('aria-pressed',x.id===tab?'true':'false');b.textContent=x.name;b.onclick=()=>{if(chosenVenue!==x.id){chosen.clear();}tab=x.id;drawPlan();showPicked();};ft.appendChild(b);});}
    [...chosen.keys()].forEach(id=>{const f=vn.tables.find(x=>x.id===id);if(!f||f.free===false)chosen.delete(id);});
    vn.tables.forEach(x=>{const b=document.createElement('button');b.type='button';const nt=x.free===null,tk=x.free===false;b.className='tb'+(x.shape==='round'?' round':'')+(tk?' tk':'')+(nt?' nt':'');
      b.style.left=x.x+'%';b.style.top=x.y+'%';b.disabled=tk||nt;b.setAttribute('aria-pressed',chosen.has(x.id)?'true':'false');
      b.setAttribute('aria-label','Table '+x.label+', seats '+x.seats+(tk?', taken':nt?', pick a time first':''));b.textContent=x.label;const sm=document.createElement('small');sm.textContent=tk?'taken':x.seats+' seats';b.appendChild(sm);
      b.onclick=()=>{if(chosenVenue!==vn.id){chosen.clear();chosenVenue=vn.id;}if(chosen.has(x.id)){chosen.delete(x.id);}else{chosen.set(x.id,x);}if(v){v.value=String(vn.id);paintAreas();}drawPlan();showPicked();};plan.appendChild(b);});
    if(!FL.time_chosen){const h=document.createElement('div');h.className='hint';h.textContent='Pick a time above to see which tables are free';plan.appendChild(h);}
  }
  async function floor(){if(!fb)return;const my=++fseq;
    if(!d.value){fb.hidden=true;return;}
    try{const r=await fetch(@json(route('book.floor',$site->code))+'?date='+encodeURIComponent(d.value)+'&time='+encodeURIComponent(t.value||'')+(v&&v.value?'&venue_id='+encodeURIComponent(v.value):''),{headers:{Accept:'application/json'}});const j=await r.json();if(my!==fseq)return;
      if(!j.enabled||!j.venues.length){fb.hidden=true;chosen.clear();showPicked();return;}
      FL=j;if(v&&v.value)tab=parseInt(v.value,10);fb.hidden=false;drawPlan();showPicked();
    }catch(e){fb.hidden=true;}}
  /* times */
  let seq=0;
  function pick(btn){[...box.querySelectorAll('.slot')].forEach(b=>b.setAttribute('aria-pressed',b===btn?'true':'false'));t.value=btn.dataset.time;quote();floor();summary();}
  async function load(){
    const my=++seq;go.disabled=true;box.textContent='Loading times…';
    try{
      const r=await fetch(@json(route('book.slots',$site->code))+'?date='+encodeURIComponent(d.value)+'&party='+encodeURIComponent(p.value)+(v&&v.value?'&venue_id='+encodeURIComponent(v.value):''),{headers:{Accept:'application/json'}});
      const j=await r.json();if(my!==seq)return;
      box.replaceChildren();
      if(!j.slots.length){const s=document.createElement('span');s.className='muted';s.textContent=j.reason||'No times available.';box.appendChild(s);t.value='';summary();return;}
      j.slots.forEach(x=>{const b=document.createElement('button');b.type='button';b.className='slot';b.dataset.time=x.time;b.textContent=x.time;b.setAttribute('aria-pressed',x.time===t.value?'true':'false');b.onclick=()=>pick(b);box.appendChild(b);});
      if(!j.slots.some(x=>x.time===t.value))t.value='';
      summary();floor();
    }catch(e){if(my===seq)box.textContent='We could not load times. Please check your connection and try again.';}
  }
  d.addEventListener('change',()=>{chosen.clear();paintDays();t.value='';load();});
  p.addEventListener('change',()=>{paintParty();chosen.clear();load();});
  if(v)v.addEventListener('change',()=>{paintAreas();if(chosenVenue!==parseInt(v.value||0,10))chosen.clear();t.value='';load();});
  paintParty();paintDays();paintAreas();load();
})();
</script>
</main></body></html>
