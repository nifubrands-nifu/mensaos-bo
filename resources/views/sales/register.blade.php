@extends('layouts.app')
@section('title','Sales register')
@section('content')
@php($m = fn($c) => number_format($c/100,2))
<div class="row" style="align-items:center"><div><h1>Sales register</h1><p class="sub">Sales as the POS reported them. <a href="{{ route('sales.reports') }}">Reports</a></p></div>
@if(auth()->user()->allows('sales.export'))<a class="btn" href="{{ route('sales.export', $f) }}">Export CSV</a>@endif</div>
<form class="card" method="get"><div class="row">
<div><label>From (business date)</label><input type="date" name="from" value="{{ $f['from'] ?? '' }}"></div><div><label>To</label><input type="date" name="to" value="{{ $f['to'] ?? '' }}"></div>
<div><label>Site</label><select name="site_id"><option value="">All</option>@foreach($sites as $s)<option value="{{ $s->id }}" {{ ($f['site_id'] ?? '') == $s->id ? 'selected' : '' }}>{{ $s->name }}</option>@endforeach</select></div>
<div><label>Status</label><select name="status"><option value="">All</option>@foreach(['closed','voided'] as $st)<option {{ ($f['status'] ?? '') === $st ? 'selected' : '' }}>{{ $st }}</option>@endforeach</select></div>
<div><label>Order type</label><select name="order_type"><option value="">All</option>@foreach($orderTypes as $t)<option {{ ($f['order_type'] ?? '') === $t ? 'selected' : '' }}>{{ $t }}</option>@endforeach</select></div>
<div><label>Order #, waiter, table</label><input type="text" name="q" value="{{ $f['q'] ?? '' }}"></div><button class="btn primary">Filter</button></div></form>
<div class="grid"><div class="card stat"><span>Sales</span><b>{{ $totals->c }}</b></div><div class="card stat"><span>Total</span><b>{{ $m($totals->t) }}</b></div><div class="card stat"><span>Paid</span><b>{{ $m($totals->p) }}</b></div><div class="card stat"><span>Refunded</span><b>{{ $m($totals->rf) }}</b></div><div class="card stat"><span>Tax</span><b>{{ $m($totals->tx) }}</b></div></div>
<p class="muted">Totals add every currency together; filter by site when sites sell in different currencies.</p>
<div class="card"><table data-dt-server="{{ route('sales.data') }}" data-dt-filters='@json(array_filter($f, fn($v) => $v !== null && $v !== ""))'
 data-dt-columns='[{"data":"site"},{"data":"order","kind":"link"},{"data":"closed"},{"data":"type"},{"data":"waiter"},{"data":"table"},{"data":"total"},{"data":"paid"},{"data":"refunded"},{"data":"status","kind":"status"}]'>
<thead><tr><th>Site</th><th>Order</th><th>Closed</th><th>Type</th><th>Waiter</th><th>Table</th><th class="n">Total</th><th class="n">Paid</th><th class="n">Refunded</th><th>Status</th></tr></thead><tbody></tbody></table>
<noscript><p class="muted">The register needs JavaScript to list sales.</p></noscript></div>
@endsection
