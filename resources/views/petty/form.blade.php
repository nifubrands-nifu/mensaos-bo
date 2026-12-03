@extends('layouts.app')
@section('title', $v ? 'Edit '.$v->number : 'New petty cash voucher')
@section('content')
<h1>{{ $v ? 'Edit '.$v->number : 'New petty cash voucher' }}</h1>
@if($errors->any())<div class="card err">{{ $errors->first() }}</div>@endif
<form method="post" action="{{ $v ? route('petty.update', $v) : route('petty.create') }}" class="card" style="max-width:780px">@csrf
<div class="row" style="gap:12px;flex-wrap:wrap">
<div style="flex:1;min-width:220px"><label>Paid from</label><select name="financial_account_id" required>@foreach($locations as $a)<option value="{{ $a->id }}" {{ (int) old('financial_account_id', $v->financial_account_id ?? 0) === $a->id ? 'selected' : '' }}>{{ $a->name }} ({{ $a->currency }})</option>@endforeach</select></div>
<div style="flex:1;min-width:200px"><label>Site (when the location is head office)</label><select name="site_id"><option value="">Same as the location</option>@foreach($sites as $s)<option value="{{ $s->id }}" {{ (int) old('site_id', $v->site_id ?? 0) === $s->id ? 'selected' : '' }}>{{ $s->name }}</option>@endforeach</select></div>
<div style="width:170px"><label>Date</label><input type="date" name="voucher_date" max="{{ now()->toDateString() }}" value="{{ old('voucher_date', optional($v->voucher_date ?? null)->toDateString() ?? now()->toDateString()) }}" required></div></div>
<div class="row" style="gap:12px;flex-wrap:wrap"><div style="flex:1;min-width:220px"><label>Paid to</label><input type="text" name="payee" maxlength="120" value="{{ old('payee', $v->payee ?? '') }}" required></div>
<div style="flex:1;min-width:200px"><label>Category</label><select name="expense_category_id">@foreach($cats as $c)<option value="{{ $c->id }}" {{ (int) old('expense_category_id', $v->expense_category_id ?? 0) === $c->id ? 'selected' : '' }}>{{ $c->name }}</option>@endforeach</select></div></div>
<label>What is it for?</label><input type="text" name="description" maxlength="255" value="{{ old('description', $v->description ?? '') }}" required>
<div class="row" style="gap:12px;flex-wrap:wrap"><div style="width:180px"><label>Amount (tax included)</label><input type="number" step="0.01" min="0" name="amount" value="{{ old('amount', isset($v) ? $v->amount_cents / 100 : '') }}" required></div>
<div style="width:180px"><label>Of which tax</label><input type="number" step="0.01" min="0" name="tax" value="{{ old('tax', isset($v) ? $v->tax_cents / 100 : '') }}"></div>
<div style="flex:1;min-width:200px"><label>Receipt or invoice number</label><input type="text" name="receipt_ref" maxlength="80" value="{{ old('receipt_ref', $v->receipt_ref ?? '') }}"></div></div>
<p class="mt"><button class="btn primary" name="submit_now" value="1">Save and send for approval</button> <button class="btn">Save as draft</button> <a class="btn" href="{{ route('petty.index') }}">Cancel</a></p></form>
@endsection
