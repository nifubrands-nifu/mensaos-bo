@extends('layouts.app')
@section('title', $e ? 'Edit '.$e->display_name : 'New employee')
@section('content')
<h1>{{ $e ? 'Edit '.$e->display_name : 'New employee' }}</h1>
<form method="post" action="{{ $e ? route('hr.update', $e) : route('hr.create') }}" class="card" style="max-width:820px">@csrf
<div class="row" style="gap:12px;flex-wrap:wrap">
<div style="flex:1;min-width:180px"><label>First name</label><input type="text" name="first_name" maxlength="60" value="{{ old('first_name', $e->first_name ?? '') }}" required></div>
<div style="flex:1;min-width:180px"><label>Last name</label><input type="text" name="last_name" maxlength="60" value="{{ old('last_name', $e->last_name ?? '') }}" required></div>
<div style="flex:1;min-width:180px"><label>Name shown on the POS</label><input type="text" name="display_name" maxlength="80" value="{{ old('display_name', $e->display_name ?? '') }}" placeholder="first and last name"></div></div>
<div class="row" style="gap:12px;flex-wrap:wrap">
<div style="flex:1;min-width:200px"><label>Email</label><input type="email" name="email" maxlength="150" value="{{ old('email', $e->email ?? '') }}"></div>
<div style="flex:1;min-width:200px"><label>Phone</label><input type="text" name="phone" maxlength="40" value="{{ old('phone', $e->phone ?? '') }}"></div></div>
<div class="row" style="gap:12px;flex-wrap:wrap">
<div style="flex:1;min-width:200px"><label>Job title</label><select name="job_title_id"><option value=""></option>@foreach($titles as $t)<option value="{{ $t->id }}" {{ (string) old('job_title_id', $e->job_title_id ?? '') === (string) $t->id ? 'selected' : '' }}>{{ $t->name }}</option>@endforeach</select></div>
<div style="flex:1;min-width:200px"><label>Department @unless($e->exists ?? false)<small class="muted">(gives the employee number, e.g. 1001-1)</small>@endunless</label><select name="department_id" @unless($e->exists ?? false) required @endunless><option value=""></option>@foreach($departments as $d)<option value="{{ $d->id }}" {{ (string) old('department_id', $e->department_id ?? '') === (string) $d->id ? 'selected' : '' }}>{{ $d->name }}</option>@endforeach</select></div>
<div style="flex:1;min-width:200px"><label>Reports to</label><select name="manager_id"><option value=""></option>@foreach($managers as $m)@if(! $e || $m->id !== $e->id)<option value="{{ $m->id }}" {{ (string) old('manager_id', $e->manager_id ?? '') === (string) $m->id ? 'selected' : '' }}>{{ $m->display_name }}</option>@endif @endforeach</select></div></div>
<div class="row" style="gap:12px;flex-wrap:wrap">
@unless($e)<div style="flex:1;min-width:200px"><label>Starts at site</label><select name="site_id">@foreach($sites as $s)<option value="{{ $s->id }}" {{ (string) old('site_id') === (string) $s->id ? 'selected' : '' }}>{{ $s->name }}</option>@endforeach</select></div>@endunless
<div style="width:170px"><label>Start date</label><input type="date" name="start_date" value="{{ old('start_date', $e?->start_date?->format('Y-m-d')) }}"></div>
<div style="width:170px"><label>End date</label><input type="date" name="end_date" value="{{ old('end_date', $e?->end_date?->format('Y-m-d')) }}"></div>
<div style="flex:1;min-width:200px"><label>Back-office login (optional)</label><select name="user_id"><option value=""></option>@foreach($users as $u)<option value="{{ $u->id }}" {{ (string) old('user_id', $e->user_id ?? '') === (string) $u->id ? 'selected' : '' }}>{{ $u->name }}</option>@endforeach</select></div></div>
<p class="mt"><button class="btn primary">Save</button> <a class="btn" href="{{ $e ? route('hr.show', $e) : route('hr.employees') }}">Cancel</a></p></form>
@endsection
