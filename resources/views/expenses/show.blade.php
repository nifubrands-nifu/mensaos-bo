@extends('layouts.app')
@section('title', $e->number)
@section('content')
<h1>{{ $e->number }} <span class="badge">{{ ucfirst($e->status) }}</span></h1>
<p class="no-print" style="margin:0 0 8px">@include('documents._print', ['type' => 'expense_voucher', 'id' => $e->id])</p>
<p class="sub">{{ $e->claimant->name }} · {{ $siteName }} · {{ $e->category->name }} · spent {{ $e->expense_date->toDateString() }}@if($e->status_reason) · {{ $e->status_reason }}@endif</p>
<div class="card"><p><b>{{ $e->description }}</b></p><p>Total {{ $e->currency }} {{ number_format($e->amount_cents/100, 2) }}@if($e->tax_cents) (tax {{ number_format($e->tax_cents/100, 2) }})@endif @if($e->receipt_ref) · receipt {{ $e->receipt_ref }}@endif</p>
@if($e->status === 'paid')<p>Paid {{ $e->paid_at?->format('Y-m-d H:i') }} from {{ $accountName }}, reference {{ $e->payment_reference }}.</p>@endif</div>
@php($mine = $e->claimant_id === $u->id)
<div class="card"><h3 style="margin-top:0">Actions</h3>
@if($mine && $e->status === 'draft')<a class="btn" href="{{ route('expenses.edit', $e) }}">Edit</a> <form method="post" action="{{ route('expenses.act', [$e, 'submit']) }}" class="inline">@csrf<button class="btn primary">Submit for approval</button></form>@endif
@if($mine && $e->status === 'rejected')<form method="post" action="{{ route('expenses.act', [$e, 'reopen']) }}" class="inline">@csrf<button class="btn">Reopen as a draft</button></form>@endif
@if($mine && in_array($e->status, ['draft','submitted']))<form method="post" action="{{ route('expenses.act', [$e, 'cancel']) }}" class="inline" style="margin-left:8px">@csrf<input type="text" name="reason" placeholder="Reason" required style="width:180px;display:inline-block"> <button class="btn">Cancel claim</button></form>@endif
@if($u->allows('finance.approve') && $e->status === 'submitted')<form method="post" action="{{ route('expenses.act', [$e, 'approve']) }}" class="inline" style="margin-left:8px">@csrf @if(!empty($e->policy_flags))<input type="text" name="reason" placeholder="Reason for approving a flagged claim" required style="width:240px;display:inline-block">@endif <button class="btn primary">Approve</button></form>
<form method="post" action="{{ route('expenses.act', [$e, 'reject']) }}" class="inline" style="margin-left:8px">@csrf<input type="text" name="reason" placeholder="Reason" required style="width:180px;display:inline-block"> <button class="btn">Reject</button></form>@endif
@if($u->allows('finance.approve') && $e->status === 'approved')<form method="post" action="{{ route('expenses.act', [$e, 'pay']) }}" class="inline">@csrf<select name="account" style="width:200px;display:inline-block">@foreach($accounts as $a)<option value="{{ $a->id }}">{{ $a->name }} ({{ number_format($a->balanceCents()/100, 2) }})</option>@endforeach</select> <input type="text" name="reference" placeholder="Payment reference" required maxlength="80" style="width:200px;display:inline-block"> <button class="btn primary" onclick="return confirm('Pay now? The money leaves the account.')">Pay</button></form>@endif
@if($u->allows('finance.approve') && $e->status === 'paid')<form method="post" action="{{ route('expenses.act', [$e, 'void']) }}" class="inline">@csrf<input type="text" name="reason" placeholder="Reason" required style="width:200px;display:inline-block"> <button class="btn" onclick="return confirm('Void this payment? The money returns to the account.')">Void payment</button></form>@endif</div>
@if(!empty($e->policy_flags))<div class="card" style="border-left:4px solid #FD6E88"><b>Flagged when submitted</b><ul>@foreach($e->policy_flags as $k)<li>{{ $flagText[$k] ?? $k }}</li>@endforeach</ul>@if($e->status === 'submitted')<p class="sub">Approving needs a reason.</p>@endif</div>@endif
<div class="card"><h3 style="margin-top:0">Receipts</h3>
@forelse($receipts as $rc)@php($f = (array) $rc->ocr_json)<p><a href="{{ route('expenses.receipt.open', $rc) }}" target="_blank">{{ $rc->original_name }}</a> <span class="sub">({{ round($rc->size_bytes/1024) }} KB)</span>
@if($rc->ocr_status === 'suggested')<br><span class="sub">Read from the file: @foreach(['vendor'=>'vendor','total'=>'total','tax'=>'tax','date'=>'date','receipt_no'=>'receipt no.'] as $k=>$l)@if(isset($f[$k]))<b>{{ $l }}</b> {{ $f[$k] }} · @endif @endforeach</span>
@if($mine && $e->status === 'draft')<form method="post" action="{{ route('expenses.receipt.apply', [$e, $rc]) }}" class="inline">@csrf<button class="btn">Use this suggestion</button></form>@endif
@else<br><span class="sub">{{ ['unreadable'=>'The text could not be read. Enter the figures by hand.','unavailable'=>'No reader is set up on this server. Enter the figures by hand.','none'=>''][$rc->ocr_status] ?? '' }}</span>@endif</p>
@empty<p class="sub">No receipt attached.</p>@endforelse
@if($mine && $e->status === 'draft')<form method="post" action="{{ route('expenses.receipt.add', $e) }}" enctype="multipart/form-data">@csrf<input type="file" name="file" accept=".jpg,.jpeg,.png,.pdf" required style="width:auto;display:inline-block"> <button class="btn">Attach receipt</button></form>@endif</div>
<div class="card"><h3 style="margin-top:0">History</h3><table class="nodt"><tr><th>When</th><th>Action</th><th>By</th><th>Reason</th></tr>@foreach($history as $h)<tr><td>{{ $h['when'] }}</td><td>{{ $h['action'] }}</td><td>{{ $h['by'] }}</td><td>{{ $h['reason'] }}</td></tr>@endforeach</table></div>
<p><a class="btn" href="{{ route('expenses.index') }}">Back to expenses</a></p>
@endsection
