@extends('layouts.app')
@section('title', $c->number)
@section('content')
<h1>{{ $c->number }} <span class="badge">{{ ucfirst($c->status) }}</span></h1>
<p class="no-print" style="margin:0 0 8px">@include('documents._print', ['type' => 'stock_count', 'id' => $c->id])</p>
<p class="sub">{{ $site->name }}@if($c->notes) · {{ $c->notes }}@endif. Leave an item blank to leave its stock alone.</p>
<form method="post" action="{{ route('stockctl.count.save', $c) }}" class="card">@csrf
<table class="nodt"><thead><tr><th>Item</th><th>Unit</th>@if($show)<th class="n">Expected</th>@endif<th style="width:160px">Counted</th>@if($show)<th class="n">Difference</th>@endif</tr></thead><tbody>
@foreach($c->lines as $l)@php($d = $l->counted_qty === null ? null : round($l->counted_qty - $l->expected_qty, 3))<tr><td>{{ $l->item->name }}</td><td>{{ $l->item->unit }}</td>@if($show)<td class="n">{{ $l->expected_qty + 0 }}</td>@endif
<td>@if($c->status === 'open' && $can)<input type="number" step="0.001" min="0" name="counted[{{ $l->id }}]" value="{{ $l->counted_qty === null ? '' : $l->counted_qty + 0 }}">@else{{ $l->counted_qty === null ? '—' : $l->counted_qty + 0 }}@endif</td>
@if($show)<td class="n">@if($d !== null){{ ($d > 0 ? '+' : '').($d + 0) }}@endif</td>@endif</tr>@endforeach</tbody></table>
@if($c->status === 'open' && $can)<p class="mt"><button class="btn" name="do" value="save">Save counts</button> <button class="btn primary" name="do" value="submit">Save and submit for approval</button></p>@endif</form>
@if($show && $fig && ($fig['shortage'] > 0 || $fig['surplus'] > 0 || $case))
@php($m = fn ($v) => number_format($v / 100, 2))
<div class="card"><h3 style="margin-top:0">Shortage and surplus</h3>
<p>@if($fig['shortage'] > 0)<b>Shortage at cost: {{ $m($fig['shortage']) }}</b> @endif @if($fig['surplus'] > 0) Surplus at cost: {{ $m($fig['surplus']) }}@endif</p>
@if($fig['shortage'] > 0)<p>@if($fig['rule'])Rule: {{ $fig['rule']->name }}. Allowed this month {{ $m($fig['limit']) }}, already used {{ $m($fig['used']) }}. @else No tolerance rule applies. @endif Allowed now: <b>{{ $m($fig['allowed']) }}</b>. Excess: <b>{{ $m($fig['excess']) }}</b> <span class="chip st-{{ ['green' => 'green', 'amber' => 'yellow', 'red' => 'red'][$fig['band']] }}">{{ ['green' => 'Within tolerance', 'amber' => 'Amber: review', 'red' => 'Red: investigate'][$fig['band']] }}</span></p>@endif
<table class="nodt"><thead><tr><th>Item</th><th class="n">Expected</th><th class="n">Counted</th><th class="n">Difference</th><th class="n">Unit cost</th><th class="n">Value</th></tr></thead><tbody>
@foreach($fig['lines'] as $x)<tr><td>{{ $x['item'] }}</td><td class="n">{{ $x['expected'] + 0 }}</td><td class="n">{{ $x['counted'] + 0 }}</td><td class="n">{{ ($x['diff'] > 0 ? '+' : '').($x['diff'] + 0) }} {{ $x['unit'] }}</td><td class="n">{{ $x['unit_cost'] === null ? 'no cost yet' : $m($x['unit_cost']) }}</td><td class="n">{{ $m($x['value']) }}</td></tr>@endforeach</tbody></table>
@if($storageName)<p class="muted">Custody of {{ $storageName }}: {{ $respIds ? collect($respIds)->map(fn ($i) => $names[$i] ?? '')->implode(', ') : 'nobody set' }}.</p>@endif
@if($disps->isNotEmpty())<h4>Decisions</h4><table class="nodt"><thead><tr><th>What</th><th>Who</th><th class="n">Amount</th><th>Status</th><th></th></tr></thead><tbody>
@foreach($disps as $d)<tr><td>{{ \App\Services\StockReconciliationService::KINDS[$d->kind] }}<br><small class="muted">{{ $d->reason }}</small></td><td>{{ $d->employee_id ? ($names[$d->employee_id] ?? '') : '' }}</td><td class="n">{{ $m($d->amount_cents) }}@if($d->penalty_cents > 0)<br><small>+ {{ $m($d->penalty_cents) }} penalty</small>@endif</td>
<td>{{ ucfirst($d->status) }}@if($d->dispute_until && in_array($d->status, ['approved', 'acknowledged']))<br><small class="muted">dispute window to {{ $d->dispute_until->format('j M') }}</small>@endif @if($d->dispute_note)<br><small class="muted">{{ $d->dispute_note }}</small>@endif</td>
<td>@if($d->status !== 'cancelled')
@if($d->kind === 'chargeback' && $canCharge)
@if(in_array($d->status, ['proposed', 'disputed']))<form method="post" action="{{ route('stockctl.count.disposition', [$c, $d->id, 'approve']) }}" style="display:inline">@csrf<button class="btn small">Approve</button></form>@endif
@if($d->status === 'approved')<form method="post" action="{{ route('stockctl.count.disposition', [$c, $d->id, 'acknowledge']) }}" style="display:inline">@csrf<button class="btn small">They have seen it</button></form>@endif
@if(in_array($d->status, ['approved', 'acknowledged']))<form method="post" action="{{ route('stockctl.count.disposition', [$c, $d->id, 'dispute']) }}" style="margin-top:4px">@csrf<input name="note" placeholder="Dispute" size="12"> <button class="btn small">Dispute</button></form>@endif
@if($d->status === 'acknowledged')<form method="post" action="{{ route('stockctl.count.disposition', [$c, $d->id, 'release']) }}" style="display:inline">@csrf<button class="btn primary small">Release to payroll</button></form>@endif
@if($d->status === 'acknowledged')<form method="post" action="{{ route('stockctl.count.disposition', [$c, $d->id, 'settle']) }}" style="margin-top:4px">@csrf<select name="method">@foreach(\App\Services\StaffChargeService::METHODS as $k => $l)<option value="{{ $k }}">{{ $l }}</option>@endforeach</select> <input name="reference" placeholder="Receipt / M-Pesa code" size="14"> <button class="btn small">Staff paid, no payroll</button></form>@endif
@endif
@if($can)<form method="post" action="{{ route('stockctl.count.disposition', [$c, $d->id, 'cancel']) }}" style="margin-top:4px">@csrf<input name="reason" placeholder="Reason" required size="12"> <button class="btn small">Cancel</button></form>@endif
@endif</td></tr>@endforeach</tbody></table>@endif
@if($can && in_array($c->status, ['submitted', 'approved']) && $fig['excess'] > 0 && ($left === null || $left > 0))
@if($needsDecision)<p class="muted">The shortage is more than the tolerance allows, so what is left ({{ $m($left ?? $fig['excess']) }}) must be decided before the count can be approved.</p>@endif
<form method="post" action="{{ route('stockctl.count.dispose', $c) }}" style="max-width:440px">@csrf
<label>What happens to it</label><select name="kind">@foreach(\App\Services\StockReconciliationService::KINDS as $k => $l)<option value="{{ $k }}">{{ $l }}</option>@endforeach</select>
<label>Amount (blank = all that is left)</label><input type="number" name="amount" step="0.01" min="0.01">
<label>What you found</label><input name="reason" maxlength="250" required>
<label>Belongs to (reclassify only)</label><select name="account_id"><option value="">–</option>@foreach($accounts as $a)<option value="{{ $a->id }}">{{ $a->code }} {{ $a->name }}</option>@endforeach</select>
<label>Supplier (claim only)</label><select name="supplier_id"><option value="">–</option>@foreach($suppliers as $sp)<option value="{{ $sp->id }}">{{ $sp->name }}</option>@endforeach</select>
<label>Charge back to (blank = whoever had custody, by hours held)</label><select name="employee_ids[]" multiple size="4">@foreach($employees as $e)<option value="{{ $e->id }}">{{ $e->display_name }}</option>@endforeach</select>
<label>Penalty on top of cost (charge-back only)</label><input type="number" name="penalty" step="0.01" min="0" value="0">
<div style="margin-top:8px"><button class="btn primary">Save</button></div></form>
@endif</div>
@endif
@if($can && in_array($c->status, ['open','submitted']))
<div class="card"><h3 style="margin-top:0">Actions</h3>
@if($c->status === 'submitted')<form method="post" action="{{ route('stockctl.count.act', [$c, 'approve']) }}" class="inline" style="margin-right:8px">@csrf<button class="btn primary" onclick="return confirm('Approve and post the differences to stock?')">Approve and post differences</button></form>
<form method="post" action="{{ route('stockctl.count.act', [$c, 'reject']) }}" class="inline" style="margin-right:8px">@csrf<input type="text" name="reason" placeholder="Reason" required style="width:200px;display:inline-block"> <button class="btn">Send back</button></form>@endif
<form method="post" action="{{ route('stockctl.count.act', [$c, 'cancel']) }}" class="inline">@csrf<input type="text" name="reason" placeholder="Reason" required style="width:200px;display:inline-block"> <button class="btn" onclick="return confirm('Cancel this count?')">Cancel count</button></form></div>
@endif
<div class="card"><h3 style="margin-top:0">History</h3><table class="nodt"><tr><th>When</th><th>Action</th><th>By</th><th>Reason</th></tr>@foreach($history as $h)<tr><td>{{ $h['when'] }}</td><td>{{ $h['action'] }}</td><td>{{ $h['by'] }}</td><td>{{ $h['reason'] }}</td></tr>@endforeach</table></div>
<p><a class="btn" href="{{ route('stockctl.counts') }}">Back to counts</a></p>
@endsection
