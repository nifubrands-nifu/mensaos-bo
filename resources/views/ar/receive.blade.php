@extends('layouts.app')
@section('title', 'Receive payment')
@section('content')
@php($m = fn ($c) => number_format($c / 100, 2))
<h1>Receive a customer payment</h1>
<p class="sub">The money goes into the bank or cash account you choose and lowers the customer's balance. Match it to invoices, or keep it on account as a deposit or prepayment: money on account is matched to the next invoice issued.</p>
@if(session('ok'))<p class="ok">{{ session('ok') }}</p>@endif
@if($errors->any())<div class="card err">{{ $errors->first() }}</div>@endif
<form method="get" class="row" style="gap:8px;align-items:end"><div style="min-width:260px"><label>Account</label><select name="account" onchange="this.form.submit()"><option value=""></option>@foreach($names as $id => $n)<option value="{{ $id }}" {{ $a && $a->id === $id ? 'selected' : '' }}>{{ $n }}</option>@endforeach</select></div></form>
@if($a)
<form method="post" action="{{ route('ar.receive.save') }}" class="card">@csrf<input type="hidden" name="account" value="{{ $a->id }}">
<div class="row" style="gap:12px;flex-wrap:wrap;align-items:end">
<div><label>Amount</label><input name="amount" value="{{ old('amount') }}" required style="width:130px"></div>
<div><label>Paid into</label><select name="financial_account_id" required>@foreach($fin as $f)<option value="{{ $f->id }}">{{ $f->name }}</option>@endforeach</select></div>
<div><label>Reference (slip, transfer, cheque)</label><input name="reference" maxlength="80" value="{{ old('reference') }}" required></div></div>
<div class="mt"><label><input type="radio" name="mode" value="oldest" checked> Match to the oldest open invoices</label><br>
<label><input type="radio" name="mode" value="chosen"> Match to the invoices I choose below</label><br>
<label><input type="radio" name="mode" value="deposit"> Keep on account (deposit or prepayment)</label></div>
@if($open->isNotEmpty())<table class="mt"><thead><tr><th>Invoice</th><th>Due</th><th class="r">Outstanding</th><th>Match</th></tr></thead><tbody>
@foreach($open as $i)<tr><td>{{ $i->number }}</td><td>{{ $i->due_date->format('Y-m-d') }}</td><td class="r">{{ $m($i->outstanding()) }}</td><td><input name="alloc[{{ $i->id }}]" style="width:100px" placeholder="0.00"></td></tr>@endforeach</tbody></table>@endif
<p class="mt"><button class="btn primary">Record payment</button></p></form>
@if(count($onAccount))<div class="card"><strong>Held on account</strong>@foreach($onAccount as $e)<div>{{ $e->type === 'credit' ? 'Credit' : 'Payment' }} {{ $e->reference }}: {{ $m(app(\App\Services\ArService::class)->unallocated($e)) }}</div>@endforeach</div>@endif
@endif
@endsection
