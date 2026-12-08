@extends('layouts.app')
@section('title', 'Sales Record')
@section('content')
@php($m = fn ($c) => number_format($c / 100, 2))
@php($can = auth()->user()->allows('accounts.manage'))
<h1>Sales Record</h1>
<p class="sub">Other sales that did not go through a till or a credit account: post the sale, receive the money, and issue a payment receipt. Cash sales are reported to eTIMS when fully paid; money received before that is a deposit.</p>
@if(session('ok'))<p class="ok">{{ session('ok') }}</p>@endif
@if($errors->any())<div class="card err">{{ $errors->first() }}</div>@endif
<p>@if($can)<a class="btn primary" href="{{ route('sales.create') }}">New sale</a> @endif<a class="btn" href="{{ route('sales.index', ['open' => 1]) }}">Unpaid</a> <a class="btn" href="{{ route('sales.index', ['status' => 'draft']) }}">Drafts</a> <a class="btn" href="{{ route('sales.index') }}">All</a></p>
<div class="card"><table><thead><tr><th>Sale</th><th>Site</th><th>Customer</th><th>Date</th><th class="r">Total</th><th class="r">Paid</th><th>Status</th><th>eTIMS</th></tr></thead><tbody>
@foreach($rows as $r)@php($ev = $etims[$r->id] ?? null)<tr><td><a href="{{ route('sales.show', $r) }}">{{ $r->number }}</a></td><td>{{ $sites[$r->site_id] ?? '' }}</td><td>{{ $r->customer_name }}</td><td>{{ $r->record_date->format('Y-m-d') }}</td><td class="r">{{ $m($r->total_cents) }}</td><td class="r">{{ $m($r->paid_cents) }}</td>
<td>{{ $r->status === 'posted' ? ($r->balance() <= 0 ? 'Paid' : ($r->paid_cents > 0 ? 'Part paid' : 'Unpaid')) : ucfirst($r->status) }}</td><td>{{ $ev ? $ev->status : ($r->status === 'void' ? '' : ($r->mode === 'cash' ? 'when fully paid' : 'not reported')) }}</td></tr>@endforeach</tbody></table>
@if($rows->isEmpty())<p class="muted">No sales recorded yet.</p>@endif</div>
@endsection
