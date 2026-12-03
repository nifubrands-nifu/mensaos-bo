@php $m = fn ($c) => $c === null ? '—' : number_format($c / 100, 2); $p = fn ($x) => $x === null ? '—' : number_format($x, 1).'%'; $s = $node['summary']; @endphp
<details class="mp-node" {{ ($depth ?? 0) < 1 ? 'open' : '' }} style="margin:6px 0 6px {{ ($depth ?? 0) ? 14 : 0 }}px">
<summary style="cursor:pointer;display:flex;gap:10px;align-items:center;flex-wrap:wrap;padding:7px 10px;border:1px solid var(--line,#ddd);border-radius:8px;background:rgba(127,127,127,.07)">
@if($canEdit)<input type="checkbox" class="catpick" onclick="event.stopPropagation()" title="Tick everything in {{ $node['name'] }}">@endif
<b>{{ $node['name'] }}</b><span class="muted">{{ $s['items'] }} item{{ $s['items'] === 1 ? '' : 's' }}</span>
<span class="muted" style="margin-left:auto">avg food cost {{ $p($s['avg_food_pct']) }} · avg mark-up {{ $p($s['avg_markup_pct']) }} · avg profit {{ $m($s['avg_profit_cents']) }}</span></summary>
@if($node['rows'])
<div style="overflow-x:auto"><table class="nodt" style="margin:4px 0 8px"><thead><tr>@if($canEdit)<th style="width:28px"></th>@endif<th>Menu item</th><th class="n">Cost</th><th class="n">Food cost %</th><th class="n">Sales price</th><th class="n">Price excl. tax</th><th class="n">Mark-up</th><th class="n">Mark-up %</th><th class="n">Theoretical profit</th></tr></thead><tbody>
@foreach($node['rows'] as $x)
@php $over = $x['food_pct'] !== null && $x['food_pct'] > $x['target_pct']; @endphp
<tr>@if($canEdit)<td>@if($x['price_key'])<input type="checkbox" class="itempick" name="pick[]" value="{{ $x['price_key'] }}">@endif</td>@endif
<td><a href="{{ route('costing.sheet', $x['sku']) }}{{ $x['size'] ? '?size='.urlencode($x['size']) : '' }}">{{ $x['name'] }}{{ $x['size'] ? ' · '.$x['size'] : '' }}</a>@if(! $x['complete']) <span class="muted" title="An ingredient has no cost yet">⚠</span>@endif</td>
<td class="n">{{ $m($x['total_cents']) }}</td><td class="n" style="{{ $over ? 'color:#B3342A;font-weight:600' : '' }}">{{ $p($x['food_pct']) }}</td>
<td class="n">{{ $m($x['price_cents']) }}</td><td class="n">{{ $m($x['net_cents']) }}</td><td class="n">{{ $m($x['markup_cents']) }}</td><td class="n">{{ $p($x['markup_pct']) }}</td><td class="n">{{ $m($x['profit_cents']) }}</td></tr>
@endforeach</tbody></table></div>
@endif
@foreach($node['children'] as $child)@include('costing._node', ['node' => $child, 'depth' => ($depth ?? 0) + 1, 'canEdit' => $canEdit])@endforeach
</details>
