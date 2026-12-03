@extends('layouts.app')
@section('title', 'Recipe costing')
@section('content')
@php $m = fn ($c) => $c === null ? '—' : number_format($c / 100, 2); @endphp
<div class="hr">
<div class="hr-head"><div><h1>Recipe costing</h1>
<p class="sub">Live cost of every menu item from its recipe in force, against its selling price. Costs follow stock and supplier prices: when a price changes, every dish that uses it is re-costed. Money is shown in whole currency units.</p></div>
<div class="hr-tools"><form method="get"><input type="hidden" name="f" value="{{ $filter }}"><input type="search" name="q" value="{{ $q }}" placeholder="Find an item"><button class="btn">Search</button></form>
@if($u->allows('purchasing.manage'))<form method="post" action="{{ route('costing.recalc') }}">@csrf<button class="btn">Recalculate now</button></form>@endif</div></div>
@if(session('ok'))<p class="ok">{{ session('ok') }}</p>@endif
@if($errors->has('form'))<div class="card err">{{ $errors->first('form') }}</div>@endif
@include('costing._nav')
<div class="stats">
<div class="stat"><small>Costed menu items</small><b>{{ $sum['items'] }}</b><em>{{ $sum['incomplete'] }} with a missing cost</em></div>
<div class="stat"><small>Average food cost</small><b>{{ $sum['avg_fc'] === null ? '—' : $sum['avg_fc'].'%' }}</b><em>of the selling price, tax out</em></div>
<div class="stat {{ $sum['over'] ? 'bad' : '' }}"><small>Over target</small><b>{{ $sum['over'] }}</b><em>food cost above its target</em></div>
<div class="stat"><small>Average margin</small><b>{{ $m($sum['avg_margin']) }}</b><em>per portion</em></div>
<div class="stat {{ $sum['alerts'] ? 'warn' : '' }}"><small>Cost alerts</small><b>{{ $sum['alerts'] }}</b><em><a href="{{ route('costing.alerts') }}">see them</a></em></div>
</div>
<div class="legend" style="align-items:center">
<div class="seg2"><a href="{{ route('costing.index', ['q' => $q]) }}" class="{{ ! $filter ? 'on' : '' }}">All</a><a href="{{ route('costing.index', ['f' => 'over', 'q' => $q]) }}" class="{{ $filter === 'over' ? 'on' : '' }}">Over target</a><a href="{{ route('costing.index', ['f' => 'noprice', 'q' => $q]) }}" class="{{ $filter === 'noprice' ? 'on' : '' }}">No price</a><a href="{{ route('costing.index', ['f' => 'incomplete', 'q' => $q]) }}" class="{{ $filter === 'incomplete' ? 'on' : '' }}">Missing cost</a></div>
@if($u->allows('purchasing.manage'))<form method="post" action="{{ route('costing.basis') }}" class="inline" style="margin-left:auto">@csrf Cost ingredients at
<select name="basis" onchange="this.form.submit()" style="width:auto;display:inline-block"><option value="average" {{ $basis === 'average' ? 'selected' : '' }}>average stock cost</option><option value="supplier" {{ $basis === 'supplier' ? 'selected' : '' }}>cheapest agreed supplier price</option></select></form>@else<span style="margin-left:auto">Costed at the {{ $basis === 'supplier' ? 'cheapest agreed supplier price' : 'average stock cost' }}</span>@endif</div>
<div class="rows">
<div class="rowcard head" style="grid-template-columns:2.2fr .9fr .9fr 1.6fr .9fr .9fr auto"><span>Menu item</span><span>Cost</span><span>Price (net)</span><span>Food cost vs target</span><span>Margin</span><span>Change</span><span></span></div>
@forelse($rows as $x)
@php $fc = $x['food_cost_pct']; $bad = $fc !== null && $fc > $x['target_pct']; $chg = $x['previous_cost'] && $x['total_cents'] ? ($x['total_cents'] - $x['previous_cost']) / $x['previous_cost'] * 100 : null; @endphp
<div class="rowcard {{ $bad ? 'bad' : ($fc !== null ? 'ok' : 'warn') }}" style="grid-template-columns:2.2fr .9fr .9fr 1.6fr .9fr .9fr auto">
<div class="t"><b>{{ $x['name'] }}{{ $x['size'] ? ' · '.$x['size'] : '' }}</b><small>{{ $x['sku'] }}@if(! $x['complete']) · <span style="color:#B3342A">an ingredient has no cost yet</span>@endif</small></div>
<div><span class="k">Cost</span><b>{{ $m($x['total_cents']) }}</b></div>
<div><span class="k">Price</span>{{ $m($x['net_price_cents']) }}</div>
<div>@if($fc !== null)<div class="pbar {{ $bad ? 'over' : '' }}" title="Target {{ $x['target_pct'] }}%"><i style="width:{{ min(100, round($fc / max(1, $x['target_pct'] * 2) * 100)) }}%;{{ $bad ? 'background:#E0572E' : '' }}"></i></div><small class="muted">{{ $fc }}% · target {{ $x['target_pct'] + 0 }}%</small>@else<span class="muted">no selling price</span>@endif</div>
<div>{{ $m($x['margin_cents']) }}@if($x['margin_pct'] !== null)<small class="muted" style="display:block">{{ $x['margin_pct'] }}%</small>@endif</div>
<div>@if($chg !== null && abs($chg) >= 0.05)<span class="st {{ $chg > 0 ? 'bad' : 'ok' }}">{{ $chg > 0 ? '+' : '' }}{{ round($chg, 1) }}%</span>@else<span class="muted">—</span>@endif</div>
<div><a class="btn small" href="{{ route('costing.sheet', ['sku' => $x['sku'], 'size' => $x['size']]) }}">Open</a></div>
</div>
@empty<div class="card muted">No costed menu items. Give a menu item a recipe under Recipes and it appears here.</div>@endforelse
</div></div>
@endsection
