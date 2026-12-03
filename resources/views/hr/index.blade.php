@extends('layouts.app')
@section('title', 'HR')
@section('content')
<h1>People</h1>
<p class="sub">The employee directory and who may sign in to the POS. Payroll and attendance are separate from this record.</p>
<div class="chart-row">
@include('partials.chart', ['title' => 'People by status', 'type' => 'donut', 'labels' => collect(\App\Services\HrService::STATUSES)->values()->all(), 'values' => collect(\App\Services\HrService::STATUSES)->keys()->map(fn ($k) => (int) ($counts[$k] ?? 0))->all()])
@include('partials.chart', ['title' => 'Active people by department', 'type' => 'hbar', 'labels' => array_keys($byDept), 'values' => array_values($byDept)])
</div>
<div class="row" style="gap:12px;flex-wrap:wrap">
@foreach(\App\Services\HrService::STATUSES as $k => $label)<a class="card" style="min-width:130px;text-decoration:none" href="{{ route('hr.employees', ['status' => $k]) }}"><div class="muted">{{ $label }}</div><div style="font-size:28px">{{ (int) ($counts[$k] ?? 0) }}</div></a>@endforeach</div>
<p>@if($u->allows('hr.manage'))<a class="btn primary" href="{{ route('hr.new') }}">Add an employee</a> @endif<a class="btn" href="{{ route('hr.employees') }}">Directory</a> <a class="btn" href="{{ route('hr.setup') }}">Departments, titles and POS roles</a></p>
<div class="card"><h3 style="margin-top:0">Active people who cannot sign in to the POS</h3>
@if($issues->isEmpty())<p class="muted">Every active employee can sign in where assigned.</p>@else<table class="nodt"><tr><th>Employee</th><th>Why not</th></tr>@foreach($issues as [$emp, $why])<tr><td><a href="{{ route('hr.show', $emp) }}">{{ $emp->display_name }}</a> <span class="muted">{{ $emp->number }}</span></td><td>{{ implode('; ', $why) }}</td></tr>@endforeach</table>@endif</div>
@if($u->allows('hr.documents'))
<div class="card"><h3 style="margin-top:0">Documents expired or expiring within {{ config('backoffice.hr.doc_warn_days') }} days</h3>
@if($docs->isEmpty())<p class="muted">Nothing is due.</p>@else<table class="nodt"><tr><th>Employee</th><th>Document</th><th>Expires</th></tr>@foreach($docs as $d)<tr><td><a href="{{ route('hr.show', $d->employee_id) }}">{{ $names[$d->employee_id] ?? '' }}</a></td><td>{{ $d->title }}</td><td>{{ $d->expires_on?->format('Y-m-d') }} @if($d->expires_on?->isPast())<span class="badge" style="background:#fbe1dd;color:var(--bad)">expired</span>@endif</td></tr>@endforeach</table>@endif</div>
@endif
@endsection
