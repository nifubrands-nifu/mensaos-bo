@extends('layouts.app')
@section('title', 'Not reported by the provider')
@section('content')
<h1>POS payments the provider has not reported</h1>
<p class="sub">Payments of one POS payment type in a period that no imported statement line accounts for yet. They may simply not have settled, or be missing for real.</p>
<form method="get" class="card"><div class="row" style="gap:12px;flex-wrap:wrap;align-items:end">
<div><label>Site</label><select name="site">@foreach($sites as $s)<option value="{{ $s->id }}" {{ $s->id === $siteId ? 'selected' : '' }}>{{ $s->name }}</option>@endforeach</select></div>
<div><label>Payment type</label><input type="text" name="tender" value="{{ $tender }}" style="width:140px"></div>
<div><label>From</label><input type="date" name="from" value="{{ $from }}"></div><div><label>To</label><input type="date" name="to" value="{{ $to }}"></div><div><button class="btn">Show</button></div></div></form>
<div class="card"><table class="nodt"><tr><th>POS payment #</th><th>Order</th><th>Paid</th><th>Reference</th><th class="n">Amount</th></tr>
@foreach($rows as $r)<tr><td>{{ $r['id'] }}</td><td>#{{ $r['order'] }}</td><td>{{ $r['paid_at'] }}</td><td>{{ $r['reference'] }}</td><td class="n">{{ number_format($r['amount_cents']/100, 2) }}</td></tr>@endforeach</table>
@if(! $rows)<p class="muted">Every payment in this period is accounted for by an imported statement line.</p>@endif</div>
<p><a class="btn" href="{{ route('settlements.index') }}">Back to settlements</a></p>
@endsection
