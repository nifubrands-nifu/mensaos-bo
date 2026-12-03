@extends('layouts.app')
@section('title', 'Payment schedule')
@section('content')
<h1>Payment schedule</h1>
<p class="sub">Bills made automatically from your <a href="{{ route('bills.templates') }}">standing payments</a> (rent, internet, water, electricity …). Open one to enter the real amount, then pay it by cash, cheque, bank transfer or mobile money.</p>
@if($errors->any())<div class="card err">{{ $errors->first() }}</div>@endif
<p>@if($canManage)<a class="btn primary" href="{{ route('bills.template.new') }}">New standing payment</a> <form method="post" action="{{ route('bills.generate') }}" style="display:inline">@csrf<button class="btn">Make due bills now</button></form>@endif <a class="btn" href="{{ route('cash.position') }}">Cash position</a></p>
<div class="card"><form method="get" class="row" style="gap:12px;align-items:end"><div><label>Status</label><select name="status" onchange="this.form.submit()"><option value="">All</option>@foreach(['due' => 'Due', 'paid' => 'Paid', 'cancelled' => 'Skipped'] as $k => $l)<option value="{{ $k }}" {{ $status === $k ? 'selected' : '' }}>{{ $l }}</option>@endforeach</select></div>
<div class="muted">@if($status === 'due'){{ $rows->count() }} due, total {{ number_format($dueTotal/100, 2) }}@if($overdue), <strong style="color:#b00020">{{ $overdue }} overdue</strong>@endif @endif</div></form></div>
@include('partials.date-range', ['dr' => $dr, 'action' => route('bills.index'), 'keep' => ['status' => $status]])
<div class="card"><table><thead><tr><th>Bill</th><th>Due</th><th>Payment</th><th>Pay to</th><th>Method</th><th>Status</th><th class="n">Amount</th><th></th></tr></thead><tbody>
@foreach($rows as $b)<tr><td><a href="{{ route('bills.show', $b) }}">{{ $b->number }}</a></td><td>{{ $b->due_date->toDateString() }} @if($b->isOverdue())<span class="badge off">Overdue</span>@endif</td><td>{{ $b->payment->name }}@if($b->payment->is_variable) <span class="muted">(metered)</span>@endif</td><td>{{ $b->payment->payee }}</td>
<td>{{ \App\Services\RecurringBillService::METHODS[$b->method] ?? '' }}</td><td>{{ ['due' => 'Due', 'paid' => 'Paid '.$b->paid_on?->toDateString(), 'cancelled' => 'Skipped'][$b->status] }}</td><td class="n">{{ $b->currency }} {{ number_format($b->amount_cents/100, 2) }}</td>
<td>@if($b->status === 'due')<a class="btn" href="{{ route('bills.show', $b) }}">{{ $canManage ? 'Pay / edit' : 'Open' }}</a>@endif</td></tr>@endforeach</tbody></table>
@if($rows->isEmpty())<p class="muted">Nothing here. Standing payments make their bills a few days before each due date.</p>@endif</div>
@endsection
