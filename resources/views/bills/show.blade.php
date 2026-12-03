@extends('layouts.app')
@section('title', $b->number)
@section('content')
<h1>{{ $b->number }} <span class="badge">{{ ['due' => 'Due', 'paid' => 'Paid', 'cancelled' => 'Skipped'][$b->status] }}</span></h1>
<p class="sub">{{ $b->payment->name }} to {{ $b->payment->payee }}@if($b->payment->payee_account) · {{ $b->payment->payee_account }}@endif · due {{ $b->due_date->toDateString() }} · {{ $b->payment->category->name }}</p>
@if($errors->any())<div class="card err">{{ $errors->first() }}</div>@endif
<div class="card" style="max-width:780px"><p style="font-size:22px;margin:0"><strong>{{ $b->currency }} {{ number_format($b->amount_cents/100, 2) }}</strong>@if($b->payment->is_variable) <span class="muted" style="font-size:14px">metered: enter the real amount below</span>@endif</p>
@if($b->status === 'paid')<p>Paid {{ $b->paid_on?->toDateString() }} by {{ \App\Services\RecurringBillService::METHODS[$b->method] ?? $b->method }} from {{ $b->account?->name }}@if($b->reference), reference {{ $b->reference }}@endif.</p>
@if($canApprove)<form method="post" action="{{ route('bills.act', [$b, 'unpay']) }}" class="row" style="gap:8px">@csrf<input type="text" name="reason" placeholder="Why undo the payment?" required style="width:260px"><button class="btn">Undo payment</button></form>@endif
@elseif($b->status === 'cancelled')<p class="muted">Skipped: {{ $b->status_reason }}</p>
@elseif($canManage)
<h3>Bill details</h3>
<form method="post" action="{{ route('bills.update', $b) }}" class="row" style="gap:12px;align-items:end;flex-wrap:wrap">@csrf
<div style="width:170px"><label>Amount</label><input type="number" step="0.01" min="0" name="amount" value="{{ old('amount', $b->amount_cents/100) }}" required></div>
<div style="width:170px"><label>Due date</label><input type="date" name="due_date" value="{{ old('due_date', $b->due_date->toDateString()) }}" required></div>
<div style="flex:1;min-width:180px"><label>Supplier's bill or meter reading no.</label><input type="text" name="invoice_ref" maxlength="80" value="{{ old('invoice_ref', $b->invoice_ref) }}"></div><button class="btn">Save</button></form>
<h3>Pay it</h3>
<form method="post" action="{{ route('bills.pay', $b) }}" class="row" style="gap:12px;align-items:end;flex-wrap:wrap" id="payForm">@csrf
<div style="width:210px"><label>How</label><select name="method" id="pmethod">@foreach($methods as $k => $l)<option value="{{ $k }}" {{ old('method', $b->method) === $k ? 'selected' : '' }}>{{ $l }}</option>@endforeach</select></div>
<div style="min-width:230px"><label>From account</label><select name="financial_account_id" id="pacct">@foreach($accounts as $a)<option value="{{ $a->id }}" data-kind="{{ $a->kind }}" {{ (int) old('financial_account_id', $b->financial_account_id) === $a->id ? 'selected' : '' }}>{{ $a->name }} ({{ \App\Services\FinanceService::KINDS[$a->kind] }}, {{ number_format($a->balanceCents()/100, 2) }})</option>@endforeach</select></div>
<div style="min-width:200px"><label id="plabel">Reference</label><input type="text" name="reference" maxlength="80" value="{{ old('reference') }}" placeholder="Cheque no. / bank ref / M-Pesa code"></div>
<div style="width:160px"><label>Paid on</label><input type="date" name="paid_on" max="{{ now()->toDateString() }}" value="{{ old('paid_on', now()->toDateString()) }}"></div>
<button class="btn primary">Post payment</button></form>
<p class="muted">Cheques, transfers and standing orders are paid from a bank account; cash from a cash location; mobile money from a wallet or bank. The payment is one ledger entry charged to {{ $b->payment->category->name }}.</p>
<script>(function(){var k=@json($kinds),m=document.getElementById('pmethod'),a=document.getElementById('pacct');function f(){var ok=k[m.value]||[],first=null;[].forEach.call(a.options,function(o){var v=ok.indexOf(o.dataset.kind)>-1;o.hidden=!v;o.disabled=!v;if(v&&!first)first=o;});if(a.selectedOptions[0]&&a.selectedOptions[0].disabled&&first)a.value=first.value;}m.addEventListener('change',f);f();})();</script>
<form method="post" action="{{ route('bills.act', [$b, 'cancel']) }}" class="row mt" style="gap:8px">@csrf<input type="text" name="reason" placeholder="Skip this one: reason" required style="width:260px"><button class="btn">Skip this bill</button></form>
@endif
<p class="mt"><a class="btn" href="{{ route('bills.index') }}">Back to the schedule</a></p></div>
@endsection
