@extends('layouts.app')
@section('title', $e->number)
@section('content')
@php($m = fn($c) => number_format($c / 100, 2))
@php($local = $e->starts_at->copy()->setTimezone($tz))
@php($localEnd = $e->ends_at->copy()->setTimezone($tz))
@php($open = in_array($e->status, ['enquiry', 'quoted']))
<h1>{{ $e->number }} · {{ $e->name }}</h1>
<p class="sub"><span class="badge {{ in_array($e->status, ['confirmed', 'completed', 'invoiced']) ? 'ok' : ($e->status === 'quoted' ? 'warn' : 'off') }}">{{ \App\Services\EventService::STATUSES[$e->status] }}</span> · {{ \App\Services\EventService::KINDS[$e->kind] }} · {{ $venue->name ?? '' }} · {{ $local->format('D d M Y H:i') }}–{{ $localEnd->format('H:i') }} ({{ $tz }}) · {{ $e->guests_final ?: ($e->guests_guaranteed ?: $e->guests_expected) }} guests · <a href="{{ route('customers.show', $customer) }}">{{ $customer->display_name }}</a>@if($e->corporate_account_id) · balance to corporate account @endif</p>
<p><a class="btn {{ $e->is_ticketed ? 'primary' : '' }}" href="{{ route('bq.tickets', $e) }}">🎟 Tickets &amp; entrance @if($e->is_ticketed)· on @endif</a></p>
@if(session('ok'))<div class="card ok">{{ session('ok') }}</div>@endif
@if($errors->has('form'))<div class="card err">{{ $errors->first('form') }}</div>@endif
@if($e->cancel_reason)<div class="card">Cancelled: {{ $e->cancel_reason }}</div>@endif
@if($e->deposit_waived_reason)<div class="card warn">Deposit waived: {{ $e->deposit_waived_reason }}</div>@endif
@if($e->dietary_notes || $e->notes)<div class="card">@if($e->dietary_notes)<p><strong>Dietary:</strong> {{ $e->dietary_notes }}</p>@endif @if($e->notes)<p>{{ $e->notes }}</p>@endif</div>@endif

<div class="card"><h3 style="margin-top:0">Quotation lines</h3>
<table><thead><tr><th>Description</th><th class="n">Qty</th><th class="n">Price</th><th class="n">VAT %</th><th class="n">Net</th><th class="n">VAT</th>@if($can && $open)<th></th>@endif</tr></thead><tbody>
@foreach($lines as $i => $l)@php($t = $totals['lines'][$i])
<tr><td>{{ $l->description }}@if($l->per_guest) <span class="badge off">per guest</span>@endif</td><td class="n">{{ rtrim(rtrim(number_format($t['qty'], 2), '0'), '.') }}</td><td class="n">{{ $m($l->unit_price_cents) }}</td><td class="n">{{ $l->tax_bp / 100 }}</td><td class="n">{{ $m($t['net_cents']) }}</td><td class="n">{{ $m($t['tax_cents']) }}</td>
@if($can && $open)<td><form method="post" action="{{ route('bq.line.delete', $l) }}">@csrf<button class="btn">Remove</button></form></td>@endif</tr>@endforeach
<tr><th colspan="4" class="n">Total</th><th class="n">{{ $m($totals['subtotal']) }}</th><th class="n">{{ $m($totals['tax']) }}</th>@if($can && $open)<th></th>@endif</tr>
<tr><th colspan="4" class="n">Including VAT</th><th class="n" colspan="2">{{ $m($totals['total']) }}</th>@if($can && $open)<th></th>@endif</tr></tbody></table>
@if($can && $open)
<form method="post" action="{{ route('bq.event.line', $e) }}" class="row mt" style="gap:8px;flex-wrap:wrap;align-items:end">@csrf
<div><label>Add a package</label><select name="package_id"><option value="">—</option>@foreach($packages as $p)<option value="{{ $p->id }}">{{ $p->name }} ({{ $m($p->unit_price_cents) }}{{ $p->per_guest ? ' a guest' : '' }})</option>@endforeach</select></div>
<div style="width:80px"><label>Qty</label><input type="text" name="qty" value="1"></div><div><button class="btn">Add package</button></div></form>
<form method="post" action="{{ route('bq.event.line', $e) }}" class="row mt" style="gap:8px;flex-wrap:wrap;align-items:end">@csrf
<div style="width:140px"><label>Kind</label><select name="kind"><option value="menu">Menu</option><option value="venue">Venue</option><option value="service">Service</option><option value="other">Other</option></select></div>
<div style="width:260px"><label>Description</label><input type="text" name="description" maxlength="200" required></div>
<div style="width:90px"><label>Qty</label><input type="text" name="qty" value="1"></div>
<div style="width:110px"><label>Unit price</label><input type="text" name="unit_price" required></div>
<div style="width:80px"><label>VAT %</label><input type="text" name="tax_rate" value="{{ $defaultTax }}"></div>
<div><label style="font-weight:400"><input type="checkbox" name="per_guest" value="1"> per guest</label></div><div><button class="btn">Add line</button></div></form>
@if($e->status === 'quoted')<p class="muted">Changing a line withdraws the quotation below.</p>@endif
@endif</div>

@if($can)
<div class="card"><h3 style="margin-top:0">Next step</h3><div class="row" style="gap:16px;flex-wrap:wrap;align-items:flex-start">
@if($open)
<form method="post" action="{{ route('bq.event.quote', $e) }}" class="row" style="gap:8px;align-items:end">@csrf<div style="width:100px"><label>Valid days</label><input type="number" name="valid_days" min="1" max="90" placeholder="{{ \App\Services\BookingService::setting('bq_quote_days') }}"></div><button class="btn primary">{{ $e->status === 'quoted' ? 'Issue a new quotation' : 'Issue quotation' }}</button></form>
<a class="btn" href="{{ route('bq.event.edit', $e) }}">Edit event</a>
@endif
@if($e->status === 'quoted')
<form method="post" action="{{ route('bq.event.confirm', $e) }}" class="row" style="gap:8px;align-items:end">@csrf
@if($fin)<div style="width:260px"><label>Waive the deposit (reason)</label><input type="text" name="waive_reason" maxlength="255"></div>@endif<button class="btn primary">Customer accepts: confirm</button></form>
@endif
@if($e->status === 'confirmed')
<form method="post" action="{{ route('bq.event.complete', $e) }}" class="row" style="gap:8px;align-items:end">@csrf<div style="width:140px"><label>Guests counted</label><input type="number" name="guests_final" min="1" required></div><button class="btn primary">Event took place: complete</button></form>
@endif
@if(in_array($e->status, ['enquiry', 'quoted', 'confirmed']))
<form method="post" action="{{ route('bq.event.cancel', $e) }}" class="row" style="gap:8px;flex-wrap:wrap;align-items:end">@csrf<div style="width:220px"><label>Reason</label><input type="text" name="reason" maxlength="255" required></div>
@if($held > 0)<div><label>The {{ $m($held) }} held</label><select name="deposit"><option value="">Choose…</option><option value="refund">Refund it</option><option value="forfeit">Keep it</option></select></div>
<div><label>Refund from</label><select name="financial_account_id"><option value="">—</option>@foreach($accounts as $a)<option value="{{ $a->id }}">{{ $a->name }}</option>@endforeach</select></div>@endif
<button class="btn">Cancel the event</button></form>
@endif
@if($e->status === 'completed' && $fin)
<form method="post" action="{{ route('bq.event.invoice', $e) }}">@csrf<button class="btn primary">Issue the invoice</button></form>
@endif
</div></div>
@endif

@if($e->status === 'confirmed' && $can)
<div class="row" style="gap:12px;flex-wrap:wrap;align-items:flex-start">
<form method="post" action="{{ route('bq.event.reschedule', $e) }}" class="card" style="flex:1;min-width:300px">@csrf<h3 style="margin-top:0">Move it</h3>
<div class="row" style="gap:8px;flex-wrap:wrap"><div style="width:200px"><label>Venue</label><select name="venue_id">@foreach($venues as $v)<option value="{{ $v->id }}" {{ $v->id === $e->venue_id ? 'selected' : '' }}>{{ $v->name }}</option>@endforeach</select></div>
<div style="width:150px"><label>Date</label><input type="date" name="date" value="{{ $local->format('Y-m-d') }}"></div><div style="width:100px"><label>Starts</label><input type="time" name="start_time" value="{{ $local->format('H:i') }}"></div><div style="width:100px"><label>Ends</label><input type="time" name="end_time" value="{{ $localEnd->format('H:i') }}"></div>
<div style="width:100%"><label>Reason</label><input type="text" name="reason" maxlength="255" required></div></div><input type="hidden" name="site_id" value="{{ $e->site_id }}"><p class="mt"><button class="btn">Move</button></p></form>
<form method="post" action="{{ route('bq.event.amend', $e) }}" class="card" style="flex:1;min-width:300px">@csrf<h3 style="margin-top:0">Amend</h3>
<label>Guaranteed guests (up only)</label><input type="number" name="guests_guaranteed" value="{{ $e->guests_guaranteed }}"><label>Dietary notes</label><input type="text" name="dietary_notes" value="{{ $e->dietary_notes }}" maxlength="500"><label>Notes</label><input type="text" name="notes" value="{{ $e->notes }}" maxlength="500"><p class="mt"><button class="btn">Save</button></p></form></div>
@endif

<div class="card"><h3 style="margin-top:0">Quotations</h3>
@forelse($quotes as $q)<p><strong>Version {{ $q->version }}</strong> · {{ ucfirst($q->status) }} · {{ $q->guests }} guests · total {{ $m($q->total_cents) }} · valid until {{ $q->valid_until->toDateString() }} @include('documents._print', ['type' => 'event_quote', 'id' => $q->id])</p>@empty<p class="muted">None issued yet.</p>@endforelse
@if($e->deposit_required_cents)<p>Deposit required: <strong>{{ $m($e->deposit_required_cents) }}</strong></p>@endif</div>

<div class="card"><h3 style="margin-top:0">Money held: {{ $m($held) }}</h3>
<table class="nodt"><tr><th>When (UTC)</th><th>Type</th><th>Reference / reason</th><th class="n">Amount</th><th></th></tr>
@foreach($ledger as $l)<tr><td>{{ $l->created_at->format('Y-m-d H:i') }}</td><td>{{ ucfirst($l->type) }}</td><td>{{ $l->reference ?: $l->reason }}</td><td class="n">{{ $m($l->amount_cents) }}</td>
<td>@if($fin && in_array($l->type, ['deposit', 'payment', 'refund']) && $e->status !== 'invoiced' && ! $ledger->contains('reverses_id', $l->id))<form method="post" action="{{ route('bq.ledger.reverse', $l) }}" style="display:flex;gap:4px">@csrf<input type="text" name="reason" placeholder="Reason" required style="width:120px"><button class="btn">Reverse</button></form>@endif</td></tr>@endforeach</table>
@if($fin && in_array($e->status, ['quoted', 'confirmed', 'completed']) && $quote)
<div class="row" style="gap:12px;flex-wrap:wrap;align-items:flex-start;margin-top:12px">
<form method="post" action="{{ route('bq.event.receive', $e) }}" class="card" style="flex:1;min-width:280px">@csrf<input type="hidden" name="key" value="{{ \Illuminate\Support\Str::uuid() }}"><h3 style="margin-top:0">Take money</h3>
<label>Type</label><select name="kind"><option value="deposit">Deposit</option><option value="payment">Payment</option></select><label>Amount</label><input type="text" name="amount" required><label>Paid into</label><select name="financial_account_id" required>@foreach($accounts as $a)<option value="{{ $a->id }}">{{ $a->name }}</option>@endforeach</select><label>Reference</label><input type="text" name="reference" maxlength="80" required><p class="mt"><button class="btn primary">Record</button></p></form>
@if($held > 0)<form method="post" action="{{ route('bq.event.refund', $e) }}" class="card" style="flex:1;min-width:280px">@csrf<input type="hidden" name="key" value="{{ \Illuminate\Support\Str::uuid() }}"><h3 style="margin-top:0">Refund</h3>
<label>Amount</label><input type="text" name="amount" required><label>Paid from</label><select name="financial_account_id" required>@foreach($accounts as $a)<option value="{{ $a->id }}">{{ $a->name }}</option>@endforeach</select><label>Reason</label><input type="text" name="reason" maxlength="255" required><p class="mt"><button class="btn">Refund</button></p></form>@endif</div>
@endif</div>

@if($invoice)<div class="card"><h3 style="margin-top:0">Invoice {{ $invoice->number }}</h3><p>{{ $m($invoice->total_cents) }} for {{ $invoice->guests_billed }} guests · deposits applied {{ $m($invoice->deposits_applied_cents) }}@if($invoice->charged_to_account_cents) · charged to account {{ $m($invoice->charged_to_account_cents) }}@endif</p><a class="btn" href="{{ route('bq.invoice', $e) }}">Open invoice</a> @include('documents._print', ['type' => 'event_invoice', 'id' => $invoice->id])</div>@endif
@if($sales && $sales->n)<div class="card"><h3 style="margin-top:0">Rung at the tills for this event</h3><p>{{ $sales->n }} orders, {{ $m($sales->total) }}. These are till sales (drinks, extras) and are not part of the invoice above.</p></div>@endif
<p><a href="{{ route('bq.events') }}">‹ All events</a></p>
@endsection
