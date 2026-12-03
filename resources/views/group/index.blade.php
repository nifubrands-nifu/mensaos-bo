@extends('layouts.app')
@section('title', 'Companies and intercompany')
@section('content')
@php($m = fn ($c) => number_format($c / 100, 2))
<h1>Companies and intercompany</h1>
<p class="sub">Each company keeps its own books: the ledger lines of its sites. Head-office lines and sites with no company belong to the home company. A charge or loan between two companies posts a balanced entry in each, in its own currency. The group reports (Finance Reports, Group and consolidation) translate everything into {{ $group }} with the approved exchange rates and remove what the companies owe each other.</p>
@if(session('ok'))<p class="ok">{{ session('ok') }}</p>@endif
@if($errors->any())<div class="card err">{{ $errors->first() }}</div>@endif
@if($can)
<form method="post" action="{{ route('group.save') }}" class="card">@csrf @if($edit)<input type="hidden" name="id" value="{{ $edit->id }}">@endif
<div class="row" style="gap:12px;flex-wrap:wrap;align-items:end">
<div><label>Code</label><input name="code" maxlength="12" value="{{ old('code', $edit->code ?? '') }}" style="width:110px" required></div>
<div style="flex:1;min-width:200px"><label>Name</label><input name="name" maxlength="120" value="{{ old('name', $edit->name ?? '') }}" required></div>
<div><label>Currency</label><select name="currency">@foreach($currencies as $c)<option {{ old('currency', $edit->currency ?? $group) === $c ? 'selected' : '' }}>{{ $c }}</option>@endforeach</select></div>
<div><label><input type="checkbox" name="is_home" value="1" {{ old('is_home', $edit->is_home ?? false) ? 'checked' : '' }}> Home company</label></div>
<button class="btn primary">{{ $edit ? 'Save company' : 'Add company' }}</button></div></form>
@endif
<div class="card"><table class="nodt"><thead><tr><th>Code</th><th>Company</th><th>Currency</th><th>Home</th><th></th></tr></thead><tbody>
@forelse($companies as $c)<tr><td>{{ $c->code }}</td><td>{{ $c->name }}</td><td>{{ $c->currency }}</td><td>{{ $c->is_home ? 'Yes' : '' }}</td><td>@if($can)<a href="{{ route('group.index', ['edit' => $c->id]) }}">Edit</a>@endif</td></tr>@empty<tr><td colspan="5" class="muted">No companies yet.</td></tr>@endforelse</tbody></table></div>
@if($companies->count())
<form method="post" action="{{ route('group.assign') }}" class="card">@csrf<h3 style="margin-top:0">Sites</h3>
<table class="nodt"><thead><tr><th>Site</th><th>Currency</th><th>Company</th></tr></thead><tbody>@foreach($sites as $s)<tr><td>{{ $s->name }}</td><td>{{ $s->currency }}</td><td>@if($can)<select name="site[{{ $s->id }}]"><option value="">Home company</option>@foreach($companies as $c)<option value="{{ $c->id }}" {{ $s->company_id === $c->id ? 'selected' : '' }}>{{ $c->code }} ({{ $c->currency }})</option>@endforeach</select>@else{{ $names[$s->company_id] ?? 'Home' }}@endif</td></tr>@endforeach</tbody></table>
@if($can)<p><button class="btn">Save sites</button></p>@endif</form>
@endif
@if($canPost && $companies->count() > 1)
<form method="post" action="{{ route('group.charge') }}" class="card">@csrf<h3 style="margin-top:0">Charge or loan between companies</h3>
<div class="row" style="gap:12px;flex-wrap:wrap;align-items:end">
<div><label>From (lender)</label><select name="from_company_id">@foreach($companies as $c)<option value="{{ $c->id }}">{{ $c->code }}</option>@endforeach</select></div>
<div><label>To (borrower)</label><select name="to_company_id">@foreach($companies as $c)<option value="{{ $c->id }}">{{ $c->code }}</option>@endforeach</select></div>
<div><label>Kind</label><select name="kind">@foreach($kinds as $k => $l)<option value="{{ $k }}">{{ $l }}</option>@endforeach</select></div>
<div><label>Date</label><input type="date" name="tx_date" value="{{ now()->toDateString() }}" max="{{ now()->toDateString() }}"></div>
<div><label>Amount (lender currency)</label><input name="amount" style="width:130px" required></div>
<div><label>Amount in borrower currency</label><input name="to_amount" style="width:130px" placeholder="by rate if blank"></div>
<div style="flex:1;min-width:200px"><label>For</label><input name="description" maxlength="200" required></div>
<button class="btn primary">Post</button></div></form>
@endif
<div class="card"><h3 style="margin-top:0">Intercompany transactions</h3><table class="nodt"><thead><tr><th>No.</th><th>Date</th><th>From</th><th>To</th><th>For</th><th class="r">Lender amount</th><th class="r">Borrower amount</th><th>Status</th><th></th></tr></thead><tbody>
@forelse($tx as $t)<tr><td>{{ $t->number }}</td><td>{{ $t->tx_date->toDateString() }}</td><td>{{ $names[$t->from_company_id] ?? '' }}</td><td>{{ $names[$t->to_company_id] ?? '' }}</td><td>{{ $t->description }}</td><td class="r">{{ $t->from_currency }} {{ $m($t->from_cents) }}</td><td class="r">{{ $t->to_currency }} {{ $m($t->to_cents) }}</td><td>{{ ucfirst($t->status) }}{{ $t->settled_on ? ' '.$t->settled_on->toDateString() : '' }}</td>
<td>@if($canPost && $t->status === 'open')<form method="post" action="{{ route('group.settle', $t) }}" class="inline">@csrf<input type="date" name="date" value="{{ now()->toDateString() }}" style="width:150px;display:inline-block"> <button class="btn" onclick="return confirm('Post the payment in both companies?')">Settle</button></form>@endif</td></tr>@empty<tr><td colspan="9" class="muted">None yet.</td></tr>@endforelse</tbody></table></div>
@endsection
