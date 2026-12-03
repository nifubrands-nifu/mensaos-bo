@extends('layouts.app')
@section('title', 'New leave request')
@section('content')
<h1>New leave request</h1>
<form method="post" action="{{ route('leave.create') }}" enctype="multipart/form-data" class="card" style="max-width:700px">@csrf
<label>Employee</label><select name="employee_id">@foreach($employees as $e)<option value="{{ $e->id }}" {{ (string) old('employee_id', $pick) === (string) $e->id ? 'selected' : '' }}>{{ $e->display_name }}</option>@endforeach</select>
<label>Leave type</label><select name="leave_type_id">@foreach($types as $t)<option value="{{ $t->id }}" {{ (string) old('leave_type_id') === (string) $t->id ? 'selected' : '' }}>{{ $t->name }}</option>@endforeach</select>
<div class="row" style="gap:12px;flex-wrap:wrap"><div><label>First day</label><input type="date" name="starts_on" value="{{ old('starts_on') }}" required></div><div><label>Last day</label><input type="date" name="ends_on" value="{{ old('ends_on') }}"></div>
<div><label><input type="checkbox" name="half_day" value="1" style="width:auto"> Half day (single date)</label></div></div>
<label>Who covers the shift (optional)</label><select name="cover_employee_id"><option value="">Nobody chosen</option>@foreach($cover as $c)<option value="{{ $c->id }}" {{ (string) old('cover_employee_id') === (string) $c->id ? 'selected' : '' }}>{{ $c->display_name }}</option>@endforeach</select>
<label>Supporting document (optional: PDF, JPG or PNG, 5 MB)</label><input type="file" name="file" accept=".pdf,.jpg,.jpeg,.png">
<label>Note</label><input type="text" name="note" maxlength="255" value="{{ old('note') }}">
<p class="mt"><button class="btn primary">Request</button> <a class="btn" href="{{ route('leave.index') }}">Cancel</a></p></form>
@endsection
