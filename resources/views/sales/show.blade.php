@extends('layouts.app')
@section('title','Sale')
@section('content')
@php($m = fn($c) => number_format($c/100,2))
<h1>Order #{{ $sale->pos_order_id }} <span class="badge {{ $sale->status==='voided' ? 'bad' : 'ok' }}">{{ $sale->status }}</span></h1>
<p class="sub">{{ $sale->site->name }} · {{ $sale->order_type }} · {{ $sale->waiter }} {{ $sale->table_label ? '· table '.$sale->table_label : '' }} · closed {{ $sale->closed_at?->format('Y-m-d H:i') }} UTC (business date {{ $sale->business_date?->toDateString() }}) @if($sale->config_version)· config v{{ $sale->config_version }}@endif @if($sale->void_reason)· void reason: {{ $sale->void_reason }}@endif</p>
<div class="card"><h2>Lines</h2><table><tr><th>Item</th><th class="n">Qty</th><th class="n">Price</th><th class="n">Total</th></tr>
@forelse($sale->lines ?? [] as $l)<tr><td>{{ $l['name'] ?? '' }}</td><td class="n">{{ $l['qty'] ?? '' }}</td><td class="n">{{ isset($l['unit_price_cents']) ? $m($l['unit_price_cents']) : '' }}</td><td class="n">{{ isset($l['total_cents']) ? $m($l['total_cents']) : '' }}</td></tr>@empty<tr><td colspan="4" class="muted">No line detail was sent.</td></tr>@endforelse</table>
<table class="mt" style="max-width:360px"><tr><td>Subtotal</td><td class="n">{{ $m($sale->subtotal_cents) }}</td></tr><tr><td>Discounts</td><td class="n">{{ $m($sale->discount_cents) }}</td></tr><tr><td>Service fee</td><td class="n">{{ $m($sale->fee_cents) }}</td></tr><tr><td>Tax</td><td class="n">{{ $m($sale->tax_cents) }}</td></tr><tr><th>Total {{ $sale->currency }}</th><th class="n">{{ $m($sale->total_cents) }}</th></tr></table></div>
<div class="card"><h2>Tenders</h2><table><tr><th>Tender</th><th>Paid at</th><th class="n">Amount</th><th class="n">Refunded</th></tr>
@forelse($payments as $p)<tr><td>{{ $p->tender_label ?: $p->method }}</td><td>{{ $p->paid_at?->format('Y-m-d H:i') }}</td><td class="n">{{ $m($p->amount_cents) }}</td><td class="n">{{ $m($p->refunded_cents) }}</td></tr>@empty<tr><td colspan="4" class="muted">No payments reported.</td></tr>@endforelse</table></div>
<a class="btn" href="{{ route('sales.register') }}">Back to the register</a>
@endsection
