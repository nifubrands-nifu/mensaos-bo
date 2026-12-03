@extends('layouts.app')
@section('title', 'Employees')
@section('content')
@php($q = request()->except('view'))
@php($cstate = ['expired' => ['bad', 'Certificate expired'], 'failed' => ['bad', 'Test failed'], 'missing' => ['bad', 'Certificate missing'], 'expiring' => ['warn', 'Expiring soon'], 'pending' => ['info', 'Result pending'], 'valid' => ['ok', 'Certificates valid'], 'none' => ['mute', '']])
<div class="toolbar"><div><h1>Employees</h1><p class="sub" style="margin:0">{{ $rows->count() }} {{ \Illuminate\Support\Str::plural('person', $rows->count()) }} · the people who work for you</p></div>
<div class="pills"><span class="seg"><a class="{{ $view === 'cards' ? 'on' : '' }}" href="{{ route('hr.employees', $q) }}">Cards</a><a class="{{ $view === 'list' ? 'on' : '' }}" href="{{ route('hr.employees', $q + ['view' => 'list']) }}">List</a></span>
@if($u->allows('hr.manage'))<a class="btn primary" href="{{ route('hr.new') }}">+ Add an employee</a>@endif</div></div>
<form method="get" class="card toolbar" style="padding:14px 18px"><input type="hidden" name="view" value="{{ $view }}">
<input type="search" name="q" value="{{ $f['q'] ?? '' }}" placeholder="Search by name, number or email" style="min-width:240px">
<select name="status"><option value="">All statuses</option>@foreach(\App\Services\HrService::STATUSES as $k => $l)<option value="{{ $k }}" {{ ($f['status'] ?? '') === $k ? 'selected' : '' }}>{{ $l }}</option>@endforeach</select>
<select name="site"><option value="">All sites</option>@foreach($sites as $s)<option value="{{ $s->id }}" {{ (string) ($f['site'] ?? '') === (string) $s->id ? 'selected' : '' }}>{{ $s->name }}</option>@endforeach</select>
<select name="department_id"><option value="">All departments</option>@foreach($departments as $d)<option value="{{ $d->id }}" {{ (string) ($f['department_id'] ?? '') === (string) $d->id ? 'selected' : '' }}>{{ $d->name }}</option>@endforeach</select>
<select name="job_title_id"><option value="">All job titles</option>@foreach($titles as $t)<option value="{{ $t->id }}" {{ (string) ($f['job_title_id'] ?? '') === (string) $t->id ? 'selected' : '' }}>{{ $t->name }}</option>@endforeach</select>
<button class="btn">Filter</button></form>
@if($rows->isEmpty())<div class="card"><p class="muted" style="margin:0">No employees match.</p></div>
@elseif($view === 'cards')
<div class="pgrid">
@foreach($rows as $e)
@php($st = ['active' => 'ok', 'pending' => 'info', 'suspended' => 'warn', 'left' => 'mute'][$e->status] ?? 'mute')
@php($cs = $compliance[$e->id] ?? 'none')
<div class="pcard"><span class="chip {{ $st }} st">{{ ucfirst($e->status) }}</span>
 <div class="top"><div class="avatar">{{ mb_strtoupper(mb_substr($e->first_name ?: $e->display_name, 0, 1).mb_substr($e->last_name ?: '', 0, 1)) }}</div>
  <div><h4><a href="{{ route('hr.show', $e) }}" style="color:inherit;text-decoration:none">{{ $e->display_name }}</a></h4><div class="role">{{ $titleNames[$e->job_title_id] ?? 'No job title' }}</div></div></div>
 <dl><div><dt>Department</dt><dd>{{ $depNames[$e->department_id] ?? '—' }}</dd></div><div><dt>Joined</dt><dd>{{ $e->start_date?->format('j M Y') ?? '—' }}</dd></div>
  <div><dt>Number</dt><dd>{{ $e->number }}</dd></div><div><dt>Site</dt><dd>{{ $siteNames[$assign[$e->id] ?? 0] ?? '—' }}</dd></div></dl>
 <div class="contact"><span>✉ {{ $e->email ?: 'No email' }}</span><span>☎ {{ $e->phone ?: 'No phone' }}</span></div>
 @if(($cstate[$cs][1] ?? '') !== '')<div><a href="{{ route('hr.show', $e) }}#certs" class="chip {{ $cstate[$cs][0] }}" style="text-decoration:none">{{ $cstate[$cs][1] }}</a></div>@endif
 <div class="acts">@if($u->allows('hr.manage'))<a class="btn" href="{{ route('hr.edit', $e) }}">Edit</a>@endif<a class="btn solid" href="{{ route('hr.show', $e) }}">View</a></div></div>
@endforeach</div>
@else
<div class="card"><table><thead><tr><th>Number</th><th>Name</th><th>Job title</th><th>Department</th><th>Status</th><th>Certificates</th><th>Start</th></tr></thead><tbody>
@foreach($rows as $e)@php($cs = $compliance[$e->id] ?? 'none')<tr><td>{{ $e->number }}</td><td><a href="{{ route('hr.show', $e) }}">{{ $e->display_name }}</a></td><td>{{ $titleNames[$e->job_title_id] ?? '' }}</td><td>{{ $depNames[$e->department_id] ?? '' }}</td><td>{{ $e->status }}</td><td>@if(($cstate[$cs][1] ?? '') !== '')<span class="chip {{ $cstate[$cs][0] }}">{{ $cstate[$cs][1] }}</span>@endif</td><td>{{ $e->start_date?->format('Y-m-d') }}</td></tr>@endforeach</tbody></table></div>
@endif
@endsection
