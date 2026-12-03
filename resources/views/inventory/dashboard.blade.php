@extends('layouts.app')
@section('title', 'Stock control dashboard')
@section('content')
<h1>Stock control dashboard</h1>
<p class="sub">What needs attention today. Each tile leads to the page where it is dealt with.</p>
@php($m = fn ($c) => number_format($c / 100, 2))
<form method="get" class="card row" style="gap:12px;align-items:end"><div><label>Site</label><select name="site"><option value="">All my sites</option>@foreach($sites as $s)<option value="{{ $s->id }}" {{ $siteId === $s->id ? 'selected' : '' }}>{{ $s->name }}</option>@endforeach</select></div><div><button class="btn">Show</button></div></form>
<div class="row" style="gap:12px;flex-wrap:wrap;align-items:stretch">
<a class="card" href="{{ route('batches.index', ['show' => 'expired']) }}" style="flex:1;min-width:200px;text-decoration:none;color:inherit"><div class="muted">Expiry</div><div style="font-size:26px">{{ $t['expired'] }} <small>expired</small></div><div>{{ $t['expiring'] }} expiring within {{ $t['warn'] }} days, {{ $t['held'] }} held</div></a>
<a class="card" href="{{ route('stockctl.counts') }}" style="flex:1;min-width:200px;text-decoration:none;color:inherit"><div class="muted">Counts waiting for a decision</div><div style="font-size:26px">{{ $t['needDecision'] }}</div><div>{{ $t['handovers'] }} handover(s) being counted</div></a>
<a class="card" href="{{ route('custody.index') }}" style="flex:1;min-width:200px;text-decoration:none;color:inherit"><div class="muted">Storages with nobody in charge</div><div style="font-size:26px">{{ $t['noCustody'] }}</div></a>
<a class="card" href="{{ route('stockctl.counts') }}" style="flex:1;min-width:200px;text-decoration:none;color:inherit"><div class="muted">Charge-backs in progress</div>@foreach(['proposed' => 'Proposed', 'approved' => 'Approved', 'acknowledged' => 'Acknowledged', 'disputed' => 'Disputed'] as $k => $l)<div>{{ $l }}: {{ $t['charges'][$k]->n ?? 0 }} @if(isset($t['charges'][$k]))<small class="muted">({{ $m($t['charges'][$k]->v) }})</small>@endif</div>@endforeach</a>
<a class="card" href="{{ route('purchasing.stock') }}" style="flex:1;min-width:200px;text-decoration:none;color:inherit"><div class="muted">At or below reorder level</div><div style="font-size:26px">{{ $t['low'] }}</div><div>{{ $t['negative'] }} balance(s) below zero</div></a>
<a class="card" href="{{ route('apportion.index') }}" style="flex:1;min-width:200px;text-decoration:none;color:inherit"><div class="muted">Waste this month</div><div style="font-size:26px">{{ $m($t['waste']) }}</div><div>@if($t['yield'] !== null)Average cutting yield {{ $t['yield'] }}% over {{ $t['runs'] }} run(s), last 30 days @else No cutting runs in the last 30 days @endif</div></a>
</div>
<div class="chart-row">
@include('partials.chart', ['title' => 'Waste by day (cost)', 'type' => 'bar', 'labels' => collect($t['charts']['waste'])->keys()->map(fn ($d) => substr($d, 5))->all(), 'values' => array_values($t['charts']['waste']), 'fmt' => 'money'])
@include('partials.chart', ['title' => 'Batches on hand by expiry (cost)', 'type' => 'donut', 'labels' => array_keys($t['charts']['expiry']), 'values' => array_values($t['charts']['expiry']), 'fmt' => 'money'])
@include('partials.chart', ['title' => 'Stock value by storage', 'type' => 'hbar', 'labels' => array_keys($t['charts']['value']), 'values' => array_values($t['charts']['value']), 'fmt' => 'money'])
</div>
<div class="card"><h3 style="margin-top:0">86 list: cannot be sold now</h3>
@if(! $t['eightySix'])<p class="muted">Every menu item with a recipe has what it needs in its revenue storage.</p>@else
<p class="muted">An ingredient is out when the revenue storages of the site hold none of it. Move stock in with a requisition or transfer.</p>
<table class="nodt"><thead><tr><th>Site</th><th>Menu item</th><th>Out of</th></tr></thead><tbody>@foreach($t['eightySix'] as $x)<tr><td>{{ $siteNames[$x['site_id']] ?? '' }}</td><td>{{ $x['item'] }}</td><td>{{ implode(', ', $x['missing']) }}</td></tr>@endforeach</tbody></table>@endif</div>
<div class="card"><h3 style="margin-top:0">Tolerance used this month</h3>
@if(! $t['util'])<p class="muted">No storage has a tolerance rule. <a href="{{ route('tolerance.index') }}">Set one</a>.</p>@else
<table class="nodt"><thead><tr><th>Storage</th><th class="n">Allowed this month</th><th class="n">Count loss so far</th><th class="n">Used</th></tr></thead><tbody>@foreach($t['util'] as $u)<tr><td>{{ $u['storage'] }}</td><td class="n">{{ $m($u['limit']) }}</td><td class="n">{{ $m($u['loss']) }}</td><td class="n">@if($u['pct'] === null)–@else<span class="chip {{ $u['pct'] > 200 ? 'st-red' : ($u['pct'] > 100 ? 'st-yellow' : 'st-green') }}">{{ $u['pct'] }}%</span>@endif</td></tr>@endforeach</tbody></table>@endif</div>
@endsection
