@extends('layouts.app')
@section('title', 'Import customers')
@section('content')
<h1>Import customers</h1>
<p class="sub">Header row with: {{ implode(', ', $columns) }} (only display_name is required). Rows that look like existing customers (same phone, email or card) are skipped and listed with the reason. Nothing is saved until you confirm.</p>
@if($errors->has('form'))<p class="err">{{ $errors->first('form') }}</p>@endif
@if(! ($done ?? false))
<form method="post" action="{{ route('customers.import') }}" enctype="multipart/form-data" class="card">@csrf<div class="row" style="gap:12px;align-items:end"><div><label>CSV file</label><input type="file" name="file" accept=".csv,text/csv"></div><div><button class="btn">Check file</button></div></div>
<label>…or paste CSV</label><textarea name="csv" rows="6">{{ $csv }}</textarea></form>
@endif
@if($preview)
<div class="card"><h3 style="margin-top:0">{{ ($done ?? false) ? 'Imported' : 'Preview' }}: {{ $preview['new'] }} {{ ($done ?? false) ? 'created' : 'to create' }}, {{ $preview['skipped'] }} skipped</h3>
<table><thead><tr><th>Line</th><th>Name</th><th>Result</th></tr></thead><tbody>@foreach($preview['rows'] as $r)<tr><td>{{ $r['line'] }}</td><td>{{ $r['data']['display_name'] ?? '' }}</td><td>{{ $r['status'] === 'new' ? (($done ?? false) ? 'Created' : 'Will be created') : 'Skipped: '.$r['message'] }}</td></tr>@endforeach</tbody></table>
@if(! ($done ?? false) && $preview['new'] > 0)<form method="post" action="{{ route('customers.import') }}">@csrf<input type="hidden" name="apply" value="1"><input type="hidden" name="csv" value="{{ $csv }}"><button class="btn primary">Import {{ $preview['new'] }} customers</button></form>@endif</div>
@endif
@endsection
