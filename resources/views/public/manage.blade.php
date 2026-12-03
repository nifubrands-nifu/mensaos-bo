<!doctype html>
<html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<meta name="robots" content="noindex,nofollow"><title>Your reservation — {{ $site->name }}</title>@include('public._style')@include('public._brand_head')</head>
<body><main>
@php($imgUrl = fn ($i) => route('book.image', [$site->code, $i->sha1]))
@include('public._brand_hero', ['title' => $site->name, 'hero_extra' => '<p>Your reservation</p>'])
@if(session('fresh'))<p class="ok">{{ $r->status === 'requested' ? 'Thank you. We have your request and will confirm it shortly.' : 'You are booked. We look forward to seeing you.' }}</p><p class="muted">Keep this page: the link is your way back to view or cancel the booking.</p>@endif
@if(session('ok') && ! session('fresh'))<p class="ok">{{ session('ok') }}</p>@endif
@if($errors->has('form'))<p class="err" role="alert">{{ $errors->first('form') }}</p>@endif
<div class="card"><div class="big">{{ $r->number }}</div>
<p>{{ $r->starts_at->copy()->setTimezone($tz)->format('l j F Y, H:i') }}<br>{{ $r->party_size }} {{ $r->party_size === 1 ? 'guest' : 'guests' }} · name: {{ $r->guest_name }}</p>
@if($r->table_label)<p><b>Table:</b> {{ $r->table_label }}</p>@endif
<p><b>Status:</b> {{ \App\Services\BookingService::STATUSES[$r->status] ?? $r->status }}</p>
@if($r->deposit_status !== 'none' && $r->deposit_cents > 0)
<p><b>Deposit:</b> {{ number_format($r->deposit_cents / 100, 2) }} — {{ \App\Services\ReservationDeposits::STATUSES[$r->deposit_status] ?? $r->deposit_status }}@if($r->deposit_status === 'due' && $r->deposit_due_at)<br>Please pay by {{ $r->deposit_due_at->copy()->setTimezone($tz)->format('l j F, H:i') }} or the table is released.@elseif($r->deposit_status === 'due')<br>We will tell you when to pay once your booking is confirmed.@endif
@if($r->deposit_status === 'due' && $s['deposit_instructions'])<br>{{ $s['deposit_instructions'] }} (quote {{ $r->number }})@endif</p>
@endif
@if(in_array($r->status, ['requested','confirmed'], true))
<form method="post" action="{{ route('book.cancel', [$site->code, $r->number, $token]) }}" onsubmit="return confirm('Cancel this reservation?')">@csrf<button class="btn quiet">Cancel reservation</button></form>
<p class="muted" style="font-size:13px">You can cancel online until {{ $s['cancel_cutoff_min'] }} minutes before your time. To change the time or party size, cancel and book again, or call us.</p>
@endif</div>
</main></body></html>
