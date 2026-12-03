@extends('layouts.app')
@section('title', $d ? $d->name : 'New designation')
@section('content')
<h1>{{ $d ? $d->name : 'New designation' }}</h1>
@include('access._nav')
@if(session('ok'))<div class="flash ok">{{ session('ok') }}</div>@endif
@php($can = auth()->user()->allows('access.manage'))
@if(!$d)
<div class="card" style="max-width:560px"><form method="post" action="{{ route('access.store') }}">@csrf
<label>Name</label><input type="text" name="name" value="{{ old('name') }}" required maxlength="80" placeholder="e.g. Head chef">
<label>Code <span class="muted">(optional; this is what is stored on the person. Letters, digits, underscore)</span></label><input type="text" name="code" value="{{ old('code') }}" maxlength="40">
<label>What it is for</label><input type="text" name="description" value="{{ old('description') }}" maxlength="255">
<label>Start from another designation <span class="muted">(you can only copy permissions you hold yourself)</span></label><select name="copy_from"><option value="">Start empty</option>@foreach($all->where('is_protected', false) as $x)<option value="{{ $x->id }}">{{ $x->name }}</option>@endforeach</select>
<p class="mt"><button class="btn primary">Create</button> <a class="btn" href="{{ route('access.index') }}">Cancel</a></p></form></div>
@elseif($d->is_protected)
<div class="card"><p>The <strong>Owner</strong> designation always has every permission, including ones added later, and cannot be edited, switched off or given as an extra designation. At least one active owner must always be able to sign in.</p><p class="muted">People: {{ $people->pluck('name')->join(', ') ?: 'none' }}</p></div>
@else
<form method="post" action="{{ route('access.update', $d) }}">@csrf @method('PUT')<input type="hidden" name="version" value="{{ $d->version }}">
<div class="card"><label>Name</label><input type="text" name="name" value="{{ old('name', $d->name) }}" required maxlength="80" {{ $can ? '' : 'readonly' }}>
<label>What it is for</label><input type="text" name="description" value="{{ old('description', $d->description) }}" maxlength="255" {{ $can ? '' : 'readonly' }}>
<p class="muted">Code <code>{{ $d->code }}</code> · {{ $d->is_system ? 'built-in' : 'custom' }} · version {{ $d->version }} · {{ $d->is_active ? 'on' : 'off' }}. <strong>Deny</strong> always beats Allow. A condition limits when the permission works (days and hours).</p></div>
<div class="card"><h2>What it can do</h2>@include('access._grants', ['readonly' => !$can])
@if($can)<p class="mt"><button class="btn primary">Review the change</button> <span class="muted">You will see who is affected before anything is saved.</span></p>@endif</div></form>
<div class="card"><h2>Who has it</h2><p><strong>Main designation:</strong> {{ $people->pluck('name')->join(', ') ?: 'nobody' }}</p><p><strong>Extra designation:</strong> {{ $extraPeople->map(fn ($x) => $x->user->name)->join(', ') ?: 'nobody' }}</p></div>
@if($can)<div class="card"><h2>More</h2><div class="row" style="gap:8px;flex-wrap:wrap">
<form method="post" action="{{ route('access.toggle', $d) }}">@csrf<input type="text" name="reason" placeholder="Reason" required style="width:180px"> <button class="btn">{{ $d->is_active ? 'Switch off' : 'Switch on' }}</button></form>
@if($d->is_system)<form method="post" action="{{ route('access.reset', $d) }}" onsubmit="return confirm('Put this designation back to what the product ships with?')">@csrf<input type="text" name="reason" placeholder="Reason" required style="width:180px"> <button class="btn">Reset to template</button></form>@endif
@unless($d->is_system)<form method="post" action="{{ route('access.destroy', $d) }}" onsubmit="return confirm('Delete this designation?')">@csrf @method('DELETE')<input type="text" name="reason" placeholder="Reason" required style="width:180px"> <button class="btn">Delete</button></form>@endunless
<a class="btn" href="{{ route('access.compare', ['a' => 'd:'.$d->id]) }}">Compare or copy</a></div></div>@endif
@endif
@endsection
