@extends('layouts.app')
@section('title', $inv->number)
@section('content')
@php($m = fn ($c) => number_format($c / 100, 2))
@php($u = auth()->user())
@php($can = $u->allows('accounts.manage'))
<h1>Invoice {{ $inv->number }}</h1>
@php($etx = \App\Models\EtimsEvent::where('doc_type', 'ar_invoice')->where('doc_id', $inv->id)->where('kind', '!=', 'payment')->get())
<p class="sub">{{ $customer->display_name ?? $a->number }} · account {{ $a->number }} · {{ $inv->issue_date->format('j M Y') }}, due {{ $inv->due_date->format('j M Y') }} · <strong>{{ $inv->status === 'pending' ? 'Awaiting credit approval' : ucfirst($inv->status) }}</strong></p>
@if(session('ok'))<p class="ok">{{ session('ok') }}</p>@endif
@if($etx->isNotEmpty())<p class="sub">eTIMS: @foreach($etx as $x){{ ['sale' => 'sale', 'credit_note' => 'refund'][$x->kind] ?? $x->kind }} {{ $x->status }}@if($x->cu_invoice_no) (KRA invoice {{ $x->cu_invoice_no }})@endif @if($x->error)<span class="muted">{{ $x->error }}</span>@endif @endforeach</p>@endif
@if($errors->any())<div class="card err">{{ $errors->first() }}</div>@endif
<p><a class="btn" href="{{ route('ar.print', $inv) }}" target="_blank">Print / PDF</a> <a class="btn" href="{{ route('ar.index') }}">All invoices</a> <a class="btn" href="{{ route('programs.account', $a) }}">Account statement</a>
@if($can && $inv->status === 'draft')<form method="post" action="{{ route('ar.issue', $inv) }}" style="display:inline">@csrf<button class="btn primary">Issue</button></form>@endif</p>
<div class="card"><table><thead><tr><th>Description</th><th class="r">Qty</th><th class="r">Unit price</th><th class="r">Tax</th><th class="r">Net</th></tr></thead><tbody>
@foreach($lines as $l)<tr><td>{{ $l->description }}</td><td class="r">{{ rtrim(rtrim($l->qty, '0'), '.') }}</td><td class="r">{{ $m($l->unit_cents) }}</td><td class="r">{{ rtrim(rtrim(number_format($l->tax_pct, 3), '0'), '.') }}%</td><td class="r">{{ $m($l->net_cents) }}</td></tr>@endforeach
<tr><td colspan="4" class="r">Tax</td><td class="r">{{ $m($inv->tax_cents) }}</td></tr><tr><th colspan="4" class="r">Total</th><th class="r">{{ $m($inv->total_cents) }}</th></tr>
@if($inv->status === 'issued')<tr><td colspan="4" class="r">Paid or credited</td><td class="r">{{ $m($inv->settled_cents) }}</td></tr><tr><th colspan="4" class="r">Outstanding</th><th class="r">{{ $m($inv->outstanding()) }}</th></tr>@endif</tbody></table>
@if($inv->decision_note)<p class="muted">Note: {{ $inv->decision_note }}</p>@endif</div>

@if($inv->status === 'pending' && $can)
<form method="post" action="{{ route('ar.decide', $inv) }}" class="card">@csrf<strong>Credit approval.</strong> This invoice takes the account past its limit (or the account is on hold). Someone other than {{ \App\Models\User::find($inv->created_by)->name ?? 'the author' }} decides.
<div class="row mt" style="gap:8px"><input name="note" placeholder="Note (needed to refuse)" style="flex:1"><button class="btn primary" name="decision" value="approve">Approve and issue</button><button class="btn" name="decision" value="refuse">Refuse</button></div></form>
@endif

@if($inv->status === 'issued')
<h2>Payments and credits matched</h2>
<div class="card"><table><thead><tr><th>Date</th><th>Type</th><th>Reference</th><th class="r">Matched</th><th></th></tr></thead><tbody>
@foreach($allocs as $al)@php($e = $ledger[$al->ledger_id] ?? null)<tr><td>{{ $e?->business_date instanceof \Illuminate\Support\Carbon ? $e->business_date->format('Y-m-d') : substr((string) ($e->business_date ?? ''), 0, 10) }}</td><td>{{ $e?->type === 'credit' ? 'Credit note' : 'Payment' }}</td><td>{{ $e->reference ?? '' }}</td><td class="r">{{ $m($al->amount_cents) }}</td>
<td>@if($can)<form method="post" action="{{ route('ar.unallocate', $al) }}" onsubmit="return confirm('Take this match off the invoice?')">@csrf<button class="btn">Unmatch</button></form>@endif</td></tr>@endforeach</tbody></table>
@if($allocs->isEmpty())<p class="muted">Nothing matched yet.</p>@endif</div>
@if($can && $inv->outstanding() > 0 && count($onAccount))
<form method="post" action="{{ route('ar.allocate', $inv) }}" class="card">@csrf<strong>Match money held on account</strong>
<div class="row mt" style="gap:8px;align-items:end"><select name="ledger_id">@foreach($onAccount as $e)<option value="{{ $e->id }}">{{ $e->type === 'credit' ? 'Credit' : 'Payment' }} {{ $e->reference }}: {{ $m($svc->unallocated($e)) }} left</option>@endforeach</select><input name="amount" placeholder="Amount" value="{{ number_format(min($inv->outstanding(), $svc->unallocated($onAccount[0])) / 100, 2, '.', '') }}" style="width:110px"><button class="btn">Match</button></div></form>
@endif

<h2>Credit notes</h2>
<div class="card">@foreach($credits as $c)<div>{{ $c->number }} · {{ $c->issue_date->format('Y-m-d') }} · {{ $m($c->total_cents) }} · {{ $c->reason }} @include('documents._print', ['type' => 'ar_credit_note', 'id' => $c->id])</div>@endforeach @if($credits->isEmpty())<p class="muted">None.</p>@endif</div>
@if($can)
<form method="post" action="{{ route('ar.credit', $inv) }}" class="card">@csrf<strong>Issue a credit note</strong> <span class="muted">(lines are credited with their tax; the total cannot exceed the invoice)</span>
<div class="mt">@include('ar._lines', ['revenue' => $revenue, 'old' => $lines->map(fn ($l) => ['description' => $l->description, 'qty' => rtrim(rtrim($l->qty, '0'), '.'), 'unit' => number_format($l->unit_cents / 100, 2, '.', ''), 'tax_pct' => (float) $l->tax_pct, 'account' => $l->gl_account_id])->all(), 'idp' => 'cn'])</div>
<div class="row" style="gap:8px"><input name="reason" placeholder="Reason" required style="flex:1"><button class="btn">Issue credit note</button></div></form>
<form method="post" action="{{ route('ar.void', $inv) }}" class="card" onsubmit="return confirm('Void this invoice?')">@csrf<div class="row" style="gap:8px"><input name="reason" placeholder="Reason for voiding (only when nothing is matched or credited)" required style="flex:1"><button class="btn">Void invoice</button></div></form>
@endif
@if($reminders->isNotEmpty())<h2>Reminders</h2><div class="card">@foreach($reminders as $rm)<div>Reminder {{ $rm->stage }}: {{ str_replace('_', ' ', $rm->status) }} {{ $rm->sent_to }} ({{ \Illuminate\Support\Carbon::parse($rm->created_at)->format('Y-m-d') }})</div>@endforeach</div>@endif
@elseif($can && in_array($inv->status, ['draft', 'pending', 'rejected'], true))
<form method="post" action="{{ route('ar.void', $inv) }}" class="card">@csrf<div class="row" style="gap:8px"><input name="reason" placeholder="Reason for discarding" required style="flex:1"><button class="btn">Discard</button></div></form>
@endif
@endsection
