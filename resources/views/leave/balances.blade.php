@extends('layouts.app')
@section('title', $e->display_name.' leave')
@section('content')
<h1>{{ $e->display_name }}: leave balances</h1>
<div class="card"><table class="nodt"><tr><th>Type</th><th class="n">Balance</th><th class="n">Waiting for approval</th><th class="n">Available</th></tr>
@foreach($types as $t)<tr><td>{{ $t->name }}</td><td class="n">{{ $bal[$t->id]['balance'] }}</td><td class="n">{{ $bal[$t->id]['pending'] }}</td><td class="n">{{ $bal[$t->id]['balance'] - $bal[$t->id]['pending'] }}</td></tr>@endforeach</table></div>
@if($u->allows('hr.manage'))
<form method="post" action="{{ route('leave.adjust', $e) }}" class="card row" style="gap:8px;flex-wrap:wrap;align-items:flex-end">@csrf
<div><label>Type</label><select name="leave_type_id">@foreach($types as $t)<option value="{{ $t->id }}">{{ $t->name }}</option>@endforeach</select></div>
<div><label>Days (+ or -)</label><input type="number" step="0.5" name="days" style="width:100px" required></div><div style="flex:1;min-width:200px"><label>Reason</label><input type="text" name="reason" maxlength="255" required></div><div><button class="btn">Post adjustment</button></div></form>
@endif
<div class="card"><h3 style="margin-top:0">Ledger</h3><table class="nodt"><tr><th>When</th><th>Type</th><th>Kind</th><th class="n">Days</th><th>Reason</th></tr>
@foreach($ledger as $l)<tr><td>{{ $l->created_at?->format('Y-m-d') }}</td><td>{{ $typeNames[$l->leave_type_id] ?? '' }}</td><td>{{ $l->kind }}</td><td class="n">{{ $l->days > 0 ? '+' : '' }}{{ $l->days }}</td><td>{{ $l->reason }}</td></tr>@endforeach</table>
@if($ledger->isEmpty())<p class="muted">No entries yet.</p>@endif</div>
<p><a class="btn" href="{{ route('hr.show', $e) }}">Back to employee</a> <a class="btn" href="{{ route('leave.index') }}">All leave</a></p>
@endsection
