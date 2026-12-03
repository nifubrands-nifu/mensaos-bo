@extends('layouts.app')
@section('title','Audit')
@section('content')
<h1>Audit log</h1><p class="sub">Append-only. Who did what, with before and after.</p>
<form class="row card" method="get"><div><label>Action starts with</label><input type="text" name="action" value="{{ $f['action'] ?? '' }}"></div><div><label>Entity</label><input type="text" name="entity_type" value="{{ $f['entity_type'] ?? '' }}"></div><button class="btn primary">Filter</button></form>
<div class="card"><table><tr><th>When (UTC)</th><th>Who</th><th>Action</th><th>Entity</th><th>Reason</th><th>Change</th></tr>
@foreach($entries as $e)<tr><td>{{ $e->created_at->format('Y-m-d H:i:s') }}</td><td>{{ $e->actor?->name ?? 'system / site' }}</td><td>{{ $e->action }}</td><td>{{ $e->entity_type }} {{ $e->entity_id }}</td><td>{{ $e->reason }}</td>
<td class="muted" style="max-width:380px;word-break:break-word">@if($e->before_json)<div>was {{ json_encode($e->before_json) }}</div>@endif @if($e->after_json)<div>now {{ json_encode($e->after_json) }}</div>@endif</td></tr>@endforeach</table>{{ $entries->links() }}</div>
@endsection
