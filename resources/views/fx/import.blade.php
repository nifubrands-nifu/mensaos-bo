@extends('layouts.app')
@section('title', 'Import exchange rates')
@section('content')
<h1>Import exchange rates</h1>
<p class="sub">A CSV with a header row: <code>base, quote, rate, effective_at</code> and optionally <code>kind, expires_at, note</code>. Times are in {{ $tz }} (like 2026-12-31 08:30). Every row is checked; if any row is wrong nothing is saved and the problems are listed by row. Good rows become pending rates that someone else must approve.</p>
@if($errors->has('form'))<div class="card err">{{ $errors->first('form') }}</div>@endif
@if($errors->has('file'))<div class="card err">{{ $errors->first('file') }}</div>@endif
@if($result && $result['errors'])
<div class="card err"><h3 style="margin-top:0">Nothing was saved: {{ count($result['errors']) }} problem{{ count($result['errors']) === 1 ? '' : 's' }}</h3>
<table class="nodt"><tr><th>Row</th><th>Problem</th></tr>@foreach($result['errors'] as $e)<tr><td>{{ $e['row'] }}</td><td>{{ $e['message'] }}</td></tr>@endforeach</table></div>
@endif
<form method="post" action="{{ route('fx.import') }}" enctype="multipart/form-data" class="card" style="max-width:600px">@csrf
<div><label>CSV file</label><input type="file" name="file" accept=".csv,text/csv" required></div>
<p class="mt"><button class="btn primary">Check and import</button> <a class="btn" href="{{ route('fx.index') }}">Back</a></p></form>
@endsection
