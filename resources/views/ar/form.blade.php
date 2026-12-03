@extends('layouts.app')
@section('title', 'New customer invoice')
@section('content')
<h1>New customer invoice</h1>
<p class="sub">The invoice is charged to the customer's credit account. If it would take the account past its credit limit, or the account is on hold, it waits for approval by a second person.</p>
@if($errors->any())<div class="card err">{{ $errors->first() }}</div>@endif
<form method="post" action="{{ route('ar.store') }}" class="card">@csrf
<div class="row" style="gap:12px;flex-wrap:wrap;align-items:end">
<div style="min-width:240px"><label>Account</label><select name="account" required><option value=""></option>@foreach($names as $id => $n)<option value="{{ $id }}" {{ (int) old('account', $pick) === $id ? 'selected' : '' }}>{{ $n }}</option>@endforeach</select></div>
<div><label>Invoice date</label><input type="date" name="issue_date" value="{{ old('issue_date', now()->toDateString()) }}"></div>
<div><label>Due date (blank = account terms)</label><input type="date" name="due_date" value="{{ old('due_date') }}"></div>
<div><label>Customer reference (PO)</label><input name="reference" maxlength="60" value="{{ old('reference') }}"></div></div>
<div class="mt">@include('ar._lines', ['revenue' => $revenue, 'old' => old('lines'), 'idp' => 'ln'])</div>
<label>Notes on the invoice</label><input name="notes" maxlength="500" value="{{ old('notes') }}" style="width:100%">
<p class="mt"><button class="btn" name="then" value="draft">Save draft</button> <button class="btn primary" name="then" value="issue">Issue invoice</button></p></form>
@endsection
