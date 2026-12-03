@extends('layouts.app')
@section('title', 'Stock on hand')
@section('content')
<h1>Stock on hand</h1>
<p class="sub">The sum of every receipt, waste entry and correction at the site. Items at or below their reorder level are flagged.</p>
<form method="get" class="card"><label>Site</label><select name="site" onchange="this.form.submit()" style="max-width:320px">@foreach($sites as $s)<option value="{{ $s->id }}" {{ $s->id === $siteId ? 'selected' : '' }}>{{ $s->name }}</option>@endforeach</select></form>
<div class="card"><div class="treebar"><input type="search" data-tree-search placeholder="Find an item or group"><button type="button" class="btn" data-tree-expand>Expand all</button><button type="button" class="btn" data-tree-collapse>Collapse all</button></div>
<table class="tree nodt"><thead><tr><th>Group / code</th><th>Item</th><th class="n">On hand</th><th>Unit</th><th class="n">Reorder level</th><th class="n">Value</th><th></th></tr></thead><tbody>
@foreach($nodes as $n)
@if($n['kind'] === 'group')@php $g = $n['group']; @endphp<tr class="tr-group" data-n="{{ $n['key'] }}" data-p="{{ $n['parent'] }}"><td class="tname" colspan="5"><span class="tind" style="width:{{ $n['depth'] * 20 }}px"></span><button type="button" class="tcaret" aria-label="Open or close">▾</button>{{ $g->name }}<span class="tcount">{{ $n['count'] }}</span>@if($n['sum']['low_flag'] > 0) <span class="badge warn">{{ (int) $n['sum']['low_flag'] }} low</span>@endif</td><td class="n">{{ number_format($n['sum']['value_cents'] / 100, 2) }}</td><td></td></tr>
@else @php $r = $n['row']; @endphp<tr class="tr-leaf" data-n="{{ $n['key'] }}" data-p="{{ $n['parent'] }}"><td class="tname"><span class="tind" style="width:{{ $n['depth'] * 20 }}px"></span><span class="tleaf">•</span>{{ $r['code'] }}</td><td>{{ $r['name'] }}</td><td class="n">{{ $r['on_hand'] + 0 }}</td><td>{{ $r['unit'] }}</td><td class="n">{{ $r['reorder_level'] + 0 }}</td><td class="n">{{ number_format($r['value_cents'] / 100, 2) }}</td><td>@if($r['low'])<span class="badge warn">Low</span>@endif</td></tr>@endif
@endforeach</tbody></table>
@if(! $rows)<p class="muted">No stock items yet, or no site selected.</p>@endif</div>
@if($canAdjust && $rows)
<form method="post" action="{{ route('purchasing.move') }}" class="card" style="max-width:900px">@csrf<input type="hidden" name="site" value="{{ $siteId }}">
<h3 style="margin-top:0">Record waste or a correction</h3>
<div class="row" style="gap:12px;flex-wrap:wrap;align-items:end">
<div style="flex:2;min-width:200px"><label>Item</label><select name="stock_item_id">@foreach($rows as $r)<option value="{{ $r['id'] }}">{{ $r['name'] }} ({{ $r['unit'] }})</option>@endforeach</select></div>
<div><label>Type</label><select name="type"><option value="waste">Waste (removes stock)</option><option value="adjustment">Correction (+ adds, − removes)</option></select></div>
<div style="width:130px"><label>Quantity</label><input type="number" step="0.001" name="qty"></div>
<div style="flex:3;min-width:240px"><label>Reason</label><input type="text" name="reason" maxlength="255" required></div>
<div><button class="btn primary">Record</button></div></div></form>
@endif
<div class="card"><h3 style="margin-top:0">Latest movements</h3><table class="nodt"><tr><th>When</th><th>Item</th><th>Type</th><th class="n">Qty</th><th>Reason</th></tr>
@foreach($moves as $mv)<tr><td>{{ $mv->created_at?->format('Y-m-d H:i') }}</td><td>{{ $names[$mv->stock_item_id] ?? '' }}</td><td>{{ $mv->type }}</td><td class="n">{{ ($mv->qty > 0 ? '+' : '').($mv->qty + 0) }}</td><td>{{ $mv->reason }}</td></tr>@endforeach</table></div>
@endsection
