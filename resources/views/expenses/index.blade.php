@extends('layouts.app')
@section('title', 'Expenses')
@section('content')
<h1>Expenses</h1>
<p class="sub">Record what you spent, submit it, and finance pays it back once someone else approves it.</p>
<p><a class="btn primary" href="{{ route('expenses.new') }}">New claim</a></p>
<div class="card"><form method="get" class="row" style="gap:12px;align-items:end;flex-wrap:wrap">
@if($canSeeAll)<div><label>Show</label><select name="scope" onchange="this.form.submit()"><option value="">My claims</option><option value="all" {{ $all ? 'selected' : '' }}>All claims at my sites</option></select></div>@endif
<div><label>Status</label><select name="status" onchange="this.form.submit()"><option value="">All</option>@foreach(['draft','submitted','approved','rejected','paid','cancelled','voided'] as $s)<option value="{{ $s }}" {{ $status === $s ? 'selected' : '' }}>{{ ucfirst($s) }}</option>@endforeach</select></div></form></div>
@include('partials.date-range', ['dr' => $dr, 'action' => route('expenses.index'), 'keep' => ['scope' => request('scope'), 'status' => $status]])
<div class="card"><table><thead><tr><th>Claim</th><th>Date</th><th>By</th><th>Site</th><th>Category</th><th>Description</th><th>Status</th><th class="n">Amount</th><th></th></tr></thead><tbody>
@foreach($rows as $e)<tr><td><a href="{{ route('expenses.show', $e) }}">{{ $e->number }}</a></td><td>{{ $e->expense_date->toDateString() }}</td><td>{{ $e->claimant->name }}</td><td>{{ $siteNames[$e->site_id] ?? '' }}</td><td>{{ $e->category->name }}</td><td>{{ $e->description }}</td><td>{{ ucfirst($e->status) }}</td><td class="n">{{ $e->currency }} {{ number_format($e->amount_cents/100, 2) }}</td><td style="white-space:nowrap">@if($e->status === 'draft' && $e->claimant_id === auth()->id())<a class="btn" href="{{ route('expenses.edit', $e) }}">Edit</a> @endif @include('partials.txn-delete', ['type' => 'expense', 'm' => $e])</td></tr>@endforeach</tbody></table>
@if($rows->isEmpty())<p class="muted">No claims here yet.</p>@endif</div>
@if($canCats)
<form method="post" action="{{ route('expenses.category') }}" class="card" style="max-width:640px">@csrf
@if($editCat)<input type="hidden" name="id" value="{{ $editCat->id }}">@endif
<h3 style="margin-top:0">Categories</h3><p class="muted">{{ $cats->map(fn($c) => $c->name.($c->is_active ? '' : ' (off)'))->implode(', ') ?: 'None yet.' }}</p>
<div class="row" style="gap:12px;align-items:end;flex-wrap:wrap"><div style="flex:1;min-width:200px"><label>{{ $editCat ? 'Rename' : 'New category' }}</label><input type="text" name="name" maxlength="80" value="{{ $editCat->name ?? '' }}" required></div>
<div><label><input type="checkbox" name="is_active" value="1" {{ ($editCat->is_active ?? true) ? 'checked' : '' }}> Active</label></div><div><button class="btn">Save category</button></div></div>
<p class="muted">@foreach($cats as $c)<a href="{{ route('expenses.index', ['cat' => $c->id]) }}">Edit {{ $c->name }}</a> · @endforeach</p></form>
@endif
@endsection
