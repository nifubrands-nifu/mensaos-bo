@extends('layouts.app')
@section('title', 'New price list')
@section('content')
<h1>New supplier price list</h1>
@if($errors->has('form'))<div class="card err">{{ $errors->first('form') }}</div>@endif
<form method="post" action="{{ route('spl.store') }}" class="card">@csrf
<div class="row" style="gap:12px;flex-wrap:wrap"><div><label>Supplier</label><select name="supplier_id" required>@foreach($suppliers as $s)<option value="{{ $s->id }}" {{ (int) old('supplier_id') === $s->id ? 'selected' : '' }}>{{ $s->name }}</option>@endforeach</select></div>
<div style="width:240px"><label>Name</label><input type="text" name="name" maxlength="100" required value="{{ old('name') }}"></div>
<div><label>Starts on</label><input type="date" name="effective_from" required value="{{ old('effective_from', now()->toDateString()) }}"></div>
<div style="flex:1;min-width:220px"><label>Note</label><input type="text" name="note" maxlength="255" value="{{ old('note') }}"></div></div>
@include('prices._lines', ['existing' => collect()])
<p class="mt"><button class="btn primary">Save draft</button> <a class="btn" href="{{ route('spl.index') }}">Back</a></p></form>
@endsection
