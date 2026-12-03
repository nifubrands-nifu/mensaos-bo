@extends('layouts.app')
@section('title', $v->number)
@section('content')
<h1>{{ $v->number }} <span class="badge">{{ $labels[$v->status] }}</span></h1>
<p class="no-print" style="margin:0 0 8px">@include('documents._print', ['type' => 'petty_voucher', 'id' => $v->id])</p>
@if($errors->any())<div class="card err">{{ $errors->first() }}</div>@endif
<div class="card" style="max-width:780px"><table>
<tr><th>Paid to</th><td>{{ $v->payee }}</td></tr><tr><th>For</th><td>{{ $v->description }}</td></tr><tr><th>Category</th><td>{{ $v->category->name }}</td></tr>
<tr><th>Date</th><td>{{ $v->voucher_date->toDateString() }}</td></tr><tr><th>Paid from</th><td>{{ $v->account->name }}</td></tr>
<tr><th>Amount</th><td><strong>{{ $v->currency }} {{ number_format($v->amount_cents/100, 2) }}</strong>@if($v->tax_cents) (tax {{ number_format($v->tax_cents/100, 2) }})@endif</td></tr>
<tr><th>Receipt</th><td>{{ $v->receipt_ref ?: 'None recorded' }}</td></tr><tr><th>Asked by</th><td>{{ $v->requester->name }}</td></tr>
@if($v->approved_by)<tr><th>Approved by</th><td>{{ $users[$v->approved_by] ?? '' }} {{ $v->approved_at?->format('Y-m-d H:i') }}</td></tr>@endif
@if($v->paid_by)<tr><th>Paid out by</th><td>{{ $users[$v->paid_by] ?? '' }} {{ $v->paid_at?->format('Y-m-d H:i') }}</td></tr>@endif
@if($v->status_reason)<tr><th>Note</th><td>{{ $v->status_reason }}</td></tr>@endif</table>
<div class="row mt" style="gap:8px;flex-wrap:wrap">
@php $post = fn ($a, $label, $cls = 'btn', $ask = false) => '<form method="post" action="'.route('petty.act', [$v, $a]).'" style="display:inline">'.csrf_field().($ask ? '<input type="text" name="reason" placeholder="Reason" required style="width:200px"> ' : '').'<button class="'.$cls.'">'.$label.'</button></form>'; @endphp
@if(in_array($v->status, ['draft','rejected']))<a class="btn" href="{{ route('petty.edit', $v) }}">Edit</a>{!! $post('submit', 'Send for approval', 'btn primary') !!}@endif
@if($v->status === 'submitted' && $u->allows('finance.approve') && $v->requested_by !== $u->id){!! $post('approve', 'Approve', 'btn primary') !!}{!! $post('reject', 'Reject', 'btn', true) !!}@endif
@if($v->status === 'approved' && $u->allows('finance.manage')){!! $post('pay', 'Pay out the cash', 'btn primary') !!}@endif
@if($v->status === 'paid' && $u->allows('finance.approve')){!! $post('void', 'Void (put the cash back)', 'btn', true) !!}@endif
@if(in_array($v->status, ['draft','submitted','approved','rejected'])){!! $post('cancel', 'Cancel voucher') !!}@endif
@include('partials.txn-delete', ['type' => 'petty_voucher', 'm' => $v])
<a class="btn" href="{{ route('petty.index') }}">Back</a></div></div>
@endsection
