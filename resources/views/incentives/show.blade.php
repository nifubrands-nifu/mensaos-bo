@extends('layouts.app')
@section('title', $p->name)
@section('content')
@php($m = fn ($c) => number_format($c / 100, 2))
<h1>{{ $p->name }}</h1>
<p class="sub">{{ \App\Services\IncentiveService::BASES[$p->basis] }} · {{ \App\Services\IncentiveService::MODES[$p->mode] }} · {{ \App\Services\IncentiveService::PERIODS[$p->period] }} · {{ $p->kind === 'info' ? 'information only' : 'paid' }}@if($p->restrict_on !== 'none') · only {{ $p->restrict_on }}: {{ implode(', ', (array) $p->restrictions) }}@endif</p>
@if(session('ok'))<p class="ok">{{ session('ok') }}</p>@endif
<p><a class="btn" href="{{ route('incentives.index') }}">All programs</a> @if(auth()->user()->allows('payroll.manage'))<a class="btn" href="{{ route('incentives.edit', $p) }}">Edit</a>@endif</p>
<form method="get" class="inline"><input type="date" name="from" value="{{ $from }}"> to <input type="date" name="to" value="{{ $to }}"> <button class="btn">Show</button></form>
<div class="card"><table><thead><tr><th>Date</th><th>Person</th><th>For</th><th class="r">Sales</th><th class="r">Earned</th><th>How</th><th></th></tr></thead><tbody>
@foreach($rows as $a)<tr><td>{{ $a->business_date?->format('Y-m-d') }}</td><td>{{ $names[$a->employee_id] ?? '?' }}</td><td>{{ $a->label }}</td><td class="r">{{ $m($a->basis_cents) }}</td><td class="r">{{ $m($a->amount_cents) }}</td><td>{{ $a->note }}</td><td>{{ $a->payroll_adjustment_id ? 'In payroll' : ($a->payable ? '' : 'Info') }}</td></tr>@endforeach</tbody></table>
@if($rows->isEmpty())<p class="muted">No earnings for these dates. Use Calculate on the programs page.</p>@endif</div>
@endsection
