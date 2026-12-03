@extends('layouts.app')
@section('title', 'New requisition')
@section('content')
<h1>New requisition</h1>
@if($errors->has('form'))<div class="card err">{{ $errors->first('form') }}</div>@endif
<form method="post" action="{{ route('req.store') }}" class="card">@csrf
<div class="row" style="gap:12px;flex-wrap:wrap"><div><label>Asking site</label><select name="requesting_site_id" required>@foreach($mine as $s)<option value="{{ $s->id }}" {{ (int) old('requesting_site_id') === $s->id ? 'selected' : '' }}>{{ $s->code }} · {{ $s->name }}</option>@endforeach</select></div>
<div><label>Supplying site</label><select name="supplying_site_id" required>@foreach($sites as $s)<option value="{{ $s->id }}" {{ (int) old('supplying_site_id') === $s->id ? 'selected' : '' }}>{{ $s->code }} · {{ $s->name }}</option>@endforeach</select></div>
<div><label>Needed by</label><input type="date" name="needed_by" value="{{ old('needed_by') }}"></div><div style="flex:1;min-width:220px"><label>Notes</label><input type="text" name="notes" maxlength="255" value="{{ old('notes') }}"></div></div>
@include('requisitions._lines', ['existing' => $existing])
<p class="mt"><button class="btn primary">Save draft</button> <a class="btn" href="{{ route('req.index') }}">Back</a></p></form>
@endsection
