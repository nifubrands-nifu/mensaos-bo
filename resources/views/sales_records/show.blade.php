@extends('layouts.app')
@section('title', $rec->number)
@section('content')
@php($m = fn ($c) => number_format($c / 100, 2))
@php($can = auth()->user()->allows('accounts.manage'))
<h1>Sale {{ $rec->number }}</h1>
<p class="sub">{{ $rec->customer_name }}@if($rec->customer_pin) · PIN {{ $rec->customer_pin }}@endif · {{ $site->name ?? '' }} · {{ $rec->record_date->format('j M Y') }} · <strong>{{ $rec->status === 'posted' ? ($rec->balance() <= 0 ? 'Paid' : ($rec->paid_cents > 0 ? 'Part paid' : 'Unpaid')) : ucfirst($rec->status) }}</strong></p>
@if(session('ok'))<p class="ok">{{ session('ok') }}</p>@endif
@if($errors->any())<div class="card err">{{ $errors->first() }}</div>@endif
<p><a class="btn" href="{{ route('sales.print', $rec) }}" target="_blank">Print sale</a> <a class="btn" href="{{ route('sales.index') }}">All sales</a>
@if($can && $rec->status === 'draft')<a class="btn" href="{{ route('sales.edit', $rec) }}">Edit</a> <form method="post" action="{{ route('sales.post', $rec) }}" style="display:inline">@csrf<button class="btn primary">Post sale</button></form>@endif</p>
<div class="card"><table><thead><tr><th>Description</th><th class="r">Qty</th><th class="r">Unit price</th><th class="r">Tax</th><th class="r">Net</th></tr></thead><tbody>
@foreach($rec->lines as $l)<tr><td>{{ $l['description'] }}</td><td class="r">{{ rtrim(rtrim((string) $l['qty'], '0'), '.') }}</td><td class="r">{{ $m($l['unit_cents']) }}</td><td class="r">{{ rtrim(rtrim(number_format((float) $l['tax_pct'], 3), '0'), '.') }}%</td><td class="r">{{ $m($l['net_cents']) }}</td></tr>@endforeach
<tr><td colspan="4" class="r">Tax</td><td class="r">{{ $m($rec->tax_cents) }}</td></tr><tr><th colspan="4" class="r">Total</th><th class="r">{{ $m($rec->total_cents) }}</th></tr>
<tr><td colspan="4" class="r">Received</td><td class="r">{{ $m($rec->paid_cents) }}</td></tr><tr><th colspan="4" class="r">Balance</th><th class="r">{{ $m($rec->balance()) }}</th></tr></tbody></table>
@if($rec->notes)<p class="muted">{{ $rec->notes }}</p>@endif @if($rec->void_reason)<p class="muted">Voided: {{ $rec->void_reason }}</p>@endif</div>

<h2>eTIMS</h2>
<div class="card"><p>This sale is reported <strong>{{ $rec->mode === 'cash' ? 'when it is fully paid' : 'when it is posted' }}</strong>.
Sale status: <strong>{{ $sale ? $sale->status : ($rec->status === 'void' ? 'not reported' : 'not reported yet') }}</strong>@if($sale && $sale->cu_invoice_no) · KRA invoice no. {{ $sale->cu_invoice_no }}@endif @if($sale && $sale->error)<span class="muted"> · {{ $sale->error }}</span>@endif</p>
@if($rec->mode === 'cash' && $rec->status === 'posted' && $rec->balance() > 0 && $rec->paid_cents > 0)<p class="muted">{{ $m($rec->paid_cents) }} received so far is a deposit. It is not reported until the {{ $m($rec->balance()) }} balance is paid.</p>@endif</div>

@if($rec->status === 'posted')
<h2>Payment receipts</h2>
<div class="card"><table><thead><tr><th>Receipt</th><th>Date</th><th>Method</th><th>Reference</th><th>Kind</th><th class="r">Amount</th><th></th></tr></thead><tbody>
@foreach($receipts as $c)<tr><td>{{ $c->number }}</td><td>{{ $c->received_on->format('Y-m-d') }}</td><td>{{ $methods[$c->method] ?? $c->method }}</td><td>{{ $c->reference }}</td><td>{{ $c->kind === 'deposit' ? 'Deposit' : 'Payment' }}</td><td class="r">{{ $m($c->amount_cents) }}</td><td><a class="btn" href="{{ route('sales.receipt', $c) }}" target="_blank">Print receipt</a></td></tr>@endforeach</tbody></table>
@if($receipts->isEmpty())<p class="muted">No money received yet.</p>@endif</div>
@if($can && $rec->balance() > 0)
<form method="post" action="{{ route('sales.receive', $rec) }}" class="card">@csrf<strong>Receive a payment</strong>
<div class="row mt" style="gap:8px;flex-wrap:wrap;align-items:end">
<div><label>Amount</label><input name="amount" value="{{ old('amount', $m($rec->balance())) }}" style="width:120px"></div>
<div><label>Paid by</label><select name="method">@foreach($methods as $k => $l)<option value="{{ $k }}">{{ $l }}</option>@endforeach</select></div>
<div><label>Into account</label><select name="financial_account_id">@foreach($accounts as $a)<option value="{{ $a->id }}">{{ $a->name }}</option>@endforeach</select></div>
<div><label>Reference (M-Pesa code, slip, cheque no.)</label><input name="reference" maxlength="80"></div>
<div><label>Date</label><input type="date" name="received_on" value="{{ now()->toDateString() }}"></div>
<button class="btn primary">Receive and issue receipt</button></div></form>
@endif
@endif
@if($can && in_array($rec->status, ['draft', 'posted'], true) && $receipts->isEmpty())
<form method="post" action="{{ route('sales.void', $rec) }}" class="card" onsubmit="return confirm('Void this sale?')">@csrf<div class="row" style="gap:8px"><input name="reason" placeholder="Why is it void?" style="flex:1"><button class="btn">Void sale</button></div></form>
@endif
@if($events->isNotEmpty())<h2>eTIMS events</h2><div class="card"><table><thead><tr><th>Event</th><th>Reference</th><th class="r">Amount</th><th>Status</th></tr></thead><tbody>
@foreach($events as $e)<tr><td>{{ ['sale' => 'Sale reported', 'payment' => 'Payment logged', 'credit_note' => 'Refund reported'][$e->kind] ?? $e->kind }}</td><td>{{ $e->cu_invoice_no ?: $e->ref }}</td><td class="r">{{ $m($e->amount_cents) }}</td><td>{{ $e->status }}@if($e->error) <span class="muted">{{ $e->error }}</span>@endif</td></tr>@endforeach</tbody></table></div>@endif
@endsection
