@extends('layouts.app')
@section('title', 'Leave')
@section('content')
<div class="toolbar"><div><h1>Leave</h1><p class="sub" style="margin:0">From request to approval. Requests count working days only (rest days and the holidays below are left out); approving takes the days from the balance.</p></div>
<div class="pills"><span class="seg"><a class="on" href="{{ route('leave.index') }}">List</a><a href="{{ route('leave.calendar') }}">Calendar</a></span>@if($u->allows('hr.manage'))<a class="btn primary" href="{{ route('leave.new') }}">+ New request</a>@endif</div></div>
<div class="kpis">
<a class="kpi warn" href="{{ route('leave.index', ['status' => 'requested']) }}"><div><small>Waiting for a decision</small><b>{{ (int) ($counts['requested'] ?? 0) }}</b></div><i>◔</i></a>
<a class="kpi ok" href="{{ route('leave.index', ['status' => 'approved']) }}"><div><small>Approved</small><b>{{ (int) ($counts['approved'] ?? 0) }}</b></div><i>✓</i></a>
<a class="kpi" href="{{ route('leave.calendar') }}"><div><small>Off today</small><b>{{ $offToday }}</b></div><i>☀</i></a>
<a class="kpi bad" href="{{ route('leave.index', ['status' => 'rejected']) }}"><div><small>Rejected</small><b>{{ (int) ($counts['rejected'] ?? 0) }}</b></div><i>✕</i></a></div>
<div class="pills" style="margin-bottom:14px">@foreach(['' => 'All', 'requested' => 'Waiting', 'approved' => 'Approved', 'rejected' => 'Rejected', 'cancelled' => 'Cancelled'] as $k => $l)<a class="pill {{ ($status ?? '') === (string) $k ? 'on' : '' }}" href="{{ route('leave.index', $k ? ['status' => $k] : []) }}">{{ $l }}</a>@endforeach</div>
<div class="card"><table class="nodt"><tr><th>Request</th><th>Employee</th><th>Type</th><th>From</th><th>To</th><th class="n">Days</th><th>Status</th><th></th></tr>
@foreach($rows as $q)<tr><td><a href="{{ route('leave.show', $q) }}">{{ $q->number }}</a></td><td><a href="{{ route('leave.balances', $q->employee_id) }}">{{ $names[$q->employee_id] ?? '' }}</a></td><td>{{ $typeNames[$q->leave_type_id] ?? '' }}</td><td>{{ $q->starts_on?->format('Y-m-d') }}</td><td>{{ $q->ends_on?->format('Y-m-d') }}</td><td class="n">{{ $q->days }}</td><td><span class="chip {{ ['requested' => 'warn', 'approved' => 'ok', 'rejected' => 'bad'][$q->status] ?? 'mute' }}">{{ $q->status }}</span>@if($q->recommended_at && $q->status === 'requested') <span class="chip info">recommended</span>@endif @if($q->status_reason)<div class="muted">{{ $q->status_reason }}</div>@endif</td>
<td>
@if($q->status === 'requested' && $u->allows('leave.approve'))<form method="post" action="{{ route('leave.act', [$q, 'approve']) }}" class="inline">@csrf<button class="btn primary">Approve</button></form>
<form method="post" action="{{ route('leave.act', [$q, 'reject']) }}" class="inline">@csrf<input type="text" name="reason" placeholder="Reason" required maxlength="255" style="width:120px;display:inline-block"> <button class="btn">Reject</button></form>@endif
@if(in_array($q->status, ['requested', 'approved']) && $u->allows('hr.manage'))<form method="post" action="{{ route('leave.act', [$q, 'cancel']) }}" class="inline">@csrf<input type="text" name="reason" placeholder="Reason" required maxlength="255" style="width:120px;display:inline-block"> <button class="btn">Cancel</button></form>@endif
</td></tr>@endforeach</table>
@if($rows->isEmpty())<p class="muted">No leave requests.</p>@endif</div>
<div class="row" style="gap:16px;flex-wrap:wrap;align-items:flex-start">
<div class="card" style="flex:2;min-width:320px"><h3 style="margin-top:0">Leave types</h3>
<table class="nodt"><tr><th>Code</th><th>Name</th><th>Paid</th><th class="n">Per year</th><th>Below zero</th><th></th></tr>
@foreach($types as $t)<tr><td>{{ $t->code }}</td><td>{{ $t->name }} @unless($t->is_active)<span class="muted">(off)</span>@endunless</td><td>{{ $t->is_paid ? 'yes' : 'no' }}</td><td class="n">{{ $t->annual_days }}</td><td>{{ $t->allow_negative ? 'allowed' : 'no' }}</td><td></td></tr>@endforeach</table>
@if($u->allows('hr.approve'))
<form method="post" action="{{ route('leave.type.save') }}" class="row" style="gap:8px;flex-wrap:wrap;align-items:flex-end;margin-top:10px">@csrf
<div><label>Code</label><input type="text" name="code" maxlength="20" required style="width:90px"></div><div><label>Name</label><input type="text" name="name" maxlength="80" required></div>
<div><label>Days per year</label><input type="number" step="0.5" min="0" name="annual_days" value="0" style="width:90px"></div>
<div><label><input type="checkbox" name="is_paid" value="1" checked style="width:auto"> Paid</label></div><div><label><input type="checkbox" name="allow_negative" value="1" style="width:auto"> May go below zero</label></div><div><button class="btn">Add type</button></div></form>
<form method="post" action="{{ route('leave.grant') }}" class="inline" style="margin-top:10px" onsubmit="return confirm('Grant each type\'s yearly days to every active employee who has not had that year\'s grant?')">@csrf<input type="number" name="year" value="{{ now()->year }}" style="width:90px;display:inline-block"> <button class="btn">Grant annual leave</button></form>@endif</div>
<div class="card" style="flex:1;min-width:260px"><h3 style="margin-top:0">Holidays this year</h3>
@foreach($holidays as $h)<div>{{ $h->on_date->format('Y-m-d') }} {{ $h->name }} @if($u->allows('hr.manage'))<form method="post" action="{{ route('leave.holiday.remove', $h) }}" class="inline">@csrf<button class="btn">Remove</button></form>@endif</div>@endforeach
@if($u->allows('hr.manage'))<form method="post" action="{{ route('leave.holiday.add') }}" class="inline" style="margin-top:8px">@csrf<input type="date" name="on_date" required style="width:150px;display:inline-block"> <input type="text" name="name" placeholder="Name" required maxlength="80" style="width:140px;display:inline-block"> <button class="btn">Add</button></form>@endif</div></div>
@endsection
