@extends('layouts.app')
@section('title', $a->name)
@section('content')
@php($m = fn($c) => number_format($c/100, 2))
<h1>{{ $a->name }} <span class="badge">{{ $a->currency }} {{ $m($balance) }}</span></h1>
<p class="sub">{{ \App\Services\FinanceService::KINDS[$a->kind] ?? '' }}@unless($a->is_active) · switched off @endunless</p>
@if($a->is_active && $u->allows('finance.manage'))
<div class="row" style="gap:16px;flex-wrap:wrap;align-items:flex-start">
<form method="post" action="{{ route('finance.record', $a) }}" enctype="multipart/form-data" class="card" style="flex:1;min-width:300px">@csrf<h3 style="margin-top:0">Deposit or withdrawal</h3>
<div class="row" style="gap:10px;flex-wrap:wrap"><div><label>Type</label><select name="type"><option value="deposit">Deposit</option><option value="withdrawal">Withdrawal</option></select></div><div style="width:140px"><label>Amount</label><input type="number" step="0.01" min="0" name="amount"></div></div>
<label>Reference (slip / bank ref)</label><input type="text" name="reference" maxlength="80"><label>Reason (needed for withdrawals)</label><input type="text" name="reason" maxlength="255"><label>Slip or voucher (optional)</label><input type="file" name="slip" accept=".jpg,.jpeg,.png,.pdf"><p class="mt"><button class="btn primary">Record</button></p></form>
@if($others->isNotEmpty())<form method="post" action="{{ route('finance.transfer', $a) }}" class="card" style="flex:1;min-width:300px">@csrf<h3 style="margin-top:0">Transfer out</h3>
<div class="row" style="gap:10px;flex-wrap:wrap"><div style="flex:1"><label>To</label><select name="to">@foreach($others as $o)<option value="{{ $o->id }}">{{ $o->name }}</option>@endforeach</select></div><div style="width:140px"><label>Amount</label><input type="number" step="0.01" min="0" name="amount"></div></div>
<label>Reference</label><input type="text" name="reference" maxlength="80"><label>Reason</label><input type="text" name="reason" maxlength="255"><p class="mt"><button class="btn primary">Transfer</button></p></form>@endif
@if($a->kind === 'safe')
@php($cats = \App\Models\ExpenseCategory::orderBy('name')->get())
@php($banks = \App\Models\FinancialAccount::where('is_active', true)->where('kind', 'bank')->orderBy('name')->get())
@php($pettys = \App\Models\FinancialAccount::where('is_active', true)->where('kind', 'petty')->orderBy('name')->get())
<form method="post" action="{{ route('finance.safe.withdraw', $a) }}" enctype="multipart/form-data" class="card" style="flex:1;min-width:300px">@csrf<h3 style="margin-top:0">Take money out of the safe</h3>
<div class="row" style="gap:10px;flex-wrap:wrap"><div style="flex:1"><label>What for</label><select name="purpose" id="sfPurpose">@foreach(\App\Services\CashHandlingService::PURPOSES as $k => $v)<option value="{{ $k }}">{{ $v }}</option>@endforeach</select></div><div style="width:140px"><label>Amount</label><input type="number" step="0.01" min="0" name="amount"></div></div>
<div data-p="petty_top_up banking"><label>Into account</label><select name="to"><optgroup label="Petty cash">@foreach($pettys as $o)<option value="{{ $o->id }}">{{ $o->name }}</option>@endforeach</optgroup><optgroup label="Bank">@foreach($banks as $o)<option value="{{ $o->id }}">{{ $o->name }}</option>@endforeach</optgroup></select></div>
<div data-p="payment"><label>Expense category</label><select name="category">@foreach($cats as $o)<option value="{{ $o->id }}">{{ $o->name }}</option>@endforeach</select><label>Paid to</label><input name="payee" maxlength="100"></div>
<label>Reference / bank slip number (needed to bank)</label><input name="reference" maxlength="80"><label>Reason (needed for another reason)</label><input name="reason" maxlength="255">
<label>Slip or voucher (needed to bank)</label><input type="file" name="slip" accept=".jpg,.jpeg,.png,.pdf"><p class="mt"><button class="btn primary">Take out</button></p></form>
<script>(function(){var s=document.getElementById('sfPurpose');function f(){document.querySelectorAll('[data-p]').forEach(function(d){d.style.display=d.dataset.p.split(' ').indexOf(s.value)>-1?'':'none'})}s.addEventListener('change',f);f()})();</script>
@endif
</div>@endif
<div class="card"><h3 style="margin-top:0">Entries</h3><table class="nodt"><tr><th>When</th><th>Type</th><th class="n">Amount</th><th>Reference</th><th>Reason</th><th></th></tr>
@php($docsBy = \App\Models\AccountEntryDocument::whereIn('account_entry_id', $entries->pluck('id'))->get()->groupBy('account_entry_id'))
@foreach($entries as $e)<tr><td>{{ $e->created_at?->format('Y-m-d H:i') }}</td><td>{{ str_replace('_', ' ', $e->type) }}</td><td class="n">{{ ($e->amount_cents > 0 ? '+' : '').$m($e->amount_cents) }}</td><td>{{ $e->reference }}</td><td>{{ $e->reason }}@foreach(($docsBy[$e->id] ?? []) as $d) · <a href="{{ route('finance.doc', $d) }}">{{ $d->original_name }}</a>@endforeach</td>
<td>@if(in_array($e->type, ['deposit','withdrawal','shift_deposit','safe_payment']) && ! isset($reversed[$e->id]) && $u->allows('finance.approve'))<form method="post" action="{{ route('finance.reverse', $e) }}" class="inline">@csrf<input type="text" name="reason" placeholder="Reason" required style="width:140px;display:inline-block"> <button class="btn" onclick="return confirm('Reverse this entry?')">Reverse</button></form>@elseif(isset($reversed[$e->id]))<span class="muted">reversed</span>@endif</td></tr>@endforeach</table>
@if($entries->isEmpty())<p class="muted">No entries yet.</p>@endif</div>
<p><a class="btn" href="{{ route('finance.accounts') }}">Back to accounts</a></p>
@endsection
