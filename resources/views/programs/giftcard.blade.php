@extends('layouts.app')
@section('title', 'Gift card')
@section('content')
<h1>Card {{ $c->number }}</h1>
<p class="sub">{{ ucfirst($c->status) }}@if($c->expires_on) · expires {{ $c->expires_on->toDateString() }}@endif · balance <strong>{{ number_format($balance / 100, 2) }}</strong> {{ $c->currency }}@if($c->void_reason) · {{ $c->void_reason }}@endif</p>
@if($errors->has('form'))<div class="card err">{{ $errors->first('form') }}</div>@endif
@if($can && $c->status === 'active')
<div class="row" style="gap:12px;flex-wrap:wrap;align-items:flex-start">
<form method="post" action="{{ route('programs.card.load', $c) }}" class="card" style="flex:1;min-width:240px">@csrf<h3 style="margin-top:0">Top up</h3><label>Amount</label><input type="text" name="amount" required><label>Paid by</label><input type="text" name="tender" value="cash" required><p class="mt"><button class="btn primary">Top up</button></p></form>
<form method="post" action="{{ route('programs.card.adjust', $c) }}" class="card" style="flex:1;min-width:240px">@csrf<h3 style="margin-top:0">Correct the balance</h3><label>Amount (+ or −)</label><input type="text" name="amount" required><label>Reason</label><input type="text" name="reason" maxlength="255" required><p class="mt"><button class="btn">Correct</button></p></form>
<form method="post" action="{{ route('programs.card.void', $c) }}" class="card" style="flex:1;min-width:240px">@csrf<h3 style="margin-top:0">Cancel the card</h3><label>Reason</label><input type="text" name="reason" maxlength="255" required><p class="muted">What is left on it is written off.</p><button class="btn">Cancel card</button></form></div>
@endif
<div class="card"><table><thead><tr><th>When</th><th>Type</th><th class="n">Amount</th><th>Order</th><th>Note</th></tr></thead><tbody>
@foreach($rows as $e)<tr><td>{{ substr((string) $e->created_at, 0, 16) }}</td><td>{{ $e->type }}</td><td class="n">{{ number_format($e->amount_cents / 100, 2) }}</td><td>{{ $e->order_ref }}</td><td>{{ $e->reason ?? $e->tender }}</td></tr>@endforeach</tbody></table></div>
@endsection
