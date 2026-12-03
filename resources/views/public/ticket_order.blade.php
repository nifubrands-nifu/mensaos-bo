<!doctype html>
<html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<meta name="robots" content="noindex,nofollow"><title>Your tickets — {{ $e->name }}</title>@include('public._style')
<style>.tk{border:1px dashed var(--line);border-radius:12px;padding:14px;margin-top:12px;text-align:center}.tk .qr{display:flex;justify-content:center;margin:8px 0}.tk .qr svg{width:180px;height:180px;background:#fff;padding:6px;border-radius:8px}.code{font-family:ui-monospace,Menlo,Consolas,monospace;letter-spacing:.08em;font-weight:700}</style></head>
<body><main>
<h1>{{ $e->name }}</h1>
<p class="muted">{{ $e->starts_at->copy()->setTimezone($tz)->format('l j F Y, H:i') }}@if($venue) · {{ $venue->name }}@endif · {{ $site->name }}</p>
<div class="card" id="state" data-url="{{ route('tk.state', [$site->code, $o->public_token]) }}" data-status="{{ $o->status }}">
@if($o->status === 'pending')
<p class="big">Waiting for your payment…</p>
<p>@if($o->provider === 'mpesa')Check your phone and enter your M-Pesa PIN to pay {{ $currency }} {{ number_format($o->total_cents / 100, 2) }}.@else Finish the card payment on Pesapal's page. This page updates by itself when it is confirmed.@endif</p>
<p class="muted">Your tickets are held until {{ $o->expires_at?->copy()->setTimezone($tz)->format('H:i') }}. Keep this page open, or come back to this link.</p>
@elseif(in_array($o->status, ['paid', 'refunded'], true))
@if($o->status === 'refunded')<p class="err">This order was refunded. The tickets below no longer work.</p>@else<p class="ok">You are booked. {{ $tickets->count() }} {{ $tickets->count() === 1 ? 'ticket' : 'tickets' }} for {{ $o->buyer_name }}.</p><p class="muted">Show a QR code at the entrance. Keep this link: anyone who has it can use your tickets.</p>@endif
@elseif($o->status === 'late_paid')
<p class="err">Your payment arrived after the hold ran out and the tickets were gone. Please contact {{ $site->name }}: your money will be refunded.</p><p class="muted">Order {{ $o->number }}</p>
@else
<p class="err">{{ $o->failure ?: 'This order was not paid.' }}</p><p><a href="{{ route('tk.form', [$site->code, $e->id]) }}">Start again</a></p>
@endif
<p class="muted" style="font-size:13px">Order {{ $o->number }}</p></div>
@foreach($tickets as $t)
<div class="tk {{ $o->status === 'refunded' ? 'void' : '' }}" style="{{ $o->status === 'refunded' ? 'opacity:.45' : '' }}"><b>{{ $types[$t->ticket_type_id] ?? 'Ticket' }}</b> · {{ $t->holder_name }}<div class="qr" data-code="{{ $t->code }}"></div><div class="code">{{ $t->code }}</div></div>
@endforeach
@if($tickets->isNotEmpty())<script src="{{ asset('js/bo-qr.js') }}"></script><script>document.querySelectorAll('.qr').forEach(function(el){el.innerHTML=window.mentorQR(el.dataset.code,180)||el.dataset.code;});</script>@endif
@if($o->status === 'pending')<script>(function(){var el=document.getElementById('state'),n=0;(function poll(){if(++n>200)return;setTimeout(function(){fetch(el.dataset.url,{headers:{Accept:'application/json'},cache:'no-store'}).then(function(r){return r.json()}).then(function(j){if(j.status!==el.dataset.status){location.reload()}else{poll()}}).catch(poll)},3000)})()})();</script>@endif
</main></body></html>
