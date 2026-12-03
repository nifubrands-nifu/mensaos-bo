@extends('layouts.app')
@section('title', 'Budgets and forecasts')
@section('content')
<h1>Budgets and forecasts</h1>
<p class="sub">An annual budget by month and account, for one branch or the whole business, with optional department lines. Capital budgets use asset accounts. Once approved a budget is locked; revising it makes the next version.</p>
@if(session('ok'))<p class="ok">{{ session('ok') }}</p>@endif
@if($errors->any())<div class="card err">{{ $errors->first() }}</div>@endif
@if(auth()->user()->allows('accounting.post'))
<form method="post" action="{{ route('budgets.store') }}" class="card">@csrf
<div class="row" style="gap:12px;flex-wrap:wrap;align-items:end">
<div style="flex:1;min-width:200px"><label>Name</label><input name="name" maxlength="120" value="{{ old('name') }}" required></div>
<div><label>Year</label><input type="number" name="fiscal_year" min="2000" max="2100" value="{{ old('fiscal_year', now()->year) }}" style="width:90px"></div>
<div><label>Kind</label><select name="kind">@foreach($kinds as $k => $l)<option value="{{ $k }}">{{ $l }}</option>@endforeach</select></div>
<div><label>Branch</label><select name="site_id"><option value="">Whole business</option>@foreach($sites as $s)<option value="{{ $s->id }}">{{ $s->name }}</option>@endforeach</select></div>
<div><button class="btn primary">Create</button></div></div></form>
@endif
<div class="card"><table><thead><tr><th>Name</th><th>Year</th><th>Kind</th><th>Branch</th><th>Status</th></tr></thead><tbody>
@foreach($rows as $b)<tr><td><a href="{{ route('budgets.show', $b) }}">{{ $b->name }}</a></td><td>{{ $b->fiscal_year }}</td><td>{{ $kinds[$b->kind] }}</td><td>{{ $sites->firstWhere('id', $b->site_id)->name ?? 'Whole business' }}</td><td>{{ $b->status === 'approved' ? 'Approved v'.$b->version : 'Draft v'.$b->version }}</td></tr>@endforeach</tbody></table>
@if($rows->isEmpty())<p class="muted">No budgets yet.</p>@endif</div>
@endsection
