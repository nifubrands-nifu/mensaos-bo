@extends('layouts.app')
@section('title', 'Dimensions')
@section('content')
<h1>Dimensions</h1>
<p class="sub">Analytical tags carried by every journal line, next to the branch. The system tags its own postings with the company, the branch's outlet and (for sales) the revenue centre; manual journals choose them line by line. Departments come from HR ({{ $departments->count() }} defined).</p>
@if(session('ok'))<p class="ok">{{ session('ok') }}</p>@endif
@if($errors->any())<div class="card err">{{ $errors->first() }}</div>@endif
@if(auth()->user()->allows('accounting.manage'))
<form method="post" action="{{ route('accounting.dimensions.save') }}" class="card">@csrf @if($edit)<input type="hidden" name="id" value="{{ $edit->id }}">@endif
<div class="row" style="gap:12px;flex-wrap:wrap;align-items:end">
<div><label>Kind</label><select name="kind" @disabled($edit)>@foreach($kinds as $k => $l)<option value="{{ $k }}" {{ ($edit->kind ?? old('kind')) === $k ? 'selected' : '' }}>{{ $l }}</option>@endforeach</select>@if($edit)<input type="hidden" name="kind" value="{{ $edit->kind }}">@endif</div>
<div><label>Code</label><input type="text" name="code" maxlength="30" value="{{ old('code', $edit->code ?? '') }}" required style="width:120px"></div>
<div style="flex:1;min-width:200px"><label>Name</label><input type="text" name="name" maxlength="120" value="{{ old('name', $edit->name ?? '') }}" required></div>
<div><label>Branch (optional)</label><select name="site_id"><option value="">None</option>@foreach($sites as $s)<option value="{{ $s->id }}" {{ (string) ($edit->site_id ?? '') === (string) $s->id ? 'selected' : '' }}>{{ $s->name }}</option>@endforeach</select></div>
<div><label><input type="checkbox" name="is_active" value="1" {{ ($edit->is_active ?? true) ? 'checked' : '' }}> Active</label></div>
<div><button class="btn primary">{{ $edit ? 'Save' : 'Add' }}</button></div></div></form>
@endif
<div class="card"><table><thead><tr><th>Kind</th><th>Code</th><th>Name</th><th>Branch</th><th>Active</th><th></th></tr></thead><tbody>
@foreach($rows as $d)<tr><td>{{ $kinds[$d->kind] ?? $d->kind }}</td><td>{{ $d->code }}</td><td>{{ $d->name }}</td><td>{{ $sites->firstWhere('id', $d->site_id)->name ?? '' }}</td><td>{{ $d->is_active ? 'Yes' : 'No' }}</td><td>@if(auth()->user()->allows('accounting.manage'))<a href="{{ route('accounting.dimensions', ['edit' => $d->id]) }}">Edit</a>@endif</td></tr>@endforeach</tbody></table>
@if($rows->isEmpty())<p class="muted">None yet. The first posting creates the company, the branch outlets and the revenue centres for you.</p>@endif</div>
@endsection
