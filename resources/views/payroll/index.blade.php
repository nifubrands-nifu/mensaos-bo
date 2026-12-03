@extends('layouts.app')
@section('title', 'Pay runs')
@section('content')
<h1>Pay runs</h1>
@php($hist = $runs->take(12)->reverse()->values())
@if($hist->sum('gross_cents') > 0)<div class="chart-row">@include('partials.chart', ['title' => 'Gross and net pay by run', 'type' => 'bar', 'labels' => $hist->map(fn ($x) => $x->period_start->format('M y'))->all(), 'sets' => [['name' => 'Gross', 'values' => $hist->map(fn ($x) => $x->gross_cents / 100)->all()], ['name' => 'Net', 'values' => $hist->map(fn ($x) => $x->net_cents / 100)->all()]], 'fmt' => 'money', 'cur' => $currency])</div>@endif
<p class="sub">One run per calendar month. Prepare, calculate, have someone else approve, pay, then email the payslips.</p>
@if($canManage)
<form method="post" action="{{ route('payroll.create') }}" class="card" style="max-width:640px">@csrf
<h3 style="margin-top:0">New run</h3>
<div class="row" style="gap:12px;align-items:end;flex-wrap:wrap"><div><label>Month starting</label><input type="date" name="period_start" value="{{ old('period_start', $suggest) }}" required></div>
<div><label>Currency</label><input type="text" name="currency" maxlength="3" size="4" value="{{ old('currency', $currency) }}"></div><div><button class="btn primary">Create run</button></div></div>
<p class="muted">The month must have finished. Statutory rates are taken as they stood on its last day, so approve any new rate tables first.</p></form>
@endif
@include('partials.date-range', ['dr' => $dr, 'action' => route('payroll.index')])
<div class="card"><table><thead><tr><th>Run</th><th>Period</th><th>Status</th><th class="n">Payslips</th><th class="n">Gross</th><th class="n">Net pay</th><th class="n">Employer cost</th><th></th></tr></thead><tbody>
@foreach($runs as $r)<tr><td><a href="{{ route('payroll.show', $r) }}">{{ $r->number }}</a></td><td>{{ $r->period_start->format('M Y') }}</td><td>{{ ucfirst($r->status) }}@if($r->issues) · <span class="muted">{{ count($r->issues) }} issue(s)</span>@endif</td><td class="n">{{ $r->payslip_count }}</td>
<td class="n">{{ number_format($r->gross_cents/100, 2) }}</td><td class="n">{{ number_format($r->net_cents/100, 2) }}</td><td class="n">{{ number_format($r->employer_cost_cents/100, 2) }}</td><td style="white-space:nowrap">@if($canManage && in_array($r->status, ['draft','calculated']))<a class="btn" href="{{ route('payroll.edit', $r) }}">Edit</a> @endif @include('partials.txn-delete', ['type' => 'payroll_run', 'm' => $r])</td></tr>@endforeach</tbody></table>
@if($runs->isEmpty())<p class="muted">No pay runs yet. First enter and approve the statutory rate tables, give each person a pay profile, then create a run.</p>@endif</div>
@endsection
