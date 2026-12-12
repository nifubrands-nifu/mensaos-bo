<!doctype html>
<html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<meta name="robots" content="noindex,nofollow"><title>Tickets — {{ $e->name }}</title>@include('public._style')</head>
<body><main>
<h1>{{ $e->name }}</h1>
<p class="muted">{{ $e->starts_at->copy()->setTimezone($tz)->format('l j F Y, H:i') }}@if($venue) · {{ $venue->name }}@endif · {{ $site->name }}</p>
@if(! $open)<div class="card"><p>Tickets for this event are not on sale online right now.</p></div>
@else
@if($errors->has('form'))<p class="err" role="alert">{{ $errors->first('form') }}</p>@endif
<form method="post" action="{{ route('tk.start', [$site->code, $e->id]) }}" class="card" id="f">@csrf
<input type="hidden" name="key" value="{{ $key }}"><div class="hp" aria-hidden="true"><input type="text" name="website" tabindex="-1" autocomplete="off"></div>
<h2 style="font-size:1.1rem;margin:0 0 6px">Choose tickets</h2>
@foreach($types as $t)
<div class="row" style="grid-template-columns:1fr 90px;align-items:center;margin-top:10px"><div><b>{{ $t->name }}</b>@if($t->kind === 'voucher') <span class="muted">· redeemable voucher worth {{ $currency }} {{ number_format($t->voucher_cents / 100, 2) }} on your bill</span>@endif @if($t->description)<br><span class="muted">{{ $t->description }}</span>@endif @if($t->items->count())<br><span class="muted">Includes: {{ $t->items->map(fn ($i) => $i->qty.' × '.$i->name)->implode(', ') }}</span>@endif<br><span class="muted">{{ $t->price_cents ? $currency.' '.number_format($t->price_cents / 100, 2) : 'Free' }}@if(! $t->on_sale) · not on sale now @elseif($t->left < 1) · sold out @elseif($t->left <= 10) · {{ $t->left }} left @endif</span></div>
<select name="qty[{{ $t->id }}]" data-price="{{ $t->price_cents }}" aria-label="{{ $t->name }} quantity" {{ ($t->on_sale && $t->left > 0) ? '' : 'disabled' }}>@for($i = 0; $i <= min($t->per_order_max, $t->left); $i++)<option value="{{ $i }}" {{ (int) old('qty.'.$t->id, 0) === $i ? 'selected' : '' }}>{{ $i }}</option>@endfor</select></div>
@endforeach
<p class="big" style="margin-top:14px">Total: <span id="total">{{ $currency }} 0.00</span></p>
@if($memberOn)<div id="rw" class="card" style="margin:10px 0"><b>Rewards</b>
<div id="rwOut"><p class="small muted" style="margin:4px 0 8px">Sign in with your email to earn points on this order and use the points you have. We create your rewards account the first time.</p>
<input id="rwEmail" type="email" placeholder="you@example.com" autocomplete="email" style="margin-bottom:6px"><button type="button" class="btn" id="rwSend" style="margin:0 0 6px">Email me a code</button>
<div id="rwCodeBox" hidden><input id="rwCode" inputmode="numeric" maxlength="6" placeholder="6-digit code" style="margin-bottom:6px"><button type="button" class="btn" id="rwVerify" style="margin:0">Sign in</button></div>
<small class="muted" id="rwMsg"></small></div>
<div id="rwIn" hidden><span id="rwTxt"></span>
<label for="rp">Points to use on this order</label><input id="rp" name="redeem_points" type="number" min="0" step="1" value="0" inputmode="numeric"><input type="hidden" name="member" id="mb">
<small class="muted" id="rwNote"></small> <button type="button" class="btn" id="rwOutBtn" style="margin-top:8px;background:#fff;color:inherit;border:1px solid #ccc">Not you? Sign out</button></div></div>@endif
<label for="n">Your name</label><input id="n" name="buyer_name" value="{{ old('buyer_name') }}" maxlength="100" required autocomplete="name">
<label for="m">Email (your tickets are sent here)</label><input id="m" type="email" name="email" value="{{ old('email') }}" maxlength="120" required autocomplete="email">
<label for="p">Phone</label><input id="p" name="phone" value="{{ old('phone') }}" maxlength="40" inputmode="tel" autocomplete="tel" placeholder="0712 345 678">
<div id="pay"><label>Pay with</label>
@forelse($methods as $k => $label)<label style="font-weight:400;display:flex;gap:8px;align-items:center;margin:6px 0"><input type="radio" name="method" value="{{ $k }}" style="width:auto" {{ old('method', array_key_first($methods)) === $k ? 'checked' : '' }}> {{ $label }}@if($k === 'mpesa') <span class="muted">(a request is sent to the phone above)</span>@else <span class="muted">(you will be taken to Pesapal's secure page)</span>@endif</label>
@empty<p class="err">Online payment is not available right now.</p>@endforelse</div>
<button class="btn" id="go" {{ $methods ? '' : 'disabled' }}>Continue</button>
</form>
<script>(function(){var f=document.getElementById('f'),cur=@json($currency);function t(){var s=0;f.querySelectorAll('select[data-price]').forEach(function(x){s+=x.value*x.dataset.price});document.getElementById('total').textContent=cur+' '+(s/100).toLocaleString(undefined,{minimumFractionDigits:2,maximumFractionDigits:2});document.getElementById('pay').style.display=s>0?'':'none';document.getElementById('go').textContent=s>0?'Pay now':'Get my free tickets'}f.addEventListener('change',t);t();f.addEventListener('submit',function(){document.getElementById('go').disabled=true})})();</script>
@if($memberOn)<script>(function(){var KEY='mensa-member-app',csrf=document.querySelector('input[name=_token]').value,$=function(i){return document.getElementById(i);};
function post(u,b){return fetch(u,{method:'POST',headers:{'Accept':'application/json','Content-Type':'application/json','X-CSRF-TOKEN':csrf},body:JSON.stringify(b)}).then(function(r){return r.json().catch(function(){return {};}).then(function(j){return {ok:r.ok&&j.ok,j:j};});});}
function get(){try{return localStorage.getItem(KEY)||'';}catch(e){return '';}}function put(t){try{t?localStorage.setItem(KEY,t):localStorage.removeItem(KEY);}catch(e){}}
function show(t,j){var on=!!j;$('rwOut').hidden=on;$('rwIn').hidden=!on;$('mb').value=on?t:'';if(!on){$('rp').value=0;return;}
$('rwTxt').textContent='Hi '+j.name+', you have '+j.points+' points'+(j.point_value_cents?' (each worth '+(j.point_value_cents/100).toFixed(2)+')':'')+'.';
if(!j.point_value_cents||j.points<j.min_points){$('rp').disabled=true;$('rwNote').textContent='Points cannot be used on this order yet. You will still earn points on it.';}
else{$('rp').disabled=false;$('rwNote').textContent='Your total is reduced by the points you use when you continue. Smallest use: '+j.min_points+' points. You earn points on what you pay.';}}
function load(){var t=get();if(!t)return show('',null);post(@json(route('tk.member', $site->code)),{member:t}).then(function(x){if(x.ok)show(t,x.j);else{put('');show('',null);}});}
$('rwSend').onclick=function(){post(@json(route('tk.member.code', $site->code)),{email:$('rwEmail').value}).then(function(x){$('rwMsg').textContent=x.j.message||'Enter a valid email address.';if(x.ok)$('rwCodeBox').hidden=false;});};
$('rwVerify').onclick=function(){post(@json(route('tk.member.verify', $site->code)),{email:$('rwEmail').value,code:$('rwCode').value}).then(function(x){if(x.ok){put(x.j.token);$('rwMsg').textContent='';load();}else $('rwMsg').textContent=x.j.message||'That code did not work.';});};
$('rwOutBtn').onclick=function(){put('');show('',null);};
load();})();</script>
@endif
@endif
</main></body></html>
