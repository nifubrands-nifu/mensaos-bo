@extends('layouts.app')
@section('title', 'Item groups')
@section('content')
<h1>Item groups</h1>
<p class="sub">A tree for stock items. A group can carry defaults (markup, accounting category, tax, min and max) that new items inherit, and "Apply to items" pushes them onto the items already in it.</p>
@if(session('ok'))<p class="ok">{{ session('ok') }}</p>@endif
@if($errors->has('form'))<p class="err">{{ $errors->first('form') }}</p>@endif
<div class="card"><div class="treebar"><input type="search" data-tree-search placeholder="Find a group"><button type="button" class="btn" data-tree-expand>Expand all</button><button type="button" class="btn" data-tree-collapse>Collapse all</button></div>
<table class="tree nodt"><thead><tr><th>Group</th><th>Code</th><th class="n">Items (with subgroups)</th><th class="n">Markup %</th><th>Category</th><th class="n">Min / max</th><th></th></tr></thead><tbody>
@foreach($nodes as $n)@php $g = $n['group']; @endphp<tr class="tr-group {{ $g->is_active ? '' : 'off' }}" data-n="{{ $n['key'] }}" data-p="{{ $n['parent'] }}"><td class="tname"><span class="tind" style="width:{{ $n['depth'] * 20 }}px"></span><button type="button" class="tcaret" aria-label="Open or close">▾</button>{{ $g->name }}{!! $g->is_active ? '' : ' <span class="badge off">Off</span>' !!}</td><td>{{ $g->code }}</td><td class="n">{{ $counts[$g->id] ?? 0 }}@if($n['count'] != ($counts[$g->id] ?? 0)) <span class="tcount">{{ $n['count'] }}</span>@endif</td><td class="n">{{ $g->markup_pct }}{{ $g->fixed_price ? ' (fixed)' : '' }}</td><td>{{ $categories->firstWhere('id', $g->accounting_category_id)?->name }}</td><td class="n">{{ $g->min_qty !== null || $g->max_qty !== null ? ($g->min_qty ?? '—').' / '.($g->max_qty ?? '—') : '' }}</td>
<td>@if($canEdit)<a href="{{ route('inventory.groups', ['edit' => $g->id]) }}#groupform">Edit</a> <a href="{{ route('inventory.groups', ['parent' => $g->id]) }}#groupform">+ Subgroup</a>
<form method="post" action="{{ route('inventory.groups.apply', $g) }}" style="display:inline" onsubmit="return confirm('Apply the ticked settings to every item in this group and its subgroups?')">@csrf
<select name="fields[]" multiple size="1" onfocus="this.size=4" onblur="this.size=1" title="Hold Ctrl to pick several"><option value="markup_pct">Markup</option><option value="accounting_category_id">Accounting category</option><option value="tax_code">Tax code</option><option value="levels">Min/max levels</option></select>
<label style="display:inline"><input type="checkbox" name="replace" value="1"> overwrite</label> <button class="btn small">Apply to items</button></form>@endif</td></tr>@endforeach</tbody></table>
@if(empty($nodes))<p class="muted">No groups yet.</p>@endif</div>
@if($canEdit)
<form method="post" action="{{ route('inventory.groups.save') }}" id="groupform" class="card" style="max-width:820px">@csrf @if($edit)<input type="hidden" name="id" value="{{ $edit->id }}">@endif<h3 style="margin-top:0">{{ $edit ? 'Edit '.$edit->name : ($newParent ? 'New subgroup' : 'New group') }}</h3>
<div class="row" style="gap:12px;flex-wrap:wrap;align-items:end"><div><label>Code</label><input type="text" name="code" size="10" value="{{ old('code', $edit->code ?? '') }}" required></div><div style="flex:1;min-width:180px"><label>Name</label><input type="text" name="name" value="{{ old('name', $edit->name ?? '') }}" required></div>
<div><label>Parent</label><select name="parent_id"><option value="">Top level</option>@foreach($tree as $n)@if(! $edit || $n['group']->id !== $edit->id)<option value="{{ $n['group']->id }}" {{ ($edit->parent_id ?? $newParent ?? null) == $n['group']->id ? 'selected' : '' }}>{{ str_repeat('— ', $n['depth']) }}{{ $n['group']->name }}</option>@endif @endforeach</select></div>
<div><label>Order</label><input type="number" name="position" min="0" style="width:80px" value="{{ old('position', $edit->position ?? 0) }}"></div></div>
<div class="row" style="gap:12px;flex-wrap:wrap;align-items:end"><div><label>Default markup %</label><input type="number" step="0.01" min="0" name="markup_pct" style="width:110px" value="{{ old('markup_pct', $edit->markup_pct ?? '') }}"></div><div><label><input type="checkbox" name="fixed_price" value="1" {{ ($edit->fixed_price ?? false) ? 'checked' : '' }}> Fixed price</label></div>
<div><label>Accounting category</label><select name="accounting_category_id"><option value="">None</option>@foreach($categories as $k)<option value="{{ $k->id }}" {{ ($edit->accounting_category_id ?? null) == $k->id ? 'selected' : '' }}>{{ $k->name }}</option>@endforeach</select></div>
<div><label>Tax code</label><input type="text" name="tax_code" size="10" value="{{ old('tax_code', $edit->tax_code ?? '') }}"></div><div><label>Min</label><input type="number" step="0.001" min="0" name="min_qty" style="width:90px" value="{{ old('min_qty', $edit->min_qty ?? '') }}"></div><div><label>Max</label><input type="number" step="0.001" min="0" name="max_qty" style="width:90px" value="{{ old('max_qty', $edit->max_qty ?? '') }}"></div>
<div><label><input type="checkbox" name="is_active" value="1" {{ ($edit->is_active ?? true) ? 'checked' : '' }}> Active</label></div></div>
<p><button class="btn primary">Save group</button> @if($edit)<a href="{{ route('inventory.groups') }}">Cancel</a>@endif</p></form>
@endif
@endsection
