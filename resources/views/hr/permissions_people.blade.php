@extends('layouts.app')
@section('title', 'Personal till permissions')
@section('content')
@include('access._nav')
<h1>Personal till permissions</h1>
<p class="muted">Each person follows their role. Add a personal Permitted or Forbidden where they differ; personal settings win.</p>
<p><a class="btn" href="{{ route('hr.perms') }}">Role grid</a></p>
<div class="card"><h3 style="margin-top:0">Back Office users with till access</h3>
<table class="nodt"><tr><th>User</th><th>Role at the till</th><th>Personal settings</th><th></th></tr>
@foreach($users as $x)<tr><td>{{ $x->name }} @if($x->role === 'owner')<span class="muted">(Owner: everything)</span>@endif</td><td>{{ $x->role === 'owner' ? 'Owner' : (($tpl[$x->pos_role_template_id]->name ?? null) ?: 'Everything a manager can do') }}</td><td>{{ $userN[$x->id] ?? 0 }}</td><td><a class="btn" href="{{ route('hr.perms.person', ['user', $x->id]) }}">Open</a></td></tr>@endforeach</table></div>
<div class="card"><h3 style="margin-top:0">Employees</h3>
<table class="nodt"><tr><th>Employee</th><th>Role template</th><th>Personal settings</th><th></th></tr>
@foreach($employees as $e)<tr><td>{{ $e->display_name }} <span class="muted">{{ $e->number }}</span></td><td>{{ ($tpl[$e->pos_role_template_id]->name ?? null) ?: 'none' }}</td><td>{{ $empN[$e->id] ?? 0 }}</td><td><a class="btn" href="{{ route('hr.perms.person', ['employee', $e->id]) }}">Open</a></td></tr>@endforeach</table></div>
@endsection
