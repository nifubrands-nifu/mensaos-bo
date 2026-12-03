@extends('layouts.app')
@section('title', $title.' statement')
@section('content')
@php($m = fn($c) => number_format($c/100, 2))
<h1>{{ $title }} <span class="muted" style="font-size:16px">statement</span></h1><p class="sub">Balance (charged less repaid): <b>{{ $m($balance) }}</b>. <a href="{{ route('house.index') }}">Back to house accounts</a></p>
<div class="card" style="overflow-x:auto"><table><tr><th>When</th><th>Site</th><th>Type</th><th>Order</th><th>Method</th><th>Note</th><th class="n">Amount</th><th class="n">Balance</th></tr>
@forelse($entries as $e)<tr><td>{{ $e->occurred_at?->format('Y-m-d H:i') }}</td><td>{{ $sites[$e->site_id] ?? '' }}</td><td>{{ $e->type === 'charge' ? 'Charge' : 'Repayment' }}</td><td>{{ $e->pos_order_id ? '#'.$e->pos_order_id : '' }}</td><td>{{ $e->method }}</td><td>{{ $e->note }}</td>
<td class="n">{{ $e->type === 'charge' ? '+' : '−' }}{{ $m($e->amount_cents) }}</td><td class="n">{{ $m($e->running) }}</td></tr>@empty<tr><td colspan="8" class="muted">No entries yet.</td></tr>@endforelse</table></div>
@endsection
