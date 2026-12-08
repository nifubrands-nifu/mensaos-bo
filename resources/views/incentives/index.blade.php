@extends('layouts.app')
@section('title', 'Incentive programs')
@section('content')
@php($m = fn ($c) => number_format($c / 100, 2))
@php($can = auth()->user()->allows('payroll.manage'))
<h1>Employee incentive programs</h1>
<p class="sub">Bonuses earned from closed till sales: a percentage of personal sales that rises with revenue, a bonus per item or per quantity, a share of what a kitchen or bar sells, a bonus per order. Information programs are shown but never paid.</p>
@if(session('ok'))<p class="ok">{{ session('ok') }}</p>@endif
@if($errors->any())<div class="card err">{{ $errors->first() }}</div>@endif
<p>@if($can)<a class="btn primary" href="{{ route('incentives.new') }}">New program</a>@endif</p>
<div class="card"><table><thead><tr><th>Program</th><th>Counts</th><th>Pays</th><th>Period</th><th>Valid</th><th></th></tr></thead><tbody>
@foreach($programs as $p)<tr><td><a href="{{ route('incentives.show', $p) }}">{{ $p->name }}</a> @unless($p->is_active)<span class="muted">(off)</span>@endunless @if($p->kind === 'info')<span class="muted">information</span>@endif</td>
<td>{{ \App\Services\IncentiveService::BASES[$p->basis] }}</td><td>{{ \App\Services\IncentiveService::MODES[$p->mode] }}</td><td>{{ \App\Services\IncentiveService::PERIODS[$p->period] }}</td><td>{{ $p->starts_on?->format('Y-m-d') ?? 'always' }} to {{ $p->ends_on?->format('Y-m-d') ?? 'open' }}</td><td>@if($can)<a href="{{ route('incentives.edit', $p) }}">Edit</a>@endif</td></tr>@endforeach</tbody></table>
@if($programs->isEmpty())<p class="muted">No programs yet.</p>@endif</div>
<div class="card"><h3 style="margin-top:0">Calculate and earned</h3>
<form method="post" action="{{ route('incentives.calculate') }}" class="inline">@csrf <input type="date" name="from" value="{{ $from }}"> to <input type="date" name="to" value="{{ $to }}"> @if($can)<button class="btn primary">Calculate</button>@endif <a class="btn" href="{{ route('incentives.index', ['from' => $from, 'to' => $to]) }}">Show</a></form>
<table><thead><tr><th>Person</th><th class="r">Earnings</th><th class="r">To pay</th></tr></thead><tbody>@foreach($earned as $e)<tr><td>{{ $names[$e->employee_id] ?? '?' }}</td><td class="r">{{ $e->n }}</td><td class="r">{{ $m($e->pay) }}</td></tr>@endforeach</tbody></table>
@if($earned->isEmpty())<p class="muted">Nothing calculated for these dates.</p>@endif</div>
@if($can && $runs->isNotEmpty())<div class="card"><h3 style="margin-top:0">Add unpaid incentives to a pay run</h3><p class="muted">Takes earnings dated inside the run's period, one earning per person. They are not added twice.</p>
@foreach($runs as $run)<form method="post" action="{{ route('incentives.payroll', $run) }}" style="display:inline">@csrf<button class="btn">{{ $run->number ?: 'Draft' }} · {{ $run->period_start->format('Y-m-d') }} to {{ $run->period_end->format('Y-m-d') }}</button></form> @endforeach</div>@endif
@endsection
