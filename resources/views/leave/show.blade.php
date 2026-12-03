@extends('layouts.app')
@section('title', $q->number)
@section('content')
@php($chip = ['requested' => 'warn', 'approved' => 'ok', 'rejected' => 'bad', 'cancelled' => 'mute'][$q->status] ?? 'mute')
@php($after = $balance - ($q->status === 'requested' ? $q->days : 0))
<div class="toolbar"><div><h1>{{ $q->number }} <span class="chip {{ $chip }}">{{ ucfirst($q->status) }}</span> @if($q->recommended_at)<span class="chip info">Recommended</span>@endif</h1>
<p class="sub" style="margin:0"><a href="{{ route('leave.balances', $e) }}">{{ $e->display_name }}</a> · {{ $type?->name }} · {{ $q->starts_on->format('D j M Y') }} to {{ $q->ends_on->format('D j M Y') }} · {{ $q->days }} working day(s)@if($q->half_day) (half day)@endif</p></div>
<a class="btn" href="{{ route('leave.index') }}">Back to leave</a></div>
<div class="row" style="gap:16px;flex-wrap:wrap;align-items:flex-start">
<div style="flex:2;min-width:320px">
 <div class="card"><h3 style="margin-top:0">Progress</h3>
 <ul class="timeline">@foreach($events as $ev)<li class="{{ $ev->kind }}"><b>{{ \App\Services\LeaveService::EVENTS[$ev->kind] ?? ucfirst($ev->kind) }} @if($ev->user_id)<span class="muted" style="font-weight:500">by {{ $users[$ev->user_id] ?? 'someone' }}</span>@endif</b>@if($ev->note)<span>{{ $ev->note }}</span><br>@endif<small>{{ $ev->created_at?->format('D j M Y, H:i') }}</small></li>@endforeach
 @if($q->status === 'requested')<li><b class="muted">Waiting for a decision</b><small>@if($needsRec && ! $q->recommended_at)A line manager must recommend it first.@elseif($q->recommended_at)Recommended and waiting for the approver.@else Waiting for an approver.@endif</small></li>@endif</ul></div>
 @if($q->status === 'requested')
 <div class="card"><h3 style="margin-top:0">Decide</h3>
  <div class="pills">
  @if($u->allows('hr.manage') && ! $q->recommended_at)<form method="post" action="{{ route('leave.recommend', $q) }}" class="inline row" style="gap:8px">@csrf<input type="text" name="note" maxlength="255" placeholder="Note (optional)" style="width:200px"><button class="btn">Recommend</button></form>@endif
  @if($u->allows('leave.approve'))<form method="post" action="{{ route('leave.act', [$q, 'approve']) }}" class="inline">@csrf<button class="btn primary">Approve</button></form>
  <form method="post" action="{{ route('leave.act', [$q, 'reject']) }}" class="inline row" style="gap:8px">@csrf<input type="text" name="reason" placeholder="Reason" required maxlength="255" style="width:200px"><button class="btn">Reject</button></form>@endif</div>
  @if($errors->has('form'))<div class="flash bad mt">{{ $errors->first('form') }}</div>@endif</div>
 @endif
 @if(in_array($q->status, ['requested', 'approved']) && $u->allows('hr.manage'))
 <div class="card"><h3 style="margin-top:0">Cancel this request</h3><form method="post" action="{{ route('leave.act', [$q, 'cancel']) }}" class="row" style="gap:8px">@csrf<input type="text" name="reason" placeholder="Reason" required maxlength="255"><button class="btn">Cancel request</button></form>@if($q->status === 'approved')<p class="muted" style="margin-bottom:0">The days go back to the balance.</p>@endif</div>
 @endif
</div>
<div style="flex:1;min-width:260px">
 <div class="card"><h3 style="margin-top:0">Balance</h3><table class="nodt"><tr><td>Available now</td><td class="n">{{ $balance }}</td></tr><tr><td>This request</td><td class="n">{{ $q->days }}</td></tr><tr><td>@if($q->status === 'requested')After approval @else Balance @endif</td><td class="n"><b>{{ $after }}</b></td></tr></table>
 @if($q->status === 'requested' && $after < 0 && $type && ! $type->allow_negative)<p class="flash warn" style="margin:10px 0 0">This would take the balance below zero, so approval will be refused.</p>@endif</div>
 <div class="card"><h3 style="margin-top:0">Cover</h3><p style="margin:0">{{ $cover ?? 'Nobody chosen' }}</p></div>
 <div class="card"><h3 style="margin-top:0">Same department, same dates</h3>
 @forelse($clashes as $c)<div style="margin-bottom:6px"><a href="{{ route('leave.show', $c) }}">{{ $names[$c->employee_id] ?? '' }}</a> <span class="chip {{ $c->status === 'approved' ? 'ok' : 'warn' }}">{{ $c->status }}</span><br><small class="muted">{{ $c->starts_on->format('j M') }} to {{ $c->ends_on->format('j M') }}</small></div>@empty<p class="muted" style="margin:0">No one else is off.</p>@endforelse</div>
 @if($q->note || $q->attachment_path)<div class="card"><h3 style="margin-top:0">Note and document</h3>@if($q->note)<p>{{ $q->note }}</p>@endif @if($q->attachment_path && $u->allows('hr.manage'))<a class="btn" href="{{ route('leave.file', $q) }}">Open {{ $q->attachment_name }}</a>@endif</div>@endif
</div></div>
@endsection
