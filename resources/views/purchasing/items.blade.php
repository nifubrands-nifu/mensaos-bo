@extends('layouts.app')
@section('title', 'Stock items')
@section('content')
<h1>Stock items</h1>
<p class="sub">Things you buy and count (ingredients, bottles, packaging). They are separate from menu items. The reorder level flags an item as low on the Stock on hand page.</p>
@if($canEdit)
<form method="post" action="{{ route('purchasing.items.save') }}" class="card" style="max-width:760px">@csrf
@if($edit)<input type="hidden" name="id" value="{{ $edit->id }}">@endif
<h3 style="margin-top:0">{{ $edit ? 'Edit '.$edit->name : 'New stock item' }}</h3>
<div class="row" style="gap:12px;flex-wrap:wrap">
<div style="width:150px"><label>Code</label><input type="text" name="code" value="{{ old('code', $edit->code ?? '') }}" required></div>
<div style="flex:2;min-width:200px"><label>Name</label><input type="text" name="name" value="{{ old('name', $edit->name ?? '') }}" required></div>
<div style="width:130px"><label>Unit</label><select name="unit">@foreach($units as $k => $v)<option value="{{ $k }}" {{ old('unit', $edit->unit ?? 'each') === $k ? 'selected' : '' }}>{{ $v }}</option>@endforeach</select></div>
<div style="min-width:200px"><label>Group</label><select name="stock_group_id"><option value="">No group</option>@foreach($groups as $gn)<option value="{{ $gn['group']->id }}" {{ (string) old('stock_group_id', $edit->stock_group_id ?? '') === (string) $gn['group']->id ? 'selected' : '' }}>{{ str_repeat('— ', $gn['depth']) }}{{ $gn['group']->name }}</option>@endforeach</select></div>
<div style="width:150px"><label>Reorder level</label><input type="number" step="0.001" min="0" name="reorder_level" value="{{ old('reorder_level', $edit->reorder_level ?? 0) }}"></div></div>
<label><input type="checkbox" name="is_active" value="1" {{ old('is_active', $edit->is_active ?? true) ? 'checked' : '' }}> Active</label>
<p class="mt"><button class="btn primary">Save item</button> @if($edit)<a class="btn" href="{{ route('purchasing.items') }}">Cancel</a>@endif</p></form>
@endif
<div class="card"><div class="treebar"><input type="search" data-tree-search placeholder="Find an item or group"><button type="button" class="btn" data-tree-expand>Expand all</button><button type="button" class="btn" data-tree-collapse>Collapse all</button></div>
<table class="tree nodt"><thead><tr><th>Group / code</th><th>Name</th><th>Unit</th><th class="n">Reorder level</th><th>Status</th><th></th></tr></thead><tbody>
@foreach($nodes as $n)
@if($n['kind'] === 'group')@php $g = $n['group']; @endphp<tr class="tr-group" data-n="{{ $n['key'] }}" data-p="{{ $n['parent'] }}"><td class="tname" colspan="6"><span class="tind" style="width:{{ $n['depth'] * 20 }}px"></span><button type="button" class="tcaret" aria-label="Open or close">▾</button>{{ $g->name }}<span class="tcount">{{ $n['count'] }}</span></td></tr>
@else @php $i = $n['row']['i']; @endphp<tr class="tr-leaf {{ $i->is_active ? '' : 'off' }}" data-n="{{ $n['key'] }}" data-p="{{ $n['parent'] }}"><td class="tname"><span class="tind" style="width:{{ $n['depth'] * 20 }}px"></span><span class="tleaf">•</span>{{ $i->code }}</td><td>{{ $i->name }}</td><td>{{ $i->unit }}</td><td class="n">{{ $i->reorder_level + 0 }}</td><td>{!! $i->is_active ? 'Active' : '<span class="badge off">Off</span>' !!}</td><td>@if($canEdit)<a href="{{ route('purchasing.items', ['edit' => $i->id]) }}">Edit</a>@endif</td></tr>@endif
@endforeach</tbody></table>
@if($rows->isEmpty())<p class="muted">No stock items yet.</p>@endif</div>
@endsection
