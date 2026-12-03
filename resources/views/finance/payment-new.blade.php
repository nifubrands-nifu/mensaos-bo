@extends('layouts.app')
@section('title', 'Prepare payment batch')
@section('content')
<h1>Prepare a payment batch</h1>
<p class="sub">Tick the approved invoices to pay and the account they will be paid from. The account and the invoices must be in the same currency.</p>
<form method="post" action="{{ route('finance.payment.create') }}" class="card">@csrf
<label>Pay from</label><select name="account" style="max-width:360px">@foreach($accounts as $a)<option value="{{ $a->id }}">{{ $a->name }} ({{ $a->currency }})</option>@endforeach</select>
<table class="nodt mt"><tr><th></th><th>Supplier</th><th>Invoice</th><th>Due</th><th>Currency</th><th class="n">Amount</th></tr>
@foreach($invoices as $i)<tr><td><input type="checkbox" name="invoices[]" value="{{ $i->id }}"></td><td>{{ $i->supplier->name }}</td><td>{{ $i->invoice_no }}</td><td>{{ $i->due_date->toDateString() }}</td><td>{{ $currencies[$i->site_id] ?? '' }}</td><td class="n">{{ number_format($i->stated_total_cents/100, 2) }}</td></tr>@endforeach</table>
@if($invoices->isEmpty())<p class="muted">No approved, unpaid invoices are waiting.</p>@endif
<p class="mt"><button class="btn primary">Prepare batch</button> <a class="btn" href="{{ route('finance.payments') }}">Cancel</a></p></form>
@endsection
