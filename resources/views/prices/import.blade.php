@extends('layouts.app')
@section('title', 'Import a price list')
@section('content')
<h1>Import a supplier price list</h1>
<p class="sub">A CSV with a header row: <code>item_code, price</code> and optionally <code>min_qty, supplier_code</code>. Every row is checked; if any row is wrong nothing is saved and the problems are listed by row. A good file becomes a draft you can review.</p>
@if($errors->has('form'))<div class="card err">{{ $errors->first('form') }}</div>@endif
@if($errors->has('file'))<div class="card err">{{ $errors->first('file') }}</div>@endif
@if($result && $result['errors'])
<div class="card err"><h3 style="margin-top:0">Nothing was saved: {{ count($result['errors']) }} problem{{ count($result['errors']) === 1 ? '' : 's' }}</h3>
<table class="nodt"><tr><th>Row</th><th>Problem</th></tr>@foreach($result['errors'] as $e)<tr><td>{{ $e['row'] }}</td><td>{{ $e['message'] }}</td></tr>@endforeach</table></div>
@endif
<form method="post" action="{{ route('spl.import') }}" enctype="multipart/form-data" class="card" style="max-width:800px">@csrf
<div class="row" style="gap:12px;flex-wrap:wrap"><div><label>Supplier</label><select name="supplier_id" required>@foreach($suppliers as $s)<option value="{{ $s->id }}" {{ (int) old('supplier_id') === $s->id ? 'selected' : '' }}>{{ $s->name }}</option>@endforeach</select></div>
<div style="width:240px"><label>Name</label><input type="text" name="name" maxlength="100" required value="{{ old('name') }}"></div><div><label>Starts on</label><input type="date" name="effective_from" required value="{{ old('effective_from', now()->toDateString()) }}"></div>
<div><label>CSV file</label><input type="file" name="file" accept=".csv,text/csv" required></div></div>
<p class="mt"><button class="btn primary">Check and import</button> <a class="btn" href="{{ route('spl.index') }}">Back</a></p></form>
@endsection
