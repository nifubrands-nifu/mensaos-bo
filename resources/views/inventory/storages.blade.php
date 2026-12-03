@extends('layouts.app')
@section('title', 'Storages')
@section('content')
<h1>Storages</h1>
<p class="sub">Where stock is kept and accounted. Every site has a default storage; add a kitchen, bar or dry store when you want to count and cost them separately. Stock received, wasted or counted without naming a storage goes to the site's default.</p>
@if(session('ok'))<p class="ok">{{ session('ok') }}</p>@endif
@if($errors->has('form'))<p class="err">{{ $errors->first('form') }}</p>@endif
<div class="card"><table><thead><tr><th>Site</th><th>Code</th><th>Name</th><th>Kind</th><th class="n">Stock value</th><th>Responsible for shortages</th><th></th></tr></thead><tbody>
@foreach($rows as $s)<tr><td>{{ $sites->firstWhere('id', $s->site_id)?->name }}</td><td>{{ $s->code }}{{ $s->is_default ? ' (default)' : '' }}</td><td>{{ $s->name }}{!! $s->is_active ? '' : ' <span class="badge off">Off</span>' !!}</td><td>{{ $kinds[$s->kind] ?? '' }}{!! $s->purpose === 'revenue' ? ' <span class="badge">Revenue</span>' : ' <span class="badge off">Cost</span>' !!}</td><td class="n">{{ number_format(($value[$s->id] ?? 0)/100, 2) }}</td>
<td>@foreach(($resp[$s->id] ?? collect()) as $rp){{ $names[$rp->employee_id] ?? '' }} @if($canEdit)<form method="post" action="{{ route('inventory.storages.responsible', $s) }}" style="display:inline">@csrf<input type="hidden" name="employee_id" value="{{ $rp->employee_id }}"><input type="hidden" name="remove" value="1"><button class="btn small">×</button></form>@endif, @endforeach
@if($canEdit)<form method="post" action="{{ route('inventory.storages.responsible', $s) }}" style="display:inline">@csrf<select name="employee_id"><option value="">Add…</option>@foreach($employees as $e)<option value="{{ $e->id }}">{{ $e->display_name }}</option>@endforeach</select><button class="btn small">Add</button></form>@endif</td>
<td>@if($canEdit)<a href="{{ route('inventory.storages', ['edit' => $s->id]) }}">Edit</a>@endif</td></tr>@endforeach</tbody></table></div>
@if($canEdit)
<form method="post" action="{{ route('inventory.storages.save') }}" class="card" style="max-width:760px">@csrf @if($edit)<input type="hidden" name="id" value="{{ $edit->id }}">@endif<h3 style="margin-top:0">{{ $edit ? 'Edit '.$edit->name : 'New storage' }}</h3>
<div class="row" style="gap:12px;flex-wrap:wrap;align-items:end">@if(! $edit)<div><label>Site</label><select name="site_id">@foreach($sites as $s)<option value="{{ $s->id }}">{{ $s->name }}</option>@endforeach</select></div>@endif
<div><label>Code</label><input type="text" name="code" size="10" value="{{ old('code', $edit->code ?? '') }}" required></div><div><label>Name</label><input type="text" name="name" value="{{ old('name', $edit->name ?? '') }}" required></div>
<div><label>Kind</label><select name="kind">@foreach($kinds as $k => $l)<option value="{{ $k }}" {{ ($edit->kind ?? 'store') === $k ? 'selected' : '' }}>{{ $l }}</option>@endforeach</select></div>
<div><label>Purpose</label><select name="purpose">@foreach(\App\Services\StorageService::PURPOSES as $k => $l)<option value="{{ $k }}" {{ ($edit->purpose ?? 'cost') === $k ? 'selected' : '' }}>{{ $l }}</option>@endforeach</select></div>
<div><label>Production places it serves (revenue only: place codes or type:bar, type:kitchen… comma separated; blank = every place no other store claims)</label><input type="text" name="production_places" size="34" value="{{ old('production_places', $edit->production_places ?? '') }}"></div>
<div><label>Deducts for these tills (revenue only, terminal codes, comma separated; blank = any)</label><input type="text" name="sale_terminals" size="28" value="{{ old('sale_terminals', $edit->sale_terminals ?? '') }}"></div>
<div><label><input type="checkbox" name="is_default" value="1" {{ ($edit->is_default ?? false) ? 'checked' : '' }}> Default for the site</label></div><div><label><input type="checkbox" name="is_active" value="1" {{ ($edit->is_active ?? true) ? 'checked' : '' }}> Active</label></div><div><button class="btn primary">Save</button></div></div></form>
@endif
@endsection
