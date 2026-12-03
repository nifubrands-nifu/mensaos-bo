@extends('layouts.app')
@section('title', $e ? 'Edit '.$e->number : 'New expense claim')
@section('content')
<h1>{{ $e ? 'Edit '.$e->number : 'New expense claim' }}</h1>
<form method="post" action="{{ $e ? route('expenses.update', $e) : route('expenses.create') }}" class="card" style="max-width:760px">@csrf
<div class="row" style="gap:12px;flex-wrap:wrap">
<div style="flex:1;min-width:200px"><label>Site</label><select name="site_id">@foreach($sites as $s)<option value="{{ $s->id }}" {{ (int) old('site_id', $e->site_id ?? 0) === $s->id ? 'selected' : '' }}>{{ $s->name }} ({{ $s->currency }})</option>@endforeach</select></div>
<div style="flex:1;min-width:200px"><label>Category</label><select name="expense_category_id">@foreach($cats as $c)<option value="{{ $c->id }}" {{ (int) old('expense_category_id', $e->expense_category_id ?? 0) === $c->id ? 'selected' : '' }}>{{ $c->name }}</option>@endforeach</select></div>
<div style="width:170px"><label>Date spent</label><input type="date" name="expense_date" max="{{ now()->toDateString() }}" value="{{ old('expense_date', optional($e->expense_date ?? null)->toDateString() ?? now()->toDateString()) }}" required></div></div>
<label>What was it for?</label><input type="text" name="description" maxlength="255" value="{{ old('description', $e->description ?? '') }}" required>
<div class="row" style="gap:12px;flex-wrap:wrap"><div style="width:180px"><label>Total paid (tax included)</label><input type="number" step="0.01" min="0" name="amount" value="{{ old('amount', isset($e) ? $e->amount_cents / 100 : '') }}" required></div>
<div style="width:180px"><label>Of which tax</label><input type="number" step="0.01" min="0" name="tax" value="{{ old('tax', isset($e) ? $e->tax_cents / 100 : '') }}"></div>
<div style="flex:1;min-width:200px"><label>Receipt or invoice number</label><input type="text" name="receipt_ref" maxlength="80" value="{{ old('receipt_ref', $e->receipt_ref ?? '') }}"></div></div>
<p class="mt"><button class="btn primary">Save draft</button> <a class="btn" href="{{ route('expenses.index') }}">Cancel</a></p></form>
@endsection
