@extends('layouts.app')
@section('title','Simulate access')
@section('content')
<h1>Simulate access</h1><p class="sub">Pick a person, optionally a site and a moment, and see exactly what they can do and which rule decides each answer. Nothing is changed.</p>
@include('access._nav')
<div class="card"><form method="get" class="row" style="gap:10px;flex-wrap:wrap;align-items:end">
<div><label>Person</label><select name="user" required><option value="">Choose…</option>@foreach($users as $x)<option value="{{ $x->id }}" {{ $u?->id === $x->id ? 'selected' : '' }}>{{ $x->name }} ({{ $x->role }})</option>@endforeach</select></div>
<div><label>Site</label><select name="site"><option value="">Any</option>@foreach($sites as $s)<option value="{{ $s->id }}" {{ $site === $s->id ? 'selected' : '' }}>{{ $s->name }}</option>@endforeach</select></div>
<div><label>When</label><input type="datetime-local" name="at" value="{{ $at->format('Y-m-d\TH:i') }}"></div>
<div><label>Check one permission</label><select name="permission"><option value="">All</option>@foreach($codes as $c => $l)<option value="{{ $c }}" {{ request('permission') === $c ? 'selected' : '' }}>{{ $c }}</option>@endforeach</select></div>
<button class="btn primary">Simulate</button></div></form></div>
@if($one)<div class="card"><h2><code>{{ $one['code'] }}</code>: {{ $one['allowed'] ? 'allowed' : 'denied' }}</h2><p>{{ $one['reason'] }}</p></div>@endif
@if($u)<div class="card"><h2>{{ $u->name }} at {{ $at->format('D d M H:i') }}{{ $site ? ' · '.$sites->firstWhere('id', $site)?->name : '' }}</h2><p>{{ collect($rows)->where('allowed', true)->count() }} of {{ count($rows) }} permissions allowed.</p>
<table><tr><th>Permission</th><th>Result</th><th>Decided by</th></tr>@foreach($rows as $c => $e)<tr><td><code>{{ $c }}</code></td><td>{!! $e['allowed'] ? '<span class="badge ok">allowed</span>' : '<span class="badge off">denied</span>' !!}</td><td style="font-size:12px">{{ $e['reason'] }}</td></tr>@endforeach</table></div>@endif
@endsection
