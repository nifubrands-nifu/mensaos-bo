@extends('layouts.app')
@section('title', 'Menu pricing tree')
@section('content')
@php $m = fn ($c) => $c === null ? '—' : number_format($c / 100, 2); $p = fn ($x) => $x === null ? '—' : number_format($x, 1).'%'; @endphp
<div class="hr">
<div class="hr-head"><div><h1>Menu pricing tree</h1>
<p class="sub">Every menu item under its category: what its recipe costs, the food cost %, the sales price, the mark-up over food cost and the theoretical profit. Prices are those of one price list. <b>Food cost %</b> = food and packaging ÷ price without tax. <b>Mark-up</b> = price without tax − food cost. <b>Theoretical profit</b> = price without tax − the whole recipe cost (food, packaging, overhead). Amounts are in whole currency units.</p></div>
<div class="hr-tools"><form method="get">@if($lists->count() > 1)<select name="list" onchange="this.form.submit()" style="width:auto;display:inline-block">@foreach($lists as $l)<option value="{{ $l->code }}" @selected($list && $list->code === $l->code)>{{ $l->name }}</option>@endforeach</select> @endif<input type="search" name="q" value="{{ $q }}" placeholder="Find an item"><button class="btn">Search</button></form></div></div>
@if(session('ok'))<p class="ok">{{ session('ok') }}</p>@endif
@if($errors->has('bulk'))<div class="card err">{{ $errors->first('bulk') }}</div>@endif
@include('costing._nav')
@if(! $list)<div class="card"><p class="muted" style="margin:0">There is no price list yet, so there are no sales prices to compare with. Create one under Catalog &gt; Price lists.</p></div>
@else
<div class="legend"><span><b>{{ $all['items'] }}</b> menu items</span><span>average food cost <b>{{ $p($all['avg_food_pct']) }}</b></span><span>average mark-up <b>{{ $p($all['avg_markup_pct']) }}</b></span><span>average profit per item <b>{{ $m($all['avg_profit_cents']) }}</b></span><span>price list <b>{{ $list->name }}</b></span>
<a class="btn" href="{{ route('menupricing.simulator', ['list' => $list->code]) }}" style="margin-left:auto">Food cost simulator →</a></div>
<form method="post" action="{{ route('menupricing.bulk') }}" id="mpForm">@csrf<input type="hidden" name="list" value="{{ $list->code }}">
@forelse($tree as $node)@include('costing._node', ['node' => $node, 'depth' => 0, 'canEdit' => $canEdit])@empty<div class="card"><p class="muted" style="margin:0">No menu item has a recipe yet. Build recipes under Catalog &gt; Recipes and they appear here with their cost.</p></div>@endforelse
@if($canEdit && $tree)
<div class="card" style="margin-top:14px;position:sticky;bottom:8px"><b>Change the prices of the ticked items</b> <span class="muted" id="mpCount">0 ticked</span>
<div class="row" style="display:flex;gap:10px;flex-wrap:wrap;align-items:end;margin-top:8px">
<div><label>Change by</label><select name="bulk[mode]"><option value="percent">a percentage</option><option value="amount">an amount</option></select></div>
<div><label>Value (negative lowers)</label><input type="number" step="0.01" name="bulk[value]" value="{{ old('bulk.value') }}" style="width:130px" placeholder="e.g. 5 or -2.50"></div>
<div><label>Round to</label><select name="bulk[round]">@foreach($rounding as $k => $lbl)<option value="{{ $k }}" @selected(old('bulk.round') == $k)>{{ $lbl }}</option>@endforeach</select></div>
<div><button class="btn primary" name="do" value="preview">Preview the change</button></div></div>
<p class="muted" style="margin:6px 0 0">You see every old and new price before anything is saved. It changes the prices on <b>{{ $list->name }}</b> only.</p></div>
@endif
</form>
@if($semi)
<h2 style="margin-top:22px">Semi-finished products</h2>
<p class="muted">Items made in house. Their cost comes from their own recipe and flows into every menu item that uses them. Use the simulator to see what a change in one of them does to the menu.</p>
<div class="card" style="overflow-x:auto"><table class="nodt"><thead><tr><th>Semi-finished item</th><th class="n">Batch makes</th><th class="n">Cost per unit</th><th class="n">Used in menu items</th></tr></thead><tbody>
@foreach($semi as $s)<tr><td>{{ $s['name'] }} <span class="muted">{{ $s['code'] }}</span></td><td class="n">{{ $s['yield'] !== null ? ($s['yield'] + 0).' '.$s['unit'] : '—' }}</td><td class="n">{{ $m($s['cost_cents']) }} <span class="muted">/ {{ $s['unit'] }}</span></td><td class="n">{{ $s['used_in'] }}</td></tr>@endforeach</tbody></table></div>
@endif
@endif
</div>
<script>
(function(){var f=document.getElementById('mpForm');if(!f)return;
function n(){var c=f.querySelectorAll('.itempick:checked').length,e=document.getElementById('mpCount');if(e)e.textContent=c+' ticked';}
f.addEventListener('change',function(e){var t=e.target;if(t.classList.contains('catpick')){t.closest('details').querySelectorAll('.itempick,.catpick').forEach(function(x){x.checked=t.checked;});}n();});n();})();
</script>
@endsection
