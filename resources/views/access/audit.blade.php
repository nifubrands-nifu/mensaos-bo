@extends('layouts.app')
@section('title','Access audit')
@section('content')
<h1>Access audit</h1><p class="sub">Every change to designations, personal exceptions, policies and reviews: who, what changed, and why.</p>
@include('access._nav')
<div class="card"><form method="get" class="row" style="gap:10px;align-items:end"><div><label>Action</label><select name="action"><option value="">All</option>@foreach($actions as $a)<option value="{{ $a }}" {{ request('action') === $a ? 'selected' : '' }}>{{ $a }}</option>@endforeach</select></div><div><label>Person / designation</label><input type="text" name="who" value="{{ request('who') }}"></div><button class="btn">Filter</button></form></div>
<div class="card"><table><tr><th>When</th><th>Who</th><th>Action</th><th>About</th><th>Reason</th><th>Change</th></tr>
@forelse($entries as $e)<tr><td>{{ $e->created_at->format('d M Y H:i') }}</td><td>{{ $e->actor?->name ?? '—' }}</td><td><code>{{ $e->action }}</code></td><td>{{ $e->entity_id }}</td><td>{{ $e->reason }}</td><td style="font-size:12px;max-width:340px;word-break:break-word"><details><summary>Details</summary><div>Before: {{ json_encode($e->before_json) }}</div><div>After: {{ json_encode($e->after_json) }}</div></details></td></tr>@empty<tr><td colspan="6" class="muted">No access changes yet.</td></tr>@endforelse</table>{{ $entries->links() }}</div>
@endsection
