@extends('layouts.app')
@section('title', 'Cost alerts')
@section('content')
@php $m = fn ($c) => $c === null ? '—' : number_format($c / 100, 2); @endphp
<div class="hr">
<div class="hr-head"><div><h1>Cost alerts</h1><p class="sub">Menu items whose cost moved. An alert means the cost rose by {{ \App\Services\RecipeCostingService::ALERT_RISE_PCT + 0 }}% or more, or rose while the dish is over its food cost target.</p></div>
<div class="hr-tools"><form method="get"><select name="days" onchange="this.form.submit()">@foreach([7, 30, 90, 365] as $d)<option value="{{ $d }}" {{ $days === $d ? 'selected' : '' }}>Last {{ $d }} days</option>@endforeach</select></form></div></div>
@include('costing._nav')
<div class="rows">
<div class="rowcard head" style="grid-template-columns:2fr 1fr 1fr 1fr 2fr auto"><span>Menu item</span><span>Cost now</span><span>Before</span><span>Change</span><span>Cause</span><span></span></div>
@forelse($rows as $x)
<div class="rowcard {{ $x['alert'] ? 'bad' : '' }}" style="grid-template-columns:2fr 1fr 1fr 1fr 2fr auto">
<div class="t"><b>{{ $x['name'] }}{{ $x['size'] ? ' · '.$x['size'] : '' }}</b><small>{{ $x['at']->format('d M Y H:i') }}@if($x['food_cost_pct'] !== null) · food cost {{ $x['food_cost_pct'] }}%@endif</small></div>
<div><b>{{ $m($x['cost']) }}</b></div><div>{{ $m($x['previous']) }}</div>
<div>@if($x['change_pct'] !== null)<span class="st {{ $x['change_pct'] > 0 ? 'bad' : 'ok' }}">{{ $x['change_pct'] > 0 ? '+' : '' }}{{ $x['change_pct'] }}%</span>@endif</div>
<div class="t">{{ ucfirst(str_replace('_', ' ', $x['cause'])) }}<small>{{ $x['detail'] }}</small></div>
<div><a class="btn small" href="{{ route('costing.sheet', ['sku' => $x['sku'], 'size' => $x['size']]) }}">Open</a></div></div>
@empty<div class="card muted">No cost changes in this period.</div>@endforelse
</div></div>
@endsection
