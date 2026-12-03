@extends('layouts.app')
@section('title', 'Pay profiles')
@section('content')
<h1>Pay profiles</h1>
<p class="sub">How each person is paid, with dated changes. A person without a profile blocks the pay run until you set one (or mark them as not paid through payroll).</p>
<div class="card"><table><thead><tr><th>Employee</th><th>Pay</th><th class="n">Rate</th><th>Since</th><th>KRA PIN</th></tr></thead><tbody>
@foreach($employees as $e)@php $p = $profiles[$e->id] ?? null; @endphp<tr><td><a href="{{ route('payroll.employee', $e) }}">{{ $e->display_name }}</a> <span class="muted">{{ $e->number }}</span></td>
<td>{{ $p ? \App\Services\PayrollService::PAY_TYPES[$p->pay_type] : 'No profile' }}</td><td class="n">{{ $p && $p->pay_type !== 'excluded' ? $p->currency.' '.number_format($p->base_cents/100, 2) : '' }}</td><td>{{ $p?->effective_from->format('Y-m-d') }}</td><td>{{ $ids[$e->id]->kra_pin ?? '' }}</td></tr>@endforeach</tbody></table></div>
@endsection
