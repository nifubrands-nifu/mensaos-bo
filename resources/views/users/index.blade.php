@extends('layouts.app')
@section('title','Users')
@section('content')
<div class="row" style="align-items:center"><div><h1>Users</h1><p class="sub">Back Office and POS sign-ins. Each person can use the Back Office, the POS, or both. (Employees with a PIN from HR also sign in at the till.)</p></div><a class="btn primary" href="{{ route('users.create') }}">New user</a></div>
<div class="card"><table><tr><th>Name</th><th>Username / email</th><th>Signs in to</th><th>Role</th><th>Sites</th><th></th></tr>
@foreach($users as $u)<tr><td>{{ $u->name }} @unless($u->is_active)<span class="badge off">Off</span>@endunless</td><td>{{ $u->username ? $u->username.' · ' : '' }}{{ $u->email }}</td><td>@if($u->bo_access)<span class="badge ok">Back Office</span>@endif @if($u->pos_access)<span class="badge ok">POS</span>@endif</td><td>{{ $u->role }}@if($u->extraDesignations()->count()) <span class="muted">+{{ $u->extraDesignations()->count() }}</span>@endif</td><td>{{ ($u->all_sites || $u->isOwner()) ? 'All sites' : ($u->sites->pluck('code')->join(', ') ?: 'none') }}</td><td class="right"><a class="btn sm" href="{{ route('users.edit', $u) }}">Edit</a>@if(auth()->user()->allows('access.view')) <a class="btn sm" href="{{ route('access.user', $u) }}">Access</a>@endif</td></tr>@endforeach</table></div>
<div class="card"><h2>What each role can do</h2><p class="muted">Roles are now designations you can edit, extend and review. <a href="{{ route('access.index') }}">Open Access control</a> to see and change what each one can do.</p></div>
@endsection
