@extends('layouts.app')
@section('title','Reports')
@section('content')
@php $m = fn($c) => number_format($c/100,2); @endphp
<h1>Quick reports</h1><p class="sub">Basis: closed sales by <b>business date</b> (close time in the site's timezone). Voided sales are listed apart. Each currency is shown on its own; amounts are never added across currencies.</p>
@include('sales._tabs', ['active' => 'quick'])
<form class="card" method="get"><div class="row"><div><label>From</label><input type="date" name="from" value="{{ $from }}"></div><div><label>To</label><input type="date" name="to" value="{{ $to }}"></div>
<div><label>Site</label><select name="site_id"><option value="">All</option>@foreach($sites as $s)<option value="{{ $s->id }}" {{ $siteId == $s->id ? 'selected' : '' }}>{{ $s->name }}</option>@endforeach</select></div><button class="btn primary">Show</button></div></form>
@if($exceptions)<div class="flash bad">{{ $exceptions }} POS event(s) in the last 7 days were ignored or failed. Check the audit and site status.</div>@endif
@php
$cur = $daily->pluck('currency')->filter()->countBy()->sortDesc()->keys()->first();
$byDay = $daily->where('currency', $cur)->groupBy(fn ($d) => \Illuminate\Support\Carbon::parse($d->d)->toDateString())->map(fn ($g) => $g->sum('total') / 100)->sortKeys();
$tn = $tender->where('currency', $cur); $ty = $byType->where('currency', $cur); $cs = $byCashier->where('currency', $cur)->sortByDesc('total')->take(8);
@endphp
<div class="chart-row">
@include('partials.chart', ['title' => 'Sales by day', 'type' => 'line', 'labels' => $byDay->keys()->map(fn ($d) => substr($d, 5))->all(), 'values' => $byDay->values()->all(), 'fmt' => 'money', 'cur' => $cur])
@include('partials.chart', ['title' => 'By tender', 'type' => 'donut', 'labels' => $tn->pluck('k')->all(), 'values' => $tn->map(fn ($t) => $t->total / 100)->values()->all(), 'fmt' => 'money', 'cur' => $cur])
@include('partials.chart', ['title' => 'By order type', 'type' => 'bar', 'labels' => $ty->pluck('k')->all(), 'values' => $ty->map(fn ($t) => $t->total / 100)->values()->all(), 'fmt' => 'money', 'cur' => $cur])
@include('partials.chart', ['title' => 'Top servers', 'type' => 'hbar', 'labels' => $cs->pluck('k')->values()->all(), 'values' => $cs->map(fn ($t) => $t->total / 100)->values()->all(), 'fmt' => 'money', 'cur' => $cur])
</div>
<div class="card"><h2>Daily sales</h2><table><tr><th>Date</th><th>Site</th><th>Cur.</th><th class="n">Sales</th><th class="n">Total</th><th class="n">Discounts</th><th class="n">Service fee</th><th class="n">Tax</th><th class="n">Refunds</th></tr>
@forelse($daily as $d)<tr><td>{{ \Illuminate\Support\Carbon::parse($d->d)->toDateString() }}</td><td>{{ $sites->firstWhere('id',$d->site_id)?->code }}</td><td>{{ $d->currency }}</td><td class="n">{{ $d->n }}</td><td class="n">{{ $m($d->total) }}</td><td class="n">{{ $m($d->disc) }}</td><td class="n">{{ $m($d->fee) }}</td><td class="n">{{ $m($d->tax) }}</td><td class="n">{{ $m($d->refunds) }}</td></tr>@empty<tr><td colspan="9" class="muted">No sales in this period.</td></tr>@endforelse</table></div>
<div class="grid">
<div class="card"><h2>By tender</h2><table><tr><th>Tender</th><th>Cur.</th><th class="n">Count</th><th class="n">Taken</th><th class="n">Refunded</th></tr>@forelse($tender as $t)<tr><td>{{ $t->k }}</td><td>{{ $t->currency }}</td><td class="n">{{ $t->n }}</td><td class="n">{{ $m($t->total) }}</td><td class="n">{{ $m($t->refunds) }}</td></tr>@empty<tr><td colspan="5" class="muted">—</td></tr>@endforelse</table></div>
<div class="card"><h2>By order type</h2><table><tr><th>Type</th><th>Cur.</th><th class="n">Sales</th><th class="n">Total</th></tr>@foreach($byType as $t)<tr><td>{{ $t->k }}</td><td>{{ $t->currency }}</td><td class="n">{{ $t->n }}</td><td class="n">{{ $m($t->total) }}</td></tr>@endforeach</table></div>
<div class="card"><h2>By server</h2><table><tr><th>Server</th><th>Cur.</th><th class="n">Sales</th><th class="n">Total</th></tr>@foreach($byCashier as $t)<tr><td>{{ $t->k }}</td><td>{{ $t->currency }}</td><td class="n">{{ $t->n }}</td><td class="n">{{ $m($t->total) }}</td></tr>@endforeach</table></div>
<div class="card"><h2>Voids by reason</h2><table><tr><th>Reason</th><th class="n">Orders</th></tr>@forelse($voids as $v)<tr><td>{{ $v->k }}</td><td class="n">{{ $v->n }}</td></tr>@empty<tr><td colspan="2" class="muted">None.</td></tr>@endforelse</table></div></div>
<div class="card"><h2>Till shifts closed with a difference</h2><table><tr><th>Closed</th><th>Cashier</th><th class="n">Expected</th><th class="n">Counted</th><th class="n">Variance</th><th>Note</th></tr>
@forelse($shifts as $s)<tr><td>{{ $s->closed_at?->format('Y-m-d H:i') }}</td><td>{{ $s->cashier }}</td><td class="n">{{ $m($s->expected_cents) }}</td><td class="n">{{ $m($s->counted_cents) }}</td><td class="n">{{ $m($s->variance_cents) }}</td><td>{{ $s->close_note }}</td></tr>@empty<tr><td colspan="6" class="muted">No variances.</td></tr>@endforelse</table></div>
@endsection
