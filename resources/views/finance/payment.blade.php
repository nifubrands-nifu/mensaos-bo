@extends('layouts.app')
@section('title', $b->number)
@section('content')
<h1>{{ $b->number }} <span class="badge">{{ ucfirst($b->status) }}</span></h1>
<p class="no-print" style="margin:0 0 8px">@include('documents._print', ['type' => 'payment_batch', 'id' => $b->id])</p>
<p class="sub">Paid from {{ $b->account->name }} · total {{ $b->account->currency }} {{ number_format($b->total_cents/100, 2) }}@if($b->payment_reference) · reference {{ $b->payment_reference }}@endif @if($b->status_reason) · {{ $b->status_reason }}@endif</p>
<div class="card"><table class="nodt"><tr><th>Supplier</th><th>Invoice</th><th>Due</th><th class="n">Amount</th></tr>
@foreach($b->lines as $l)<tr><td>{{ $l->invoice->supplier->name }}</td><td><a href="{{ route('invoices.show', $l->invoice) }}">{{ $l->invoice->invoice_no }}</a></td><td>{{ $l->invoice->due_date->toDateString() }}</td><td class="n">{{ number_format($l->amount_cents/100, 2) }}</td></tr>@endforeach</table></div>
@if(in_array($b->status, ['draft','approved','paid']))<div class="card"><h3 style="margin-top:0">Actions</h3>
@if($b->status === 'draft' && $u->allows('finance.approve'))<form method="post" action="{{ route('finance.payment.act', [$b, 'approve']) }}" class="inline" style="margin-right:8px">@csrf<button class="btn primary">Approve</button></form>@endif
@if($b->status === 'approved' && $u->allows('finance.approve'))<form method="post" action="{{ route('finance.payment.act', [$b, 'pay']) }}" class="inline" style="margin-right:8px">@csrf<input type="text" name="reference" placeholder="Payment reference" required maxlength="80" style="width:220px;display:inline-block"> <button class="btn primary" onclick="return confirm('Pay now? The money leaves the account.')">Mark paid</button></form>@endif
@if(in_array($b->status, ['draft','approved']) && $u->allows('finance.manage'))<form method="post" action="{{ route('finance.payment.act', [$b, 'cancel']) }}" class="inline">@csrf<input type="text" name="reason" placeholder="Reason" required style="width:200px;display:inline-block"> <button class="btn">Cancel batch</button></form>@endif
@if($b->status === 'paid' && $u->allows('finance.approve'))<form method="post" action="{{ route('finance.payment.act', [$b, 'void']) }}" class="inline">@csrf<input type="text" name="reason" placeholder="Reason" required style="width:200px;display:inline-block"> <button class="btn" onclick="return confirm('Void this payment? The money returns to the account and the invoices become unpaid.')">Void payment</button></form>@endif</div>@endif
<div class="card"><h3 style="margin-top:0">History</h3><table class="nodt"><tr><th>When</th><th>Action</th><th>By</th><th>Reason</th></tr>@foreach($history as $h)<tr><td>{{ $h['when'] }}</td><td>{{ $h['action'] }}</td><td>{{ $h['by'] }}</td><td>{{ $h['reason'] }}</td></tr>@endforeach</table></div>
<p><a class="btn" href="{{ route('finance.payments') }}">Back to payments</a></p>
@endsection
