@extends('layouts.app')
@section('title', 'Tickets · '.$e->number)
@section('content')
@php($m = fn ($c) => number_format($c / 100, 2))
@php($local = fn ($d) => $d?->copy()->setTimezone($tz))
<div class="toolbar"><div><h1>Tickets &amp; entrance</h1><p class="sub" style="margin:0"><a href="{{ route('bq.event', $e) }}">{{ $e->number }} · {{ $e->name }}</a> · {{ $local($e->starts_at)->format('D j M Y, H:i') }} · {{ $venue?->name }}</p></div>
<div class="pills"><a class="btn" href="{{ route('bq.event', $e) }}">Back to the event</a>@if($e->is_ticketed)<a class="btn primary" href="{{ route('bq.gate', $e) }}">Open the gate</a>@endif</div></div>
@if(session('ok'))<div class="flash ok">{{ session('ok') }}</div>@endif
@if($errors->any())<div class="flash bad">{{ $errors->first() }}</div>@endif
@if(! $e->is_ticketed)
<div class="card"><h3 style="margin-top:0">Sell entrance tickets for this event</h3><p class="muted">Set ticket types with a price and a capacity, sell at the counter, print tickets with a QR code, and check people in at the gate. Money goes into one of your accounts.</p>
@if($can)<form method="post" action="{{ route('bq.tickets.enable', $e) }}">@csrf<input type="hidden" name="on" value="1"><button class="btn primary">Turn ticketing on</button></form>@endif</div>
@else
<div class="kpis"><div class="kpi"><div><small>Tickets sold</small><b>{{ $s['sold'] }}</b><small>of {{ $s['capacity'] }}</small></div><i>🎟</i></div><div class="kpi ok"><div><small>Admitted</small><b>{{ $s['admitted'] }}</b><small>{{ $s['sold'] - $s['admitted'] }} still to come</small></div><i>✓</i></div>
<div class="kpi"><div><small>Ticket income</small><b>{{ $m($s['revenue_cents']) }}</b></div><i>＄</i></div></div>
<div class="row" style="gap:16px;flex-wrap:wrap;align-items:flex-start">
<div style="flex:2;min-width:320px">
<div class="card"><h3 style="margin-top:0">Ticket types</h3>
<table class="nodt"><thead><tr><th>Name</th><th class="n">Price</th><th class="n">Sold</th><th class="n">Left</th><th>On sale</th><th></th></tr></thead><tbody>
@foreach($s['types'] as $row)@php($t = $row['type'])<tr><td><b>{{ $t->name }}</b>@unless($t->is_active) <span class="chip mute">off</span>@endunless</td><td class="n">{{ $t->price_cents ? $m($t->price_cents) : 'Free' }}</td><td class="n">{{ $row['sold'] }} / {{ $t->capacity }}</td><td class="n">@if($row['left'] <= 0)<span class="chip bad">Sold out</span>@else{{ $row['left'] }}@endif</td>
<td><small class="muted">@if($t->sales_start || $t->sales_end){{ $local($t->sales_start)?->format('j M H:i') ?? 'now' }} → {{ $local($t->sales_end)?->format('j M H:i') ?? 'the event' }}@else Always @endif</small></td>
<td>@if($can)<details><summary class="btn" style="list-style:none;display:inline-block;cursor:pointer">Edit</summary>
<form method="post" action="{{ route('bq.tickets.type', $e) }}" class="row" style="gap:6px;flex-wrap:wrap;margin-top:8px">@csrf<input type="hidden" name="id" value="{{ $t->id }}">
<input type="text" name="name" value="{{ $t->name }}" maxlength="80" style="width:130px"><input type="text" name="price" value="{{ $t->price_cents ? number_format($t->price_cents / 100, 2, '.', '') : '' }}" placeholder="Price" style="width:90px" {{ $row['sold'] > 0 ? 'readonly' : '' }}><input type="number" name="capacity" value="{{ $t->capacity }}" min="{{ max(1, $row['sold']) }}" style="width:90px">
<select name="is_active" style="width:auto"><option value="1" {{ $t->is_active ? 'selected' : '' }}>On sale</option><option value="0" {{ ! $t->is_active ? 'selected' : '' }}>Off</option></select><button class="btn">Save</button></form></details>@endif</td></tr>@endforeach</tbody></table>
@if(empty($s['types']))<p class="muted">No ticket types yet. Add one below.</p>@endif
@if($can)<form method="post" action="{{ route('bq.tickets.type', $e) }}" class="row" style="gap:8px;flex-wrap:wrap;align-items:flex-end;margin-top:12px">@csrf
<div><label>New ticket type</label><input type="text" name="name" maxlength="80" required placeholder="General"></div><div style="width:110px"><label>Price (0 = free)</label><input type="text" name="price" placeholder="0.00"></div><div style="width:100px"><label>Capacity</label><input type="number" name="capacity" min="1" required value="100"></div>
<div style="width:100px"><label>Max per order</label><input type="number" name="per_order_max" min="1" value="10"></div><div><label>Sales open (site time)</label><input type="datetime-local" name="sales_start"></div><div><label>Sales close</label><input type="datetime-local" name="sales_end"></div><div><button class="btn primary">Add</button></div></form>@endif</div>
<div class="card"><h3 style="margin-top:0">Sell online</h3>
@if($e->online_sales)<p><span class="chip ok">On</span> Buyers pay by {{ implode(' or ', $onlineMethods) ?: 'no method yet: set up M-Pesa or card payments' }}. Page: <a href="{{ route('tk.form', [$site->code, $e->id]) }}" target="_blank" rel="noopener">{{ route('tk.form', [$site->code, $e->id]) }}</a></p>@else<p class="muted">Give buyers a public page to pick tickets and pay by M-Pesa (STK push) or card (Pesapal). Unpaid orders hold their tickets for a few minutes.</p>@endif
@if($can)<form method="post" action="{{ route('bq.tickets.online', $e) }}" class="row" style="gap:8px;flex-wrap:wrap;align-items:end">@csrf<input type="hidden" name="on" value="{{ $e->online_sales ? 0 : 1 }}">
@unless($e->online_sales)<div><label>Record online money in</label><select name="online_account_id">@foreach($accounts as $a)<option value="{{ $a->id }}" {{ (int) $e->online_account_id === $a->id ? 'selected' : '' }}>{{ $a->name }}</option>@endforeach</select></div>@endunless
<div><button class="btn {{ $e->online_sales ? '' : 'primary' }}">{{ $e->online_sales ? 'Turn the online page off' : 'Turn the online page on' }}</button></div></form>@endif</div>
<div class="card"><h3 style="margin-top:0">Orders</h3>
<table class="nodt"><thead><tr><th>Order</th><th>Buyer</th><th class="n">Tickets</th><th class="n">Total</th><th>Paid by</th><th>Status</th><th></th></tr></thead><tbody>
@foreach($orders as $o)<tr><td><a href="{{ route('bq.tickets.print', $o) }}">{{ $o->number }}</a><br><small class="muted">{{ $local($o->created_at)->format('j M H:i') }}</small></td><td>{{ $o->buyer_name }}</td><td class="n">{{ $ticketCounts[$o->id] ?? 0 }}</td><td class="n">{{ $m($o->total_cents) }}</td><td>{{ $methods[$o->method] ?? 'Free' }}@if($o->reference)<br><small class="muted">{{ $o->reference }}</small>@endif</td>
<td><span class="chip {{ $o->status === 'paid' ? 'ok' : ($o->status === 'pending' ? 'mute' : 'bad') }}">{{ $o->status === 'late_paid' ? 'paid late: refund' : $o->status }}</span>@if($o->channel === 'online')<br><small class="muted">online · {{ $o->provider === 'pesapal' ? 'card' : 'M-Pesa' }}</small>@endif @if($o->failure && $o->status !== 'paid')<br><small class="muted">{{ $o->failure }}</small>@endif</td>
<td><a class="btn" href="{{ route('bq.tickets.print', $o) }}">Print</a>@if($fin && in_array($o->status, ['paid', 'late_paid'], true))<details style="display:inline-block"><summary class="btn" style="list-style:none;cursor:pointer">Refund</summary><form method="post" action="{{ route('bq.tickets.refund', $o) }}" class="row" style="gap:6px;margin-top:6px">@csrf<input type="text" name="reason" required maxlength="255" placeholder="Reason" style="width:150px"><button class="btn">Refund {{ $m($o->total_cents) }}</button></form></details>@endif</td></tr>@endforeach</tbody></table>
@if($orders->isEmpty())<p class="muted">Nothing sold yet.</p>@endif</div></div>
@if($can)
<div style="flex:1;min-width:300px"><form method="post" action="{{ route('bq.tickets.sell', $e) }}" class="card">@csrf<input type="hidden" name="key" value="{{ $key }}"><h3 style="margin-top:0">Sell at the counter</h3>
@foreach($s['types'] as $row)@php($t = $row['type'])@if($t->is_active)<div class="row" style="align-items:center;gap:10px;margin-bottom:8px"><div style="flex:1"><b>{{ $t->name }}</b><br><small class="muted">{{ $t->price_cents ? $m($t->price_cents) : 'Free' }} · {{ max(0, $row['left']) }} left</small></div><input type="number" name="qty[{{ $t->id }}]" min="0" max="{{ min($t->per_order_max, max(0, $row['left'])) }}" value="0" style="width:80px" {{ $row['left'] <= 0 ? 'disabled' : '' }}></div>@endif @endforeach
<label>Buyer</label><input type="text" name="buyer_name" maxlength="100" placeholder="Walk-up guest"><div class="row"><div><label>Phone</label><input type="text" name="phone" maxlength="40"></div><div><label>Email</label><input type="email" name="email" maxlength="120"></div></div>
<div class="row"><div><label>Paid by</label><select name="method">@foreach($methods as $k => $l)<option value="{{ $k }}">{{ $l }}</option>@endforeach</select></div><div><label>Reference (not for cash)</label><input type="text" name="reference" maxlength="80" placeholder="e.g. M-Pesa code"></div></div>
<label>Into account (not needed for free tickets)</label><select name="financial_account_id"><option value="">Choose…</option>@foreach($accounts as $a)<option value="{{ $a->id }}">{{ $a->name }}</option>@endforeach</select>
<p style="margin-bottom:0"><button class="btn primary">Take payment and print</button></p></form></div>
@endif</div>
@endif
@endsection
