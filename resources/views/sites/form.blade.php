@extends('layouts.app')
@section('title','Site')
@section('content')
<h1>{{ $site ? 'Edit site' : 'New site' }}</h1>
<div class="card" style="max-width:560px"><form method="post" action="{{ $site ? route('sites.update', $site) : route('sites.store') }}">@csrf @if($site) @method('PUT') @endif
<label>Code</label><input type="text" name="code" value="{{ old('code', $site?->code) }}" {{ $site ? 'readonly' : 'required' }}>
<label>Name</label><input type="text" name="name" value="{{ old('name', $site?->name) }}" required>
<label>Timezone</label><input type="text" name="timezone" value="{{ old('timezone', $site?->timezone ?? 'Africa/Nairobi') }}" required>
<label>Currency code</label><input type="text" name="currency" value="{{ old('currency', $site?->currency ?? 'KES') }}" required>
<label>Latitude (delivery zones, and the weather in the forecast)</label><input type="text" name="latitude" value="{{ old('latitude', $site?->latitude) }}" placeholder="-1.2921">
<label>Longitude</label><input type="text" name="longitude" value="{{ old('longitude', $site?->longitude) }}" placeholder="36.8219">
@if($site)<label class="check mt"><input type="checkbox" name="is_active" value="1" {{ $site->is_active ? 'checked' : '' }}> Active</label>@endif
<p class="mt"><button class="btn primary">Save</button> <a class="btn" href="{{ route('sites.index') }}">Cancel</a></p></form></div>
@endsection
