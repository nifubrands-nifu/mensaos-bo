@extends('layouts.app')
@section('title', 'People')
@section('content')
@include('access._nav')
<h1>People</h1>
<p class="muted">Each person follows their designation. Open a person to give extra designations for a period, or personal Permitted and Forbidden settings that win over the designation. Till (POS) rights for people are under <a href="{{ route('hr.perms.people') }}">Till people &amp; personal settings</a>.</p>
<div class="card"><table class="nodt"><tr><th>Person</th><th>Main designation</th><th>Extra designations</th><th>Personal settings</th><th></th></tr>
@foreach($users as $u)<tr><td>{{ $u->name }}<br><span class="muted">{{ $u->email }}</span>@unless($u->is_active) <span class="badge off">Off</span>@endunless</td><td>{{ $designations[$u->role] ?? $u->role }}</td><td>{{ $extra[$u->id] ?? 0 }}</td><td>{{ $over[$u->id] ?? 0 }}</td><td class="right"><a class="btn sm" href="{{ route('access.user', $u) }}">Open</a></td></tr>@endforeach</table></div>
@endsection
