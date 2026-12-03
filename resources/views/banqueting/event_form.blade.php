@extends('layouts.app')
@section('title', $e ? 'Edit '.$e->number : 'New event')
@section('content')
@php($local = $e ? $e->starts_at->copy()->setTimezone($tz) : null)
@php($localEnd = $e ? $e->ends_at->copy()->setTimezone($tz) : null)
<h1>{{ $e ? 'Edit '.$e->number : 'New event' }}</h1>
@if($e && $e->status === 'quoted')<div class="card warn">Changing a quoted event withdraws its quotation. You will need to quote again.</div>@endif
@if($errors->has('form'))<div class="card err">{{ $errors->first('form') }}</div>@endif
<form method="post" action="{{ $e ? route('bq.event.update', $e) : route('bq.event.store') }}" class="card" style="max-width:1000px">@csrf
@if($key)<input type="hidden" name="key" value="{{ $key }}">@endif
<div class="row" style="gap:12px;flex-wrap:wrap">
@if($e)<input type="hidden" name="site_id" value="{{ $e->site_id }}">@else
<div style="width:200px"><label>Site</label><select name="site_id" required>@foreach($sites as $s)<option value="{{ $s->id }}" {{ (int) old('site_id') === $s->id ? 'selected' : '' }}>{{ $s->code }} · {{ $s->name }}</option>@endforeach</select></div>@endif
<div style="width:230px"><label>Venue</label><select name="venue_id" required>@foreach($venues as $v)<option value="{{ $v->id }}" {{ (int) old('venue_id', $e?->venue_id) === $v->id ? 'selected' : '' }}>{{ $v->name }} ({{ $v->seated_capacity }} seated)</option>@endforeach</select></div>
<div style="width:260px"><label>Event name</label><input type="text" name="name" maxlength="120" required value="{{ old('name', $e?->name) }}"></div>
<div style="width:150px"><label>Kind</label><select name="kind">@foreach(\App\Services\EventService::KINDS as $k => $v)<option value="{{ $k }}" {{ old('kind', $e?->kind) === $k ? 'selected' : '' }}>{{ $v }}</option>@endforeach</select></div>
@if(! $e)<div style="width:190px"><label>Customer number</label><input type="text" name="customer" required value="{{ old('customer') }}"></div>
<div style="width:230px"><label>&nbsp;</label><label style="font-weight:400"><input type="checkbox" name="bill_to_account" value="1" {{ old('bill_to_account') ? 'checked' : '' }}> Bill the balance to their corporate account</label></div>@endif
<div style="width:150px"><label>Date (site time)</label><input type="date" name="date" required value="{{ old('date', $local?->format('Y-m-d')) }}"></div>
<div style="width:110px"><label>Starts</label><input type="time" name="start_time" required value="{{ old('start_time', $local?->format('H:i')) }}"></div>
<div style="width:110px"><label>Ends</label><input type="time" name="end_time" required value="{{ old('end_time', $localEnd?->format('H:i')) }}"></div>
<div style="width:110px"><label>Guests expected</label><input type="number" name="guests_expected" min="1" required value="{{ old('guests_expected', $e?->guests_expected) }}"></div>
<div style="width:120px"><label>Guaranteed</label><input type="number" name="guests_guaranteed" min="1" value="{{ old('guests_guaranteed', $e?->guests_guaranteed) }}"></div>
<div style="flex:1;min-width:260px"><label>Dietary notes</label><input type="text" name="dietary_notes" maxlength="500" value="{{ old('dietary_notes', $e?->dietary_notes) }}"></div>
<div style="flex:1;min-width:260px"><label>Notes</label><input type="text" name="notes" maxlength="500" value="{{ old('notes', $e?->notes) }}"></div></div>
<p class="mt"><button class="btn primary">{{ $e ? 'Save' : 'Create enquiry' }}</button> <a class="btn" href="{{ $e ? route('bq.event', $e) : route('bq.events') }}">Back</a></p></form>
@endsection
