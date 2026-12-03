@extends('layouts.app')
@section('title','Access control')
@section('content')
<div class="row" style="align-items:center"><div><h1>Access control</h1><p class="sub">A <strong>designation</strong> is a named set of permissions (what used to be a fixed role). Each person has one main designation, can hold extra ones for a period, and can have personal exceptions.</p></div>@if(auth()->user()->allows('access.manage'))<a class="btn primary" href="{{ route('access.create') }}">New designation</a>@endif</div>
@include('access._nav')
@if(session('ok'))<div class="flash ok">{{ session('ok') }}</div>@endif
@if($pending)<div class="flash bad">{{ $pending }} critical permission request(s) are waiting for a second person to approve. Open the person's access page to decide.</div>@endif
<div class="card"><table><tr><th>Designation</th><th>Code</th><th>Permissions</th><th>People (main)</th><th>People (extra)</th><th>Status</th><th></th></tr>
@foreach($designations as $d)<tr><td>{{ $d->name }}@if($d->description)<br><span class="muted">{{ $d->description }}</span>@endif</td><td><code>{{ $d->code }}</code></td>
<td>{{ $d->is_protected ? 'Everything' : $d->grants_count }}</td><td>{{ $main[$d->code] ?? 0 }}</td><td>{{ $extra[$d->id] ?? 0 }}</td>
<td>@if($d->is_protected)<span class="badge ok">Protected</span>@elseif($d->is_system)<span class="badge">Built-in</span>@else<span class="badge">Custom</span>@endif @unless($d->is_active)<span class="badge off">Off</span>@endunless</td>
<td class="right"><a class="btn sm" href="{{ route('access.designation', $d) }}">{{ auth()->user()->allows('access.manage') && !$d->is_protected ? 'Edit' : 'Open' }}</a></td></tr>@endforeach</table></div>
<p class="muted">People are assigned a main designation on the <a href="{{ route('users.index') }}">Users</a> page; extra designations and personal exceptions are on each person's Access page.</p>
@endsection
