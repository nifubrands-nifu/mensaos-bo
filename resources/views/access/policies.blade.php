@extends('layouts.app')
@section('title','Security policies')
@section('content')
<h1>Security policies</h1><p class="sub">Rules that apply to everyone except owners and that no designation or personal exception can override.</p>
@include('access._nav')
@if(session('ok'))<div class="flash ok">{{ session('ok') }}</div>@endif
@php($can = auth()->user()->allows('access.manage'))
<form method="post" action="{{ route('access.policies.save') }}">@csrf
<div class="card"><h2>Personal exceptions</h2><label>Longest a personal Allow may last (days, 0 = no limit)</label><input type="number" name="max_override_days" value="{{ $p['max_override_days'] }}" min="0" max="3650" style="width:120px" {{ $can ? '' : 'disabled' }}>
<label class="check mt"><input type="checkbox" name="critical_approval" value="1" {{ $p['critical_approval'] ? 'checked' : '' }} {{ $can ? '' : 'disabled' }}> A critical permission given to one person needs a second person to approve</label></div>
<div class="card"><h2>Owner only</h2><p class="muted">Ticked permissions work for owners only, whatever a designation says. (The permission to manage access itself cannot be listed here.)</p>
@foreach($groups as $module => $codes)<details><summary><strong>{{ $module }}</strong></summary>@foreach($codes as $c => $l)<label class="check"><input type="checkbox" name="owner_only[]" value="{{ $c }}" {{ in_array($c, $p['owner_only']) || in_array($c, $p['deny']) ? 'checked' : '' }} {{ $can || $c === 'access.manage' ? '' : 'disabled' }} {{ $c === 'access.manage' ? 'disabled' : '' }}> <code>{{ $c }}</code> {{ $l }}</label>@endforeach</details>@endforeach</div>
@if($can)<div class="card"><label>Why are you changing the policies?</label><input type="text" name="reason" required maxlength="255" style="max-width:420px"> <button class="btn primary">Save policies</button></div>@endif</form>
@endsection
