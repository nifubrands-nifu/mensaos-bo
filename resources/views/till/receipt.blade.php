@extends('layouts.app')
@section('title','Receipt')
@section('content')
@php($m = fn($c) => number_format($c / 100, 2))
<p><a href="{{ $shift ? route('till.shift', $shift->id) : route('till.index') }}">← Back to the shift</a></p>
<div class="paper">
<div style="text-align:center"><b>{{ $site->name }}</b><br>Receipt #{{ $sale->pos_order_id }}<br><small class="muted">{{ $sale->closed_at?->format('j M Y H:i') }} UTC · {{ $sale->waiter }}@if($sale->table_label) · table {{ $sale->table_label }}@endif</small></div>
@if($kind === 'complimentary')<p style="text-align:center"><span class="tag comp">COMPLIMENTARY / ON THE HOUSE</span>@if($who)<br><small>{{ $who }}</small>@endif</p>
@elseif($kind === 'staff')<p style="text-align:center"><span class="tag staff">STAFF TO PAY</span><br><b>{{ $who ?: 'staff member' }}</b><br><small>This bill is settled to the staff member's account.</small></p>
@elseif($kind === 'voided')<p style="text-align:center"><span class="tag">VOIDED</span>@if($sale->void_reason)<br><small>{{ $sale->void_reason }}</small>@endif</p>@endif
<table style="margin-top:10px"><thead><tr><th style="text-align:left">Item</th><th class="n">Qty</th><th class="n">Price</th><th class="n">Amount</th></tr></thead><tbody>
@forelse($lines as $l)<tr><td>{{ $l->name }}@if(! empty($l->size)) <small class="muted">({{ $l->size }})</small>@endif</td><td class="n">{{ rtrim(rtrim(number_format((float) $l->qty, 2), '0'), '.') }}</td><td class="n">{{ $m($l->unit_cents) }}</td><td class="n {{ $kind === 'complimentary' ? 'zero' : '' }}">{{ $m($l->total_cents) }}</td></tr>@empty<tr><td colspan="4" class="muted">No lines reported.</td></tr>@endforelse
</tbody></table>
<table style="margin-top:10px"><tbody>
<tr class="tot"><td>Subtotal</td><td class="n">{{ $m($sale->subtotal_cents) }}</td></tr>
<tr><td>Discount</td><td class="n">{{ $sale->discount_cents ? '− ' : '' }}{{ $m($sale->discount_cents) }}</td></tr>
@if($sale->fee_cents)<tr><td>Service fee</td><td class="n">{{ $m($sale->fee_cents) }}</td></tr>@endif
<tr><td>Tax</td><td class="n">{{ $m($sale->tax_cents) }}</td></tr>
<tr class="tot"><td><b>Total</b></td><td class="n"><b>{{ $m($sale->total_cents) }}</b></td></tr>
@if($kind === 'complimentary')<tr><td><b>Payable (tallies as)</b></td><td class="n"><b>0.00</b></td></tr>@endif
</tbody></table>
<h4 style="margin-bottom:4px">Payments</h4><table><tbody>@forelse($payments as $p)<tr><td>{{ $p->tender_label ?: $p->method }}<br><small class="muted">{{ $p->paid_at?->format('H:i') }}@if($p->reference) · {{ $p->reference }}@endif</small></td><td class="n">{{ $m($p->amount_cents) }}@if($p->refunded_cents)<br><small>refunded {{ $m($p->refunded_cents) }}</small>@endif</td></tr>@empty<tr><td class="muted">No payments reported.</td></tr>@endforelse</tbody></table>
</div>
@endsection
