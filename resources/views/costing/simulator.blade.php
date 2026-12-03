@extends('layouts.app')
@section('title', 'Food cost simulator')
@section('content')
@php $m = fn ($c) => $c === null ? '—' : number_format($c / 100, 2); $p = fn ($x) => $x === null ? '—' : number_format($x, 1).'%'; $pickIn = (array) ($in['pick'] ?? []); $pctIn = (array) ($in['pct'] ?? []); @endphp
<div class="hr">
<div class="hr-head"><div><h1>Food cost simulator</h1>
<p class="sub">Try a rise or fall in food costs and see what it does to every menu item: the new cost, food cost %, mark-up and profit, and what the price would have to be. Nothing is changed until you apply prices. Changes to a semi-finished item flow into every dish that uses it, as a change to its ingredients would.</p></div></div>
@if(session('ok'))<p class="ok">{{ session('ok') }}</p>@endif
@include('costing._nav')
@if($err)<div class="card err">{{ $err }}</div>@endif
@if(! $list)<div class="card"><p class="muted" style="margin:0">There is no price list yet, so there are no prices to simulate with.</p></div>
@else
<form method="get" class="card" style="max-width:980px"><input type="hidden" name="run" value="1">
<div style="display:flex;gap:14px;flex-wrap:wrap;align-items:end">
<div><label>Price list</label><select name="list">@foreach($lists as $l)<option value="{{ $l->code }}" @selected($list->code === $l->code)>{{ $l->name }}</option>@endforeach</select></div>
<div><label>All purchased food costs change by %</label><input type="number" step="0.1" name="sim[global_pct]" value="{{ $in['global_pct'] ?? '' }}" placeholder="e.g. 8 or -5" style="width:170px"></div></div>
<h3 class="mt">Or change particular ingredients and semi-finished items</h3>
<p class="muted">Pick an ingredient (or a semi-finished item) and the % its cost changes by. Leave unused rows blank.</p>
@for($i = 0; $i < 5; $i++)
<div style="display:flex;gap:10px;margin-bottom:6px"><select name="sim[pick][{{ $i }}]" style="min-width:260px"><option value="">—</option>
<optgroup label="Semi-finished (made in house)">@foreach($ingredients as $g)@if($g->item_type === 'semi_finished')<option value="{{ $g->id }}" @selected((string) ($pickIn[$i] ?? '') === (string) $g->id)>{{ $g->name }}</option>@endif @endforeach</optgroup>
<optgroup label="Purchased items">@foreach($ingredients as $g)@if($g->item_type !== 'semi_finished')<option value="{{ $g->id }}" @selected((string) ($pickIn[$i] ?? '') === (string) $g->id)>{{ $g->name }}</option>@endif @endforeach</optgroup></select>
<input type="number" step="0.1" name="sim[pct][{{ $i }}]" value="{{ $pctIn[$i] ?? '' }}" placeholder="% change" style="width:120px"></div>
@endfor
<h3 class="mt">How should prices respond?</h3>
@foreach($policies as $k => $lbl)<label style="display:block;margin:3px 0"><input type="radio" name="sim[policy]" value="{{ $k }}" @checked(($in['policy'] ?? 'keep') === $k)> {{ $lbl }}</label>@endforeach
<div style="display:flex;gap:14px;flex-wrap:wrap;margin-top:8px">
<div><label>Target food cost % (blank = each item's own target)</label><input type="number" step="0.1" name="sim[target_pct]" value="{{ $in['target_pct'] ?? '' }}" style="width:110px"></div>
<div><label>Round new prices up to a multiple of</label><input type="number" step="0.01" min="0" name="sim[round]" value="{{ $in['round'] ?? '' }}" placeholder="e.g. 5 (blank = cents)" style="width:170px"></div></div>
<p class="mt"><button class="btn primary">Run the simulation</button></p></form>
@if($out)
@php $s = $out['sum']; $moved = array_values(array_filter($out['rows'], fn ($r) => abs(($r['after']['total_cents'] ?? 0) - ($r['before']['total_cents'] ?? 0)) >= 0.5 || $r['changed'])); @endphp
<div class="legend"><span><b>{{ count($moved) }}</b> of {{ $s['items'] }} menu items are affected</span>
<span>average food cost <b>{{ $p($s['before']['avg_food_pct']) }}</b> → <b>{{ $p($s['after']['avg_food_pct']) }}</b></span>
<span>average mark-up <b>{{ $p($s['before']['avg_markup_pct']) }}</b> → <b>{{ $p($s['after']['avg_markup_pct']) }}</b></span>
<span>average profit per item <b>{{ $m($s['before']['avg_profit_cents']) }}</b> → <b>{{ $m($s['after']['avg_profit_cents']) }}</b></span>
<span>{{ $s['changed'] }} price{{ $s['changed'] === 1 ? '' : 's' }} would change</span></div>
<div class="card" style="overflow-x:auto"><table class="nodt"><thead><tr><th>Menu item</th><th class="n">Cost</th><th class="n">Food cost %</th><th class="n">Price</th><th class="n">Price change</th><th class="n">Mark-up %</th><th class="n">Theoretical profit</th></tr></thead><tbody>
@forelse($moved as $r)@php $b = $r['before']; $a = $r['after']; $bad = $a['food_pct'] !== null && $b['food_pct'] !== null && $a['food_pct'] > $b['food_pct'] + 0.05; @endphp
<tr><td>{{ $r['name'] }}{{ $r['size'] ? ' · '.$r['size'] : '' }}</td>
<td class="n">{{ $m($b['total_cents']) }} → <b>{{ $m($a['total_cents']) }}</b></td>
<td class="n">{{ $p($b['food_pct']) }} → <b style="{{ $bad ? 'color:#B3342A' : '' }}">{{ $p($a['food_pct']) }}</b></td>
<td class="n">{{ $m($b['price_cents']) }} → <b>{{ $m($a['price_cents']) }}</b></td>
<td class="n">{{ $r['price_change_pct'] === null ? '—' : ($r['price_change_pct'] > 0 ? '+' : '').number_format($r['price_change_pct'], 1).'%' }}</td>
<td class="n">{{ $p($b['markup_pct']) }} → <b>{{ $p($a['markup_pct']) }}</b></td>
<td class="n">{{ $m($b['profit_cents']) }} → <b>{{ $m($a['profit_cents']) }}</b></td></tr>
@empty<tr><td colspan="7" class="muted">Nothing is affected by those changes.</td></tr>@endforelse</tbody></table></div>
@if($canEdit && $s['changed'] > 0)
<form method="post" action="{{ route('menupricing.apply') }}" class="mt">@csrf<input type="hidden" name="list" value="{{ $list->code }}">
@foreach(['global_pct', 'policy', 'target_pct', 'round'] as $k)<input type="hidden" name="sim[{{ $k }}]" value="{{ $in[$k] ?? '' }}">@endforeach
@for($i = 0; $i < 5; $i++)<input type="hidden" name="sim[pick][{{ $i }}]" value="{{ $pickIn[$i] ?? '' }}"><input type="hidden" name="sim[pct][{{ $i }}]" value="{{ $pctIn[$i] ?? '' }}">@endfor
<button class="btn primary" onclick="return confirm('Put these {{ $s['changed'] }} prices on {{ $list->name }}?')">Apply the {{ $s['changed'] }} new price{{ $s['changed'] === 1 ? '' : 's' }} to {{ $list->name }}</button>
<span class="muted">Costs themselves are not changed: they follow real purchases.</span></form>@endif
@endif
@endif
</div>
@endsection
