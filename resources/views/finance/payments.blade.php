@extends('layouts.app')
@section('title', 'Supplier payments')
@section('content')
<h1>Supplier payments</h1>
<p class="sub">Approved supplier invoices are paid in batches: prepared, approved by someone else, then paid with a payment reference, which takes the money out of the account.</p>
@if($can)<p><a class="btn primary" href="{{ route('finance.payment.new') }}">Prepare a payment batch</a></p>@endif
<div class="card"><table><thead><tr><th>Batch</th><th>Account</th><th>Status</th><th>Reference</th><th class="n">Total</th></tr></thead><tbody>
@foreach($rows as $b)<tr><td><a href="{{ route('finance.payment', $b) }}">{{ $b->number }}</a></td><td>{{ $b->account->name }}</td><td>{{ ucfirst($b->status) }}</td><td>{{ $b->payment_reference }}</td><td class="n">{{ number_format($b->total_cents/100, 2) }}</td></tr>@endforeach</tbody></table>
@if($rows->isEmpty())<p class="muted">No payment batches yet.</p>@endif</div>
@endsection
