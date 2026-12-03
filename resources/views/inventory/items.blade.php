@extends('layouts.app')
@section('title', 'Stock items')
@section('content')
<h1>Stock items</h1>
<p class="sub">Everything you buy, make and count. Search by name, code, quick code or a scanned barcode.</p>
@if(session('ok'))<p class="ok">{{ session('ok') }}</p>@endif
@if(session('warn'))<p class="flash warn">{{ session('warn') }}</p>@endif
@if($errors->has('form'))<p class="err">{{ $errors->first('form') }}</p>@endif
<div class="card"><form method="get" class="row" style="gap:12px;align-items:end;flex-wrap:wrap"><div style="flex:1;min-width:200px"><label>Search</label><input type="search" name="q" value="{{ $f['q'] ?? '' }}"></div>
<div><label>Group</label><select name="group"><option value="">All</option>@foreach($tree as $n)<option value="{{ $n['group']->id }}" {{ ($f['group'] ?? '') == $n['group']->id ? 'selected' : '' }}>{{ str_repeat('— ', $n['depth']) }}{{ $n['group']->name }}</option>@endforeach</select></div>
<div><label>Type</label><select name="type"><option value="">All</option>@foreach($types as $k => $l)<option value="{{ $k }}" {{ ($f['type'] ?? '') === $k ? 'selected' : '' }}>{{ $l }}</option>@endforeach</select></div>
<div><label>Tag</label><select name="tag"><option value="">Any</option>@foreach($tags as $t)<option value="{{ $t->id }}" {{ ($f['tag'] ?? '') == $t->id ? 'selected' : '' }}>{{ $t->group->name }}: {{ $t->name }}</option>@endforeach</select></div><div><button class="btn">Filter</button></div></form></div>
@if($canEdit)<p><a class="btn primary" href="{{ route('inventory.item', 0) }}" onclick="document.getElementById('newitem').style.display='block';return false">New stock item</a></p>
<form id="newitem" method="post" action="{{ route('inventory.item.create') }}" class="card" style="display:none;max-width:760px">@csrf<h3 style="margin-top:0">New stock item</h3>
<div class="row" style="gap:12px;flex-wrap:wrap;align-items:end"><div style="width:140px"><label>Code</label><input type="text" name="code" placeholder="Auto"></div><div style="flex:2;min-width:200px"><label>Name</label><input type="text" name="name" required></div>
<div><label>Unit</label><select name="unit">@foreach(\App\Services\PurchasingService::UNITS as $k => $v)<option value="{{ $k }}">{{ $v }}</option>@endforeach</select></div>
<div><label>Type</label><select name="item_type">@foreach($types as $k => $l)<option value="{{ $k }}">{{ $l }}</option>@endforeach</select></div>
<div><label>Group</label><select name="stock_group_id"><option value="">None</option>@foreach($tree as $n)<option value="{{ $n['group']->id }}">{{ str_repeat('— ', $n['depth']) }}{{ $n['group']->name }}</option>@endforeach</select></div>
<div><label class="check"><input type="checkbox" name="generate_quick_code" value="1"> Make a quick code</label></div><div><input type="hidden" name="is_active" value="1"><button class="btn primary">Create</button></div></div><p class="muted">The group's markup, accounting category and tax carry into the new item. Everything else is set on the item's page.</p></form>
@endif
<form method="post" action="{{ route('inventory.tags.bulk') }}">@csrf
<div class="card">
<div class="treebar">@unless($flat)<input type="search" data-tree-search placeholder="Find in the tree"><button type="button" class="btn" data-tree-expand>Expand all</button><button type="button" class="btn" data-tree-collapse>Collapse all</button>@endunless
<a class="btn" href="{{ request()->fullUrlWithQuery(['view' => $flat ? null : 'flat']) }}">{{ $flat ? 'Tree view' : 'Flat list' }}</a></div>
<table class="{{ $flat ? '' : 'tree nodt' }}"><thead><tr>@if($canEdit)<th></th>@endif<th>{{ $flat ? 'Code' : 'Group / code' }}</th><th>Name</th><th>Type</th><th>Group</th><th>Unit</th><th>Quick code</th><th>Status</th></tr></thead><tbody>
@if($flat)
@foreach($rows as $i)<tr>@if($canEdit)<td><input type="checkbox" name="items[]" value="{{ $i->id }}"></td>@endif<td><a href="{{ route('inventory.item', $i) }}">{{ $i->code }}</a></td><td>{{ $i->name }}</td><td>{{ $types[$i->item_type] ?? $i->item_type }}</td><td>{{ $groupNames[$i->stock_group_id] ?? '' }}</td><td>{{ $i->unit }}</td><td>{{ $i->quick_code }}</td><td>{!! $i->is_active ? 'Active' : '<span class="badge off">Off</span>' !!}</td></tr>@endforeach
@else
@foreach($nodes as $n)
@if($n['kind'] === 'group')@php $g = $n['group']; @endphp
<tr class="tr-group {{ ($g->is_active ?? true) ? '' : 'off' }}" data-n="{{ $n['key'] }}" data-p="{{ $n['parent'] }}">@if($canEdit)<td></td>@endif<td class="tname" colspan="7"><span class="tind" style="width:{{ $n['depth'] * 20 }}px"></span><button type="button" class="tcaret" aria-label="Open or close">▾</button>{{ $g->name }}@if($g->code) <span class="muted">{{ $g->code }}</span>@endif<span class="tcount">{{ $n['count'] }}</span>@if($canEdit && $g->id)<a class="btn sm" style="margin-left:10px" href="{{ route('inventory.groups', ['parent' => $g->id]) }}#groupform">+ Subgroup</a>@endif</td></tr>
@else @php $i = $n['row']['i']; @endphp
<tr class="tr-leaf {{ $i->is_active ? '' : 'off' }}" data-n="{{ $n['key'] }}" data-p="{{ $n['parent'] }}">@if($canEdit)<td><input type="checkbox" name="items[]" value="{{ $i->id }}"></td>@endif<td class="tname"><span class="tind" style="width:{{ $n['depth'] * 20 }}px"></span><span class="tleaf">•</span><a href="{{ route('inventory.item', $i) }}">{{ $i->code }}</a></td><td>{{ $i->name }}</td><td>{{ $types[$i->item_type] ?? $i->item_type }}</td><td>{{ $groupNames[$i->stock_group_id] ?? '' }}</td><td>{{ $i->unit }}</td><td>{{ $i->quick_code }}</td><td>{!! $i->is_active ? 'Active' : '<span class="badge off">Off</span>' !!}</td></tr>
@endif
@endforeach
@endif
</tbody></table>
@if($rows->isEmpty())<p class="muted">No stock items match.</p>@endif</div>
@if($canEdit && $rows->isNotEmpty())<div class="card"><div class="row" style="gap:12px;align-items:end;flex-wrap:wrap"><div><label>For the ticked items</label><select name="mode"><option value="add">Add tags</option><option value="remove">Remove tags</option></select></div>
<div><label>Tags</label><select name="tags[]" multiple size="4">@foreach($tags as $t)<option value="{{ $t->id }}">{{ $t->group->name }}: {{ $t->name }}</option>@endforeach</select></div><div><button class="btn">Apply tags</button></div></div></div>@endif</form>
@endsection
