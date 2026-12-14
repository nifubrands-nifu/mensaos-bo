@extends('layouts.app')
@section('title', 'Costing sheet')
@section('content')
@php $m = fn ($c) => $c === null ? '—' : number_format($c / 100, 2); $set = $s['settings']; $manage = $u->allows('purchasing.manage'); $bad = $s['food_cost_pct'] !== null && $s['food_cost_pct'] > $s['target_pct']; @endphp
<div class="hr">
<div class="hr-head"><div><h1>{{ $item->name }}{{ $size ? ' · '.$size : '' }}</h1><p class="sub">Costing sheet · recipe in force from {{ $s['effective_from'] }}. <a href="{{ route('recipes.edit', $item->code) }}">Edit the recipe</a> · <a href="{{ route('costing.index') }}">All items</a></p></div>
<div class="hr-tools">@if(count($sizes) > 1)<div class="seg2">@foreach($sizes as $z)<a href="{{ route('costing.sheet', ['sku' => $item->code, 'size' => $z]) }}" class="{{ $z === $size ? 'on' : '' }}">{{ $z }}</a>@endforeach</div>@endif</div></div>
@if(session('ok'))<p class="ok">{{ session('ok') }}</p>@endif
@if($errors->has('form'))<div class="card err">{{ $errors->first('form') }}</div>@endif
@if(! $s['complete'])<div class="flash bad">Some ingredients have no cost yet, so the figures below are incomplete.</div>@endif
<div class="stats">
<div class="stat"><small>Total cost per portion</small><b>{{ $m($s['total_cents']) }}</b><em>ingredients {{ $m($s['ingredients_cents']) }} · packaging {{ $m($s['packaging_cents']) }} · overhead {{ $m($s['overhead_cents']) }}</em></div>
<div class="stat"><small>Selling price</small><b>{{ $m($s['price_cents']) }}</b><em>{{ $s['price_source'] ?? 'no price on a list' }}@if($set->vat_pct > 0) · {{ $m($s['net_price_cents']) }} without {{ $set->vat_pct + 0 }}% tax @endif</em></div>
<div class="stat {{ $bad ? 'bad' : '' }}"><small>Food cost</small><b>{{ $s['food_cost_pct'] === null ? '—' : $s['food_cost_pct'].'%' }}</b><em>target {{ $s['target_pct'] + 0 }}%</em></div>
<div class="stat"><small>Contribution margin</small><b>{{ $m($s['margin_cents']) }}</b><em>{{ $s['margin_pct'] === null ? '' : $s['margin_pct'].'% of the net price' }}</em></div>
<div class="stat"><small>Price for the target</small><b>{{ $s['suggested_price'] === null ? '—' : number_format($s['suggested_price'], 2) }}</b><em>food cost {{ $s['target_pct'] + 0 }}%, tax included</em></div>
</div>

<div class="card"><h3 style="margin-top:0">Ingredients</h3>
<table class="nodt"><thead><tr><th>Ingredient</th><th class="n">Taken from stock</th><th class="n">Prep loss</th><th class="n">Cooking loss</th><th class="n">Edible weight g</th><th class="n">Cost</th><th class="n">Share</th></tr></thead><tbody>
@foreach($s['lines'] as $l)<tr><td>{{ $l['name'] }}@if($l['pack']) <span class="st info">packaging</span>@endif</td><td class="n">{{ $l['qty'] + 0 }} {{ $l['unit'] }}</td><td class="n">{{ $l['prep'] !== null ? ($l['prep'] + 0).'%' : '' }}</td><td class="n">{{ $l['cook'] !== null ? ($l['cook'] + 0).'%' : '' }}</td><td class="n">{{ $l['net_g'] === null ? '' : $l['net_g'] }}</td><td class="n">{{ $m($l['cost_cents']) }}</td><td class="n">{{ $l['cost_cents'] !== null && $s['total_cents'] ? round($l['cost_cents'] / $s['total_cents'] * 100) : 0 }}%</td></tr>@endforeach
@if($set->packaging_cents > 0)<tr><td>Fixed packaging</td><td class="n" colspan="4"></td><td class="n">{{ $m($set->packaging_cents) }}</td><td></td></tr>@endif
@if($s['overhead_cents'])<tr><td>Labour and overhead loading ({{ $set->overhead_pct + 0 }}%)</td><td class="n" colspan="4"></td><td class="n">{{ $m($s['overhead_cents']) }}</td><td></td></tr>@endif
</tbody></table>
<p class="muted mt">@if($s['edible_yield_pct'] !== null)Edible yield {{ $s['edible_yield_pct'] }}% (what is left after preparation and cooking losses).@endif @if($s['portion_g'] && $s['net_g'])Plate target {{ $s['portion_g'] + 0 }} g against {{ $s['net_g'] }} g edible in the recipe. @endif Preparation and cooking losses are written into the recipe as <code>prep=10, cook=20</code>; to know what to take from stock for a net weight, divide it by (1 − prep) × (1 − cook).</p></div>

<div class="calwrap" style="grid-template-columns:1fr 1fr">
<div class="card"><h3 style="margin-top:0">What if the price changes?</h3>
<form method="get" class="row" style="gap:8px;align-items:flex-end"><input type="hidden" name="size" value="{{ $size }}"><div><label>Selling price (tax included)</label><input type="number" step="0.01" min="0" name="price" value="{{ $try }}"></div><button class="btn">Try it</button></form>
@if($what)<p class="mt">At <b>{{ number_format($try, 2) }}</b>: food cost <b>{{ $what['food_cost_pct'] }}%</b>, margin <b>{{ $m($what['margin_cents']) }}</b> ({{ $what['margin_pct'] }}%).</p>@endif
<p class="muted">Cost basis: {{ \App\Models\Setting::get('costing_basis') === 'supplier' ? 'cheapest agreed supplier price' : 'average stock cost' }}.</p></div>
<div class="card"><h3 style="margin-top:0">Costing settings</h3>
@if($manage)<form method="post" action="{{ route('costing.save', $item->code) }}">@csrf<input type="hidden" name="size" value="{{ $size }}"><div class="grid2">
<div><label>Portion weight (g)</label><input type="number" step="0.01" min="0" name="portion_g" value="{{ $set->portion_g }}"></div>
<div><label>Fixed packaging per portion (cents)</label><input type="number" step="0.01" min="0" name="packaging_cents" value="{{ $set->packaging_cents + 0 }}"></div>
<div><label>Labour and overhead loading (%)</label><input type="number" step="0.01" min="0" name="overhead_pct" value="{{ $set->overhead_pct + 0 }}"></div>
<div><label>Tax inside the price (%)</label><input type="number" step="0.01" min="0" name="vat_pct" value="{{ $set->vat_pct + 0 }}"></div>
<div><label>Target food cost (%)</label><input type="number" step="0.01" min="1" max="99" name="target_food_cost_pct" value="{{ $set->target_food_cost_pct + 0 }}"></div>
<div><label>Note</label><input type="text" name="note" maxlength="255" value="{{ $set->note }}"></div></div>
<p class="mt"><button class="btn primary">Save</button></p><p class="muted">Applies to {{ $size ? 'the '.$size.' size' : 'this item' }}; a size without its own settings uses the item's.</p></form>
@else<p class="muted">Portion {{ $set->portion_g ? ($set->portion_g + 0).' g' : '—' }} · packaging {{ $m($set->packaging_cents) }} · overhead {{ $set->overhead_pct + 0 }}% · target {{ $set->target_food_cost_pct + 0 }}%</p>@endif</div></div>

<div class="card"><h3 style="margin-top:0">Cost history</h3>
@if($history->count() < 2)<p class="muted">The history starts when the cost first changes: after a supplier price, a delivery at a new cost, a recipe edit, or the nightly check.</p>@else
<div style="height:220px"><canvas id="hist"></canvas></div>
<table class="nodt mt"><thead><tr><th>When</th><th class="n">Cost</th><th class="n">Food cost</th><th>Cause</th></tr></thead><tbody>@foreach($history->reverse()->take(12) as $h)<tr><td>{{ $h->created_at->format('d M Y H:i') }}</td><td class="n">{{ $m($h->cost_cents) }}</td><td class="n">{{ $h->food_cost_pct === null ? '' : $h->food_cost_pct.'%' }}</td><td>{{ str_replace('_', ' ', $h->cause) }}{{ $h->detail ? ' · '.$h->detail : '' }}@if($h->alert) <span class="st bad">alert</span>@endif</td></tr>@endforeach</tbody></table>@endif</div>
</div>
@if($history->count() >= 2)
@php
$histRows = $history->map(function ($h) {
    return ['d' => $h->created_at->format('d M'), 'c' => round($h->cost_cents / 100, 2), 'p' => $h->price_cents === null ? null : round($h->price_cents / 100, 2)];
})->values()->all();
@endphp
<script src="https://cdnjs.cloudflare.com/ajax/libs/Chart.js/4.4.1/chart.umd.min.js"></script>
<script src="{{ asset('js/bo-chartjs-theme.js') }}"></script>
<script>
(function () {
  if (!window.Chart) return;
  var rows = @json($histRows);
  new Chart(document.getElementById('hist'), { type: 'line', data: { labels: rows.map(function (r) { return r.d; }), datasets: [
    { label: 'Cost', data: rows.map(function (r) { return r.c; }), borderColor: '#FD6E88', backgroundColor: '#FD6E8833', fill: true, tension: .25, stepped: true },
    { label: 'Net price', data: rows.map(function (r) { return r.p; }), borderColor: '#2A8FC4', borderDash: [5, 4], tension: .25 }] }, options: { maintainAspectRatio: false, plugins: { legend: { position: 'bottom' } } } });
})();
</script>
@endif
@endsection
