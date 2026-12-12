@extends('layouts.app')
@section('title', 'Reservation requests')
@section('content')
@include('banqueting._desk_nav')
<div class="toolbar"><div><h1>Reservation requests</h1><p class="sub" style="margin:0">Guests waiting for a yes or no. Accepting books the table and sends the guest a confirmation; declining needs a reason and tells the guest.</p></div></div>
@if(session('ok'))<div class="flash ok">{{ session('ok') }}</div>@endif
@if($errors->any())<div class="flash bad" role="alert">{{ $errors->first() }}</div>@endif
@if($waiting->isEmpty())<div class="card"><p class="muted" style="margin:0">Nothing is waiting. New requests appear here when a guest books a party that needs approval, or when online bookings are not confirmed automatically.</p></div>@endif
<div style="display:grid;grid-template-columns:repeat(auto-fill,minmax(310px,1fr));gap:14px">
@foreach($waiting as $x)@php($tz = $tzMap[$x->site_id] ?: config('app.timezone'))@php($at = $x->starts_at->copy()->setTimezone($tz))
<div class="card" style="margin:0">
<div style="display:flex;justify-content:space-between;align-items:center"><span class="chip info">{{ $x->number }}</span><small class="muted">asked {{ $x->created_at?->diffForHumans() }}</small></div>
<h3 style="margin:8px 0 2px">{{ $x->guest_name }}</h3>
<p style="margin:0"><b>{{ $x->party_size }}</b> {{ $x->party_size === 1 ? 'guest' : 'guests' }} · <b>{{ $at->format('D j M Y') }}</b> at <b>{{ $at->format('H:i') }}</b></p>
<p class="muted" style="margin:2px 0">{{ $siteMap[$x->site_id] ?? '' }}@if($x->venue_id && isset($venueMap[$x->venue_id])) · {{ $venueMap[$x->venue_id] }}@endif · {{ $x->source }}</p>
<p style="margin:6px 0">@if($x->phone)☎ <a href="tel:{{ $x->phone }}">{{ $x->phone }}</a><br>@endif @if($x->email)✉ {{ $x->email }}@endif</p>
@if($x->notes)<p style="margin:6px 0;padding:8px;border-radius:8px;background:rgba(127,127,127,.12)">“{{ $x->notes }}”</p>@endif
@if($x->deposit_cents > 0)<p style="margin:6px 0"><span class="chip {{ $x->deposit_status === 'paid' ? 'ok' : 'warn' }}">Deposit {{ ($currencyMap[$x->site_id] ?? 'KES') }} {{ number_format($x->deposit_cents / 100, 2) }} · {{ str_replace('_', ' ', $x->deposit_status) }}</span></p>@endif
@if($can)<div style="display:flex;gap:8px;margin-top:10px;flex-wrap:wrap">
<form method="post" action="{{ route('bq.reservation.move', $x) }}">@csrf<input type="hidden" name="to" value="confirmed"><button class="btn primary">Accept</button></form>
<form method="post" action="{{ route('bq.reservation.move', $x) }}" style="display:flex;gap:6px;flex:1;min-width:200px">@csrf<input type="hidden" name="to" value="cancelled">
<select name="reason" required aria-label="Reason for declining"><option value="">Decline: reason…</option><option>We are fully booked at that time</option><option>We are closed at that time</option><option>The party is too large for us then</option><option>Please call us to arrange this</option></select><button class="btn">Decline</button></form></div>@endif
<p style="margin:8px 0 0"><a href="{{ route('bq.reservation', $x) }}">Open the full reservation</a></p></div>@endforeach</div>
@if($recent->isNotEmpty())<h3 style="margin-top:26px">Decided in the last 3 days</h3><div class="card"><table class="nodt"><thead><tr><th>Guest</th><th>When</th><th class="n">Party</th><th>Decision</th></tr></thead><tbody>
@foreach($recent as $x)@php($at = $x->starts_at->copy()->setTimezone($tzMap[$x->site_id] ?: config('app.timezone')))<tr><td><a href="{{ route('bq.reservation', $x) }}">{{ $x->guest_name }}</a> <span class="chip mute">{{ $x->number }}</span></td><td>{{ $at->format('D j M, H:i') }}</td><td class="n">{{ $x->party_size }}</td>
<td><span class="chip {{ $x->status === 'confirmed' ? 'ok' : 'bad' }}">{{ $x->status === 'confirmed' ? 'accepted' : 'declined' }}</span>@if($x->status === 'cancelled' && $x->cancel_reason) <small class="muted">{{ $x->cancel_reason }}</small>@endif</td></tr>@endforeach</tbody></table></div>@endif
<script>setTimeout(function(){if(!document.querySelector('select:focus'))location.reload();},60000);</script>
@endsection
