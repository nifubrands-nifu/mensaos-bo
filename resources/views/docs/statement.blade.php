@extends('layouts.app')
@section('title', 'Supplier statement')
@section('content')
<h1>Supplier statement</h1>
<p class="sub">What we owe a supplier: invoices add, returns (credits) and payments made take away. Only the sites you can see are counted.</p>
<form method="get" class="card"><div class="row" style="gap:12px;flex-wrap:wrap;align-items:end"><div><label>Supplier</label><select name="supplier"><option value="">Choose…</option>@foreach($suppliers as $s)<option value="{{ $s->id }}" {{ $sup && $sup->id === $s->id ? 'selected' : '' }}>{{ $s->name }}</option>@endforeach</select></div>
<div><label>From</label><input type="date" name="from" value="{{ $from }}"></div><div><label>To</label><input type="date" name="to" value="{{ $to }}"></div><div><button class="btn">Show</button> @if($sup)<a class="btn" href="{{ route('docs.statement', ['supplier' => $sup->id, 'from' => $from, 'to' => $to, 'csv' => 1]) }}">CSV</a>@endif</div></div></form>
@if($st)<div class="card"><table><thead><tr><th>Date</th><th>Reference</th><th>Note</th><th class="n">Amount</th><th class="n">Balance</th></tr></thead><tbody>
<tr><td></td><td><b>Opening balance</b></td><td></td><td></td><td class="n">{{ number_format($st['opening'] / 100, 2) }}</td></tr>
@foreach($st['rows'] as $r)<tr><td>{{ $r['date'] }}</td><td>{{ $r['ref'] }}</td><td>{{ $r['note'] }}</td><td class="n">{{ number_format($r['delta'] / 100, 2) }}</td><td class="n">{{ number_format($r['balance'] / 100, 2) }}</td></tr>@endforeach
<tr><td></td><td><b>Closing balance</b></td><td></td><td></td><td class="n"><b>{{ number_format($st['closing'] / 100, 2) }}</b></td></tr></tbody></table></div>@endif
@endsection
