@extends('layouts.app')
@section('title', $a->name)
@section('content')
@php($m = fn($c) => number_format($c/100, 2))
<h1>{{ $a->name }} <span class="badge">{{ $a->currency }} {{ $m($balance) }}</span></h1>
<p class="sub">{{ \App\Services\FinanceService::KINDS[$a->kind] ?? '' }}@unless($a->is_active) · switched off @endunless</p>
@if($a->is_active && $u->allows('finance.manage'))
<div class="row" style="gap:16px;flex-wrap:wrap;align-items:flex-start">
<form method="post" action="{{ route('finance.record', $a) }}" class="card" style="flex:1;min-width:300px">@csrf<h3 style="margin-top:0">Deposit or withdrawal</h3>
<div class="row" style="gap:10px;flex-wrap:wrap"><div><label>Type</label><select name="type"><option value="deposit">Deposit</option><option value="withdrawal">Withdrawal</option></select></div><div style="width:140px"><label>Amount</label><input type="number" step="0.01" min="0" name="amount"></div></div>
<label>Reference (slip / bank ref)</label><input type="text" name="reference" maxlength="80"><label>Reason (needed for withdrawals)</label><input type="text" name="reason" maxlength="255"><p class="mt"><button class="btn primary">Record</button></p></form>
@if($others->isNotEmpty())<form method="post" action="{{ route('finance.transfer', $a) }}" class="card" style="flex:1;min-width:300px">@csrf<h3 style="margin-top:0">Transfer out</h3>
<div class="row" style="gap:10px;flex-wrap:wrap"><div style="flex:1"><label>To</label><select name="to">@foreach($others as $o)<option value="{{ $o->id }}">{{ $o->name }}</option>@endforeach</select></div><div style="width:140px"><label>Amount</label><input type="number" step="0.01" min="0" name="amount"></div></div>
<label>Reference</label><input type="text" name="reference" maxlength="80"><label>Reason</label><input type="text" name="reason" maxlength="255"><p class="mt"><button class="btn primary">Transfer</button></p></form>@endif
</div>@endif
<div class="card"><h3 style="margin-top:0">Entries</h3><table class="nodt"><tr><th>When</th><th>Type</th><th class="n">Amount</th><th>Reference</th><th>Reason</th><th></th></tr>
@foreach($entries as $e)<tr><td>{{ $e->created_at?->format('Y-m-d H:i') }}</td><td>{{ str_replace('_', ' ', $e->type) }}</td><td class="n">{{ ($e->amount_cents > 0 ? '+' : '').$m($e->amount_cents) }}</td><td>{{ $e->reference }}</td><td>{{ $e->reason }}</td>
<td>@if(in_array($e->type, ['deposit','withdrawal']) && ! isset($reversed[$e->id]) && $u->allows('finance.approve'))<form method="post" action="{{ route('finance.reverse', $e) }}" class="inline">@csrf<input type="text" name="reason" placeholder="Reason" required style="width:140px;display:inline-block"> <button class="btn" onclick="return confirm('Reverse this entry?')">Reverse</button></form>@elseif(isset($reversed[$e->id]))<span class="muted">reversed</span>@endif</td></tr>@endforeach</table>
@if($entries->isEmpty())<p class="muted">No entries yet.</p>@endif</div>
<p><a class="btn" href="{{ route('finance.accounts') }}">Back to accounts</a></p>
@endsection
