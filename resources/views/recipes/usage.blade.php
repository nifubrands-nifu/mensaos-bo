@extends('layouts.app')
@section('title', 'Usage report')
@section('content')
<h1>Theoretical usage</h1>
<p class="sub">What the sales of the period should have used according to the recipes, next to waste, count differences and receipts recorded in the same days. Sales use the business date; stock entries use their UTC date. Refunds are not netted off.</p>
<form method="get" class="card"><div class="row" style="gap:12px;flex-wrap:wrap;align-items:end">
<div><label>Site</label><select name="site"><option value="">All my sites</option>@foreach($sites as $s)<option value="{{ $s->id }}" {{ $siteId === $s->id ? 'selected' : '' }}>{{ $s->name }}</option>@endforeach</select></div>
<div><label>From</label><input type="date" name="from" value="{{ $from }}"></div><div><label>To</label><input type="date" name="to" value="{{ $to }}"></div><div><button class="btn">Show</button></div></div></form>
<div class="card"><table><thead><tr><th>Code</th><th>Item</th><th>Unit</th><th class="n">Theoretical use</th><th class="n">Waste</th><th class="n">Count difference</th><th class="n">Received</th><th class="n">Produced</th><th class="n">Used in production</th><th class="n">Used as replacement</th><th class="n">Replaced</th><th class="n">On hand now</th></tr></thead><tbody>
@foreach($rows as $r)<tr><td>{{ $r['code'] }}</td><td>{{ $r['name'] }}</td><td>{{ $r['unit'] }}</td><td class="n">{{ $r['theoretical'] + 0 }}</td><td class="n">{{ $r['waste'] + 0 }}</td><td class="n">{{ ($r['count_diff'] > 0 ? '+' : '').($r['count_diff'] + 0) }}</td><td class="n">{{ $r['received'] + 0 }}</td><td class="n">{{ $r['produced'] + 0 }}</td><td class="n">{{ $r['made_with'] + 0 }}</td><td class="n">{{ $r['substituted'] + 0 }}</td><td class="n">{{ $r['replaced'] + 0 }}</td><td class="n">{{ $r['on_hand'] + 0 }}</td></tr>@endforeach</tbody></table>
@if(! $rows)<p class="muted">Nothing to show for these days: no recipes matched sales and no stock entries were made.</p>@endif</div>
@if($uncovered)<div class="card"><h3 style="margin-top:0">Sold without a recipe</h3><p class="muted">These sold in the period but have no recipe, so their stock use is not in the figures above.</p>
<table class="nodt"><tr><th>SKU</th><th>Item</th><th class="n">Sold</th></tr>@foreach($uncovered as $u)<tr><td>{{ $u['sku'] }}</td><td>{{ $u['name'] }}</td><td class="n">{{ $u['qty'] + 0 }}</td></tr>@endforeach</table></div>@endif
@endsection
