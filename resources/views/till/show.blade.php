@extends('layouts.app')
@section('title','Till shift')
@section('content')
@php($m = fn($c) => number_format($c / 100, 2))
@php($d = $states[$state])
<div class="zhead"><div><h1>Shift #{{ $shift->pos_shift_id }} <span class="chip st-{{ $d['tone'] }}">{{ $d['label'] }}</span></h1>
<p class="no-print" style="margin:0 0 8px">@include('documents._print', ['type' => 'till_shift', 'id' => $shift->id, 'label' => 'Print summary'])</p>
<p class="sub">{{ $site->name }} · @if($cashierEmployee)<a href="{{ route('hr.show', $cashierEmployee) }}">{{ $cashierEmployee->display_name }}</a> ({{ $cashierEmployee->number }})@else{{ $shift->cashier }}@endif · opened {{ $shift->opened_at?->format('j M Y H:i') }}@if($shift->closed_at) · closed {{ $shift->closed_at->format('j M Y H:i') }}@endif (UTC)</p></div>
<div><span class="zkind">{{ $kind }} REPORT</span> <a class="btn" href="{{ route('till.index') }}">All shifts</a> <button class="btn" onclick="window.print()">Print</button></div></div>
@if(session('ok'))<p class="ok">{{ session('ok') }}</p>@endif
@if($errors->has('form'))<p class="err" role="alert">{{ $errors->first('form') }}</p>@endif

<div class="kpis">
<div class="kpi"><div><small>Money taken</small><b>{{ $m($money_in) }}</b><small>{{ $totals['count'] }} receipts</small></div><i>＄</i></div>
<div class="kpi"><div><small>Tax</small><b>{{ $m($totals['tax']) }}</b><small>discounts {{ $m($totals['discount']) }}</small></div><i>%</i></div>
@if($totals['comp_count'])<div class="kpi warn"><div><small>Complimentary</small><b>{{ $m($totals['comp_value']) }}</b><small>{{ $totals['comp_count'] }} receipts, tallied as 0.00</small></div><i>♡</i></div>@endif
@if($totals['staff_count'])<div class="kpi warn"><div><small>Staff to pay</small><b>{{ $m($totals['staff_total']) }}</b><small>{{ $totals['staff_count'] }} receipts</small></div><i>☺</i></div>@endif
@if($shift->status === 'closed')<div class="kpi {{ $drawer['difference'] < 0 ? 'bad' : ($drawer['difference'] > 0 ? 'warn' : 'ok') }}"><div><small>Cash difference</small><b>{{ $drawer['difference'] === 0 ? 'Exact' : ($drawer['difference'] > 0 ? '+' : '−').$m(abs($drawer['difference'])) }}</b><small>{{ $drawer['difference'] < 0 ? 'shortage' : ($drawer['difference'] > 0 ? 'surplus' : 'counted = expected') }}</small></div><i>≠</i></div>@endif
</div>

<div class="row" style="gap:16px;flex-wrap:wrap;align-items:flex-start">
<div style="flex:1;min-width:300px">
<div class="card"><h3 style="margin-top:0">Payment modes</h3><table class="nodt"><thead><tr><th>Mode</th><th class="n">Payments</th><th class="n">Amount</th><th class="n">Refunded</th></tr></thead><tbody>
@foreach($modes as $x)<tr><td>{{ $x['label'] }}@unless($x['money']) <span class="tag {{ str_starts_with(strtolower($x['label']), 'comp') ? 'comp' : 'staff' }}">not money</span>@endunless</td><td class="n">{{ $x['count'] }}</td><td class="n {{ $x['money'] ? '' : 'zero' }}">{{ $m($x['amount']) }}</td><td class="n">{{ $m($x['refunded']) }}</td></tr>@endforeach
<tr class="tot"><td><b>Money received (net of refunds)</b></td><td></td><td class="n"><b>{{ $m($money_in) }}</b></td><td></td></tr>
@if(! count($modes))<tr><td colspan="4" class="muted">No payments yet.</td></tr>@endif</tbody></table></div>

<div class="card"><h3 style="margin-top:0">Cash drawer</h3><table class="nodt"><tbody>
<tr><td>Opening float</td><td class="n">{{ $m($drawer['opening']) }}</td></tr><tr><td>Cash sales</td><td class="n">+ {{ $m($drawer['cash_sales']) }}</td></tr><tr><td>Cash put in</td><td class="n">+ {{ $m($drawer['deposits']) }}</td></tr><tr><td>Cash taken out</td><td class="n">− {{ $m($drawer['withdrawals']) }}</td></tr>
<tr class="tot"><td><b>Expected in the drawer</b></td><td class="n"><b>{{ $m($drawer['expected']) }}</b></td></tr>
@if($shift->status === 'closed')<tr><td>Counted at closing</td><td class="n">{{ $m((int) $drawer['counted']) }}</td></tr><tr><td><b>Difference</b></td><td class="n"><b>{{ $drawer['difference'] === 0 ? '0.00 (exact)' : ($drawer['difference'] > 0 ? '+' : '−').$m(abs($drawer['difference'])) }}</b></td></tr>@endif
</tbody></table>
@if($movements->isNotEmpty())<h4>Cash in and out</h4><table class="nodt"><tbody>@foreach($movements as $v)<tr><td>{{ \Illuminate\Support\Carbon::parse($v->occurred_at)->format('H:i') }} · {{ ucfirst(str_replace('_', ' ', $v->type)) }}<br><small class="muted">{{ $v->reason }}</small></td><td class="n">{{ $m($v->amount_cents) }}</td></tr>@endforeach</tbody></table>@endif</div>
</div>

<div style="flex:1;min-width:300px">
<div class="card"><h3 style="margin-top:0">Closing count</h3>
@if($shift->status !== 'closed')<p class="muted">The cashier counts the drawer blind when closing, with up to three entries.</p>
@else
<table class="nodt"><thead><tr><th>Entry</th><th class="n">Entered</th></tr></thead><tbody>@forelse($counts as $c)<tr><td>#{{ $c['attempt'] }}@if(! empty($c['at'])) <small class="muted">{{ \Illuminate\Support\Carbon::parse($c['at'])->format('H:i') }}</small>@endif</td><td class="n">{{ $m($c['amount_cents']) }}</td></tr>@empty<tr><td colspan="2" class="muted">This till did not report its entries.</td></tr>@endforelse</tbody></table>
<p><b>{{ count($counts) ?: $shift->count_attempts }} {{ (count($counts) ?: $shift->count_attempts) === 1 ? 'entry' : 'entries' }}.</b> Result: @if($drawer['difference'] === 0)<span class="chip st-green">Exact</span>@elseif($drawer['difference'] < 0)<span class="chip st-red">Shortage {{ $m(abs($drawer['difference'])) }}</span> put on {{ $shift->cashier }}'s staff account @else<span class="chip st-yellow">Surplus {{ $m($drawer['difference']) }}</span> held in Money to be accounted for @endif</p>
@if($shift->close_note)<p class="muted">Cashier's note: {{ $shift->close_note }}</p>@endif
@endif</div>

@if($shift->status === 'closed')
@php($accepted = $shift->review_status === 'verified')
<div class="card"><h3 style="margin-top:0">Verify and accept</h3>
@if($accepted)<p><span class="chip st-green">Accepted</span> by {{ $reviewer ?? 'a manager' }} on {{ $shift->reviewed_at?->format('j M Y H:i') }}@if($shift->review_note)<br><span class="muted">{{ $shift->review_note }}</span>@endif</p>
@if($canVerify)<details style="margin-bottom:10px"><summary class="btn">Undo: reopen this shift</summary><form method="post" action="{{ route('till.reopen', $shift->id) }}" style="margin-top:8px;max-width:340px">@csrf<p class="muted">Its sales are taken out of the books again and it goes back to waiting for acceptance.</p><label>Why</label><input name="reason" maxlength="250" required><div style="margin-top:8px"><button class="btn">Reopen shift</button></div></form></details>@endif @endif
<p class="muted" style="margin-top:0">1. Check each way of paying against what the bank or M-Pesa shows. 2. Verify the cash. 3. Accept the shift.</p>
@foreach($checklist['modes'] as $i => $l)@continue($l['skip'])
<div style="border-top:1px solid var(--line);padding:10px 0"><div class="zhead"><div><b>{{ $l['label'] }}</b><br><small class="muted">System: {{ $m($l['system']) }}</small></div>
@if($l['rec'])<div style="text-align:right"><span class="chip {{ $l['rec']->outcome === 'verified' ? 'st-green' : ($l['rec']->outcome === 'over' ? 'st-yellow' : 'st-red') }}">{{ ['verified' => 'Verified', 'over' => 'Received more', 'staff' => 'On staff', 'writeoff' => 'Written off'][$l['rec']->outcome] }}</span>
@if($l['rec']->outcome !== 'verified')<br><small>Received {{ $m($l['rec']->received_cents) }} · {{ $l['rec']->difference_cents > 0 ? 'short '.$m($l['rec']->difference_cents) : 'over '.$m(abs($l['rec']->difference_cents)) }}</small>@endif @if($l['rec']->reason)<br><small class="muted">{{ $l['rec']->reason }}</small>@endif @if($canVerify && ! $accepted)<details style="margin-top:6px"><summary class="btn" style="font-size:12px">Undo</summary><form method="post" action="{{ route('till.undo', $shift->id) }}" style="margin-top:6px;min-width:220px">@csrf<input type="hidden" name="decision" value="{{ $l['rec']->id }}"><label>Why</label><input name="reason" maxlength="250" required><div style="margin-top:6px"><button class="btn">Undo decision</button></div></form></details>@endif</div>
@elseif($canVerify && ! $accepted)
<div><form method="post" action="{{ route('till.mode', $shift->id) }}" style="display:inline">@csrf<input type="hidden" name="mode" value="{{ $l['label'] }}"><input type="hidden" name="action" value="match"><button class="btn primary" title="The bank or M-Pesa shows the same amount">Matches: verify</button></form>
<details style="display:inline-block;vertical-align:top"><summary class="btn">Does not match</summary>
<form method="post" action="{{ route('till.mode', $shift->id) }}" style="margin-top:8px;min-width:260px">@csrf<input type="hidden" name="mode" value="{{ $l['label'] }}">
<label>Received at bank / M-Pesa</label><input name="received" inputmode="decimal" required>
<label>If less than the system</label><select name="action"><option value="staff">Add to a staff account</option><option value="writeoff">Write off (expense)</option></select>
<label>Staff member (for staff account)</label><select name="employee_id"><option value="">Choose…</option>@foreach($employees as $e)<option value="{{ $e->id }}">{{ $e->display_name }}</option>@endforeach</select>
<label>Reason</label><input name="reason" maxlength="250" required><div style="margin-top:8px"><button class="btn primary">Save</button></div></form></details></div>
@endif</div></div>
@endforeach
@php($c = $checklist['cash'])
<div style="border-top:1px solid var(--line);padding:10px 0"><div class="zhead"><div><b>Cash</b><br><small class="muted">@if($c['system'] === 0)Count matched the till.@elseif($c['system'] < 0)Shortage of {{ $m(abs($c['system'])) }}, already on {{ $shift->cashier }}'s staff account on the till.@else Surplus of {{ $m($c['system']) }}, held as money to be accounted for.@endif</small></div>
@if($c['rec'])<div style="text-align:right"><span class="chip {{ $c['rec']->outcome === 'verified' ? 'st-green' : ($c['rec']->outcome === 'over' ? 'st-yellow' : 'st-red') }}">{{ ['verified' => 'Verified', 'over' => 'Surplus noted', 'staff' => 'Charged to staff', 'writeoff' => 'Written off'][$c['rec']->outcome] }}</span>@if($c['rec']->reason)<br><small class="muted">{{ $c['rec']->reason }}</small>@endif @if($canVerify && ! $accepted)<details style="margin-top:6px"><summary class="btn" style="font-size:12px">Undo</summary><form method="post" action="{{ route('till.undo', $shift->id) }}" style="margin-top:6px;min-width:220px">@csrf<input type="hidden" name="decision" value="{{ $c['rec']->id }}"><label>Why</label><input name="reason" maxlength="250" required><div style="margin-top:6px"><button class="btn">Undo decision</button></div></form></details>@endif</div>
@elseif($canVerify && ! $accepted)
<div><form method="post" action="{{ route('till.cash', $shift->id) }}" style="min-width:280px">@csrf
@if($c['system'] === 0)<input type="hidden" name="action" value="verify"><button class="btn primary">Verify cash</button>
@elseif($c['system'] < 0)<label>Decision</label><select name="action"><option value="staff">Confirm charge to staff</option><option value="writeoff">Write off (expense)</option></select>
<label>Charge to</label><select name="employee_id"><option value="">{{ $cashierEmployee?->display_name ?? 'Choose…' }}</option>@foreach($employees as $e)<option value="{{ $e->id }}">{{ $e->display_name }}</option>@endforeach</select>
<label>Reason (needed to write off)</label><input name="reason" maxlength="250"><div style="margin-top:8px"><button class="btn primary">Confirm</button></div>
@else<input type="hidden" name="action" value="verify"><label>What you found about the surplus</label><input name="reason" maxlength="250" required><div style="margin-top:8px"><button class="btn primary">Verify cash</button></div>@endif</form></div>
@endif</div></div>
@if(! $accepted)<div style="border-top:1px solid var(--line);padding-top:12px">
@if($checklist['done'] && $canVerify)<form method="post" action="{{ route('till.accept', $shift->id) }}">@csrf<label>Note (optional)</label><input name="note" maxlength="250"><div style="margin-top:10px"><button class="btn primary">Accept shift</button></div></form>
@elseif(! $checklist['done'])<p class="muted">Still to verify: {{ implode(', ', $checklist['pending']) }}.</p>@else<p class="muted">Waiting for a manager to accept it.</p>@endif</div>@endif
</div>
@endif
</div></div>

@if($accepted ?? false)
@php($ch = app(\App\Services\CashHandlingService::class))
@php($pos = $ch->position(\App\Models\Shift::find($shift->id)))
@php($targets = $ch->targets($u ?? auth()->user(), $shift->site_id))
@php($placed = \App\Models\ShiftCashPlacement::with('account')->where('shift_id', $shift->id)->orderBy('id')->get())
<div class="card"><h3 style="margin-top:0">Where the cash went</h3>
<p>Cash taken at this shift: <b>{{ number_format($pos['collected'] / 100, 2) }}</b> · placed: <b>{{ number_format($pos['placed'] / 100, 2) }}</b> · still to place: <b>{{ number_format($pos['left'] / 100, 2) }}</b></p>
@if($placed->count())<table class="nodt"><tr><th>When</th><th>Where</th><th class="n">Amount</th><th>Reference</th><th></th></tr>@foreach($placed as $p)<tr @if($p->reversed_at) style="opacity:.5" @endif><td>{{ $p->created_at->format('Y-m-d H:i') }}</td><td>{{ $p->account?->name }} <span class="muted">({{ $p->kind === 'bank' ? 'banked' : 'safe' }})</span></td><td class="n">{{ number_format($p->amount_cents / 100, 2) }}</td><td>{{ $p->reference }}@php($docs = \App\Models\AccountEntryDocument::where('account_entry_id', $p->account_entry_id)->get())@foreach($docs as $d) · <a href="{{ route('finance.doc', $d) }}">slip</a>@endforeach</td>
<td>@if($p->reversed_at) undone @elseif(auth()->user()->allows('finance.approve'))<form method="post" action="{{ route('till.place.undo', [$shift->id, $p->id]) }}" class="inline">@csrf<input name="reason" placeholder="Reason" required style="width:130px;display:inline-block"> <button class="btn" onclick="return confirm('Undo this placement?')">Undo</button></form>@endif</td></tr>@endforeach</table>@endif
@if($pos['left'] > 0 && $canVerify)
@if($targets->isEmpty())<p class="muted">Create a safe or a bank account in Finance first, then place the cash here.</p>
@else<form method="post" action="{{ route('till.place', $shift->id) }}" enctype="multipart/form-data" style="margin-top:10px">@csrf
<div class="row" style="gap:10px;flex-wrap:wrap"><div style="flex:1;min-width:200px"><label>Put it in</label><select name="account">@foreach($targets as $t)<option value="{{ $t->id }}">{{ $t->name }} ({{ $t->kind === 'bank' ? 'bank: bank it' : 'safe' }})</option>@endforeach</select></div>
<div style="width:150px"><label>Amount</label><input type="number" step="0.01" min="0" name="amount" value="{{ number_format($pos['left'] / 100, 2, '.', '') }}"></div></div>
<label>Bank reference or slip number (needed for a bank)</label><input name="reference" maxlength="80">
<label>Banking slip (jpg, png or pdf; needed for a bank)</label><input type="file" name="slip" accept=".jpg,.jpeg,.png,.pdf">
<label>Note (optional)</label><input name="note" maxlength="250"><p class="mt"><button class="btn primary">Place cash</button></p></form>@endif
@endif
</div>
@endif
<div class="card"><h3 style="margin-top:0">Receipts</h3><div style="overflow:auto"><table class="nodt"><thead><tr><th>Receipt</th><th>Time</th><th>Waiter</th><th>Paid by</th><th class="n">Subtotal</th><th class="n">Discount</th><th class="n">Tax</th><th class="n">Total</th></tr></thead><tbody>
@forelse($receipts as $r)@php($sl = $r['sale'])
<tr><td><a href="{{ route('till.receipt', $sl->id) }}">#{{ $sl->pos_order_id }}</a>@if($r['kind'] === 'complimentary') <span class="tag comp">complimentary</span>@elseif($r['kind'] === 'staff') <span class="tag staff">staff: {{ $r['who'] }}</span>@elseif($r['kind'] === 'voided') <span class="tag">voided</span>@endif</td>
<td>{{ $sl->closed_at?->format('H:i') }}</td><td>{{ $sl->waiter }}</td><td>{{ implode(', ', $r['modes']) ?: '—' }}</td>
@if($r['kind'] === 'complimentary' || $r['kind'] === 'voided')<td class="n zero">0.00</td><td class="n zero">0.00</td><td class="n zero">0.00</td><td class="n zero">0.00 @if($r['kind'] === 'complimentary')<br><small>value {{ $m($sl->total_cents) }}</small>@endif</td>
@else<td class="n">{{ $m($sl->subtotal_cents) }}</td><td class="n">{{ $m($sl->discount_cents) }}</td><td class="n">{{ $m($sl->tax_cents) }}</td><td class="n"><b>{{ $m($sl->total_cents) }}</b></td>@endif</tr>
@empty<tr><td colspan="8" class="muted">No receipts in this shift yet.</td></tr>@endforelse
@if($receipts)<tr class="tot"><td colspan="4"><b>Totals ({{ $totals['count'] - $totals['comp_count'] }} paying receipts @if($totals['comp_count']), {{ $totals['comp_count'] }} complimentary at 0.00 @endif)</b></td><td class="n"><b>{{ $m($totals['subtotal']) }}</b></td><td class="n"><b>{{ $m($totals['discount']) }}</b></td><td class="n"><b>{{ $m($totals['tax']) }}</b></td><td class="n"><b>{{ $m($totals['total']) }}</b></td></tr>@endif
</tbody></table></div></div>
@endsection
