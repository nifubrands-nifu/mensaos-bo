@extends('layouts.app')
@section('title', 'Report builder')
@section('content')
<h1>Report builder</h1>
<p class="sub">Pick a report, choose and sort its columns, and save it. Dates are chosen each time you run it; the other choices are kept.</p>
@if($errors->has('form'))<div class="card err">{{ $errors->first('form') }}</div>@endif
<form method="get" class="card"><div class="row" style="gap:12px;align-items:end"><div><label>Report</label><select name="type" onchange="this.form.submit()">@foreach($types as $k => $t)<option value="{{ $k }}" {{ $type === $k ? 'selected' : '' }}>{{ $t[0] }}</option>@endforeach</select></div><noscript><button class="btn">Choose</button></noscript></div></form>
<form method="post" action="{{ route('stockreports.save') }}" class="card">@csrf<input type="hidden" name="type" value="{{ $type }}">
<div class="row" style="gap:12px;flex-wrap:wrap;align-items:end"><div style="flex:1;min-width:220px"><label>Name</label><input type="text" name="name" maxlength="80" required></div>
@php
$meta = $types[$type]; $f = [];
@endphp
@include('stockreports._filters')</div>
<h3>Columns</h3><p>@foreach($columns as $k => [$label, $kind])<label style="display:inline;margin-right:14px"><input type="checkbox" name="columns[]" value="{{ $k }}" checked> {{ $label }}</label>@endforeach</p>
<div class="row" style="gap:12px;align-items:end"><div><label>Sort by</label><select name="sort_col"><option value="">As shown</option>@foreach($columns as $k => [$label, $kind])<option value="{{ $k }}">{{ $label }}</option>@endforeach</select></div>
<div><label>Order</label><select name="sort_dir"><option value="asc">Smallest first</option><option value="desc">Largest first</option></select></div>
<div style="align-self:end"><label><input type="checkbox" name="shared" value="1"> Let others see it</label></div></div>
<p class="mt"><button class="btn primary">Save and run</button></p></form>
@endsection
