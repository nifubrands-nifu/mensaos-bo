@extends('layouts.app')
@section('title', 'Customer invoices')
@section('content')
@php($m = fn ($c) => number_format($c / 100, 2))
@php($can = auth()->user()->allows('accounts.manage'))
<h1>Customer invoices</h1>
<p class="sub">Invoices on the credit accounts. Statements and ageing for each account are on its account page; invoice-level ageing is in Finance Reports, Accounts receivable.</p>
@if(session('ok'))<p class="ok">{{ session('ok') }}</p>@endif
@if($errors->any())<div class="card err">{{ $errors->first() }}</div>@endif
<div class="row" style="gap:12px;flex-wrap:wrap">
<div class="card"><div class="muted">Open invoices</div><h2>{{ $kpi['count'] }}</h2><div>{{ $m($kpi['open']) }} owed</div></div>
<div class="card"><div class="muted">Overdue</div><h2>{{ $m($kpi['overdue']) }}</h2></div>
<div class="card"><div class="muted">Waiting for credit approval</div><h2>{{ $kpi['pending'] }}</h2></div></div>
<p>@if($can)<a class="btn primary" href="{{ route('ar.create') }}">New invoice</a> <a class="btn" href="{{ route('ar.receive') }}">Receive payment</a> @endif<a class="btn" href="{{ route('ar.recurring') }}">Recurring invoices</a>
<a class="btn" href="{{ route('ar.index', ['open' => 1]) }}">Open only</a> <a class="btn" href="{{ route('ar.index', ['status' => 'pending']) }}">Awaiting approval</a>
@if($can)<form method="post" action="{{ route('ar.remind') }}" style="display:inline">@csrf<button class="btn">Send overdue reminders</button></form>@endif</p>
<div class="card"><table><thead><tr><th>Invoice</th><th>Account</th><th>Date</th><th>Due</th><th class="r">Total</th><th class="r">Outstanding</th><th>Status</th></tr></thead><tbody>
@foreach($rows as $i)<tr><td><a href="{{ route('ar.show', $i) }}">{{ $i->number }}</a></td><td>{{ $names[$i->corporate_account_id] ?? '' }}</td><td>{{ $i->issue_date->format('Y-m-d') }}</td><td>{{ $i->due_date->format('Y-m-d') }}</td><td class="r">{{ $m($i->total_cents) }}</td>
<td class="r">{{ $i->status === 'issued' ? $m($i->outstanding()) : '' }}</td><td>{{ $i->status === 'pending' ? 'Awaiting credit approval' : ($i->status === 'issued' ? ($i->outstanding() <= 0 ? 'Paid' : ($i->due_date->toDateString() < now()->toDateString() ? 'Overdue' : ($i->settled_cents > 0 ? 'Part paid' : 'Issued'))) : ucfirst($i->status)) }}</td></tr>@endforeach</tbody></table>
@if($rows->isEmpty())<p class="muted">No invoices.</p>@endif</div>
@endsection
