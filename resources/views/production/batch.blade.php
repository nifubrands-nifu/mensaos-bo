@extends('layouts.app')
@section('title', 'Production order')
@section('content')
@php
  $m = fn ($c) => $c === null ? '—' : number_format($c / 100, 2);
  $open = in_array($b->status, ['planned', 'requisitioned', 'in_progress'], true);
  $steps = ['planned' => 'Planned', 'requisitioned' => 'Ingredients issued', 'in_progress' => 'In progress', 'completed' => 'Completed'];
  $order = array_keys($steps); $at = array_search($b->status, $order, true);
  $pill = ['planned' => 'draft', 'requisitioned' => 'info', 'in_progress' => 'warn', 'completed' => 'ok', 'cancelled' => 'bad'][$b->status];
  $yield = $b->actual_qty !== null && $b->expected_qty > 0 ? round($b->actual_qty / $b->expected_qty * 100, 1) : null;
  $sent = $b->transfers->sum('qty');
  $unitEst = $b->total_cents > 0 && $b->expected_qty > 0 ? $b->total_cents / $b->expected_qty : null;
@endphp
<div class="hr">
<div class="hr-head"><div><h1>{{ $b->number }} · {{ $items[$b->stock_item_id] ?? '' }}</h1><p class="sub">{{ $siteName }} · {{ $storageNames[$b->storage_id] ?? '' }} → {{ $storageNames[$b->target_storage_id] ?? '' }}{{ $b->planned_for ? ' · planned for '.$b->planned_for->format('d M Y') : '' }} · <a href="{{ route('batches.index') }}">All orders</a></p></div>
<div class="hr-tools"><span class="st {{ $pill }}">{{ ucfirst(str_replace('_', ' ', $b->status)) }}</span></div></div>
@if(session('ok'))<p class="ok">{{ session('ok') }}</p>@endif
@if($errors->has('form'))<div class="card err">{{ $errors->first('form') }}</div>@endif
@include('production._nav')
@if($b->status !== 'cancelled')<div class="seg2" style="margin-bottom:14px">@foreach($steps as $k => $lab)<a class="{{ array_search($k, $order, true) <= $at ? 'on' : '' }}" style="cursor:default">{{ $loop->iteration }}. {{ $lab }}</a>@endforeach</div>@endif
<div class="stats">
<div class="stat"><small>Materials</small><b>{{ $m($b->material_cents) }}</b><em>issued less returned</em></div>
<div class="stat"><small>Labour</small><b>{{ $m($b->labour_cents) }}</b></div>
<div class="stat"><small>Overheads</small><b>{{ $m($b->overhead_cents) }}</b></div>
<div class="stat"><small>{{ $open ? 'Work in progress' : 'Actual cost' }}</small><b>{{ $m($b->total_cents) }}</b><em>of which lost {{ $m($b->waste_cents) }}</em></div>
<div class="stat"><small>{{ $b->status === 'completed' ? 'Cost per unit' : 'Standard cost per unit' }}</small><b>{{ $m($b->status === 'completed' ? $b->unit_cost_cents : $b->standard_unit_cost_cents) }}</b><em>@if($b->status === 'completed' && $b->standard_unit_cost_cents) standard {{ $m($b->standard_unit_cost_cents) }} @elseif($unitEst) so far {{ $m($unitEst) }} @endif</em></div>
<div class="stat {{ $yield !== null && $yield < 100 - $rates['tolerance'] ? 'bad' : '' }}"><small>Yield</small><b>{{ $yield === null ? '—' : $yield.'%' }}</b><em>{{ $b->actual_qty === null ? 'expects '.($b->expected_qty + 0) : ($b->actual_qty + 0).' of '.($b->expected_qty + 0) }}</em></div>
</div>

<div class="card"><h3 style="margin-top:0">Ingredients (requisition)</h3>
<form method="post" action="{{ route('batches.issue', $b) }}">@csrf
<table class="nodt"><thead><tr><th>Ingredient</th><th class="n">Needed</th><th class="n">Issued</th><th class="n">Returned</th><th class="n">Lost</th><th class="n">Held</th><th class="n">Cost</th>@if($open && $canMake)<th>Issue now</th><th></th>@endif</tr></thead><tbody>
@foreach($b->lines as $l)@php $held = $l->issued_qty - $l->returned_qty - $l->wasted_qty; @endphp
<tr><td>{{ $items[$l->stock_item_id] ?? '' }} <span class="muted">{{ $units[$l->stock_item_id] ?? '' }}</span></td><td class="n">{{ $l->planned_qty + 0 }}</td><td class="n">{{ $l->issued_qty + 0 }}</td><td class="n">{{ $l->returned_qty + 0 }}</td><td class="n">{{ $l->wasted_qty + 0 }}</td><td class="n">{{ round($held, 3) + 0 }}</td><td class="n">{{ $m($l->cost_cents) }}</td>
@if($open && $canMake)<td><input type="number" step="0.001" min="0" name="qty[{{ $l->id }}]" placeholder="{{ max(0, round($l->planned_qty - $l->issued_qty, 3)) + 0 }}" style="width:110px"></td>
<td>@if($held > 0)<button type="submit" class="btn small" formaction="{{ route('batches.return', [$b, $l->id]) }}" formmethod="post" onclick="var q=prompt('Quantity to return to stock','{{ round($held, 3) + 0 }}');if(!q)return false;this.form.insertAdjacentHTML('beforeend','<input type=hidden name=qty value='+q+'>');">Return</button>@endif</td>@endif</tr>@endforeach</tbody></table>
@if($open && $canMake)<p class="mt"><button class="btn primary">Issue what is typed (blank = the rest of what is needed)</button> <span class="muted">Issuing takes the ingredients out of {{ $storageNames[$b->storage_id] ?? 'stock' }} at today's average cost.</span></p>@endif</form>
@if($open && $canMake)<form method="post" action="{{ route('batches.line', $b) }}" class="row" style="gap:8px;align-items:flex-end;margin-top:10px">@csrf<div><label>Extra ingredient</label><select name="stock_item_id">@foreach($allStock as $i)<option value="{{ $i->id }}">{{ $i->name }} ({{ $i->unit }})</option>@endforeach</select></div><div><label>Qty</label><input type="number" step="0.001" min="0.001" name="qty" style="width:100px" required></div><button class="btn">Add</button></form>@endif</div>

@if($open && $canMake)
<div class="card"><h3 style="margin-top:0">Next step</h3>
@if($b->status !== 'in_progress')<form method="post" action="{{ route('batches.start', $b) }}" class="inline">@csrf<button class="btn primary">Start cooking</button> <span class="muted">needs ingredients issued first</span></form>
@else<form method="post" action="{{ route('batches.complete', $b) }}" class="row" style="gap:10px;flex-wrap:wrap;align-items:flex-end">@csrf
<div><label>Good quantity made ({{ $units[$b->stock_item_id] ?? '' }})</label><input type="number" step="0.001" min="0.001" name="actual_qty" required placeholder="{{ $b->expected_qty + 0 }}"></div><div style="flex:1;min-width:200px"><label>Note</label><input type="text" name="note" maxlength="255"></div>
<button class="btn primary">Complete the batch</button></form><p class="muted mt">Standing overheads ({{ $rates['overhead_pct'] + 0 }}% of materials, {{ $m($rates['overhead_per_hour']) }} per labour hour) are added when you complete. The good units carry the whole cost, including what was lost.</p>@endif</div>
@endif

<div class="calwrap" style="grid-template-columns:1fr 1fr">
<div class="card"><h3 style="margin-top:0">Production labour</h3>
<table class="nodt"><thead><tr><th>Who</th><th class="n">Minutes</th><th class="n">Rate/h</th><th class="n">Cost</th></tr></thead><tbody>@forelse($b->labour as $x)<tr><td>{{ $x->name }}</td><td class="n">{{ $x->minutes }}</td><td class="n">{{ $m($x->rate_cents_per_hour) }}</td><td class="n">{{ $m($x->cost_cents) }}</td></tr>@empty<tr><td colspan="4" class="muted">None yet.</td></tr>@endforelse</tbody></table>
@if($open && $canMake)<form method="post" action="{{ route('batches.labour', $b) }}" class="grid2 mt">@csrf<div><label>Person</label><select name="employee_id"><option value="">Someone else (type below)</option>@foreach($people as $p)<option value="{{ $p->id }}">{{ $p->display_name }}</option>@endforeach</select></div><div><label>Name if not listed</label><input type="text" name="name" maxlength="120"></div>
<div><label>Minutes</label><input type="number" min="1" max="1440" name="minutes" required></div><div><label>Rate per hour (blank = {{ $m($rates['labour']) }})</label><input type="number" step="0.01" min="0" name="rate"></div><div class="full"><button class="btn">Add labour</button></div></form>@endif</div>
<div class="card"><h3 style="margin-top:0">Overheads</h3>
<table class="nodt"><thead><tr><th>Cost</th><th class="n">Amount</th></tr></thead><tbody>@forelse($b->overheads as $x)<tr><td>{{ $x->label }}@if($x->basis === 'rate') <span class="st info">standing</span>@endif</td><td class="n">{{ $m($x->amount_cents) }}</td></tr>@empty<tr><td colspan="2" class="muted">None yet.</td></tr>@endforelse</tbody></table>
@if($open && $canMake)<form method="post" action="{{ route('batches.overhead', $b) }}" class="grid2 mt">@csrf<div><label>What</label><input type="text" name="label" maxlength="120" placeholder="Gas, electricity, equipment…" required></div><div><label>Amount (cents)</label><input type="number" step="0.01" min="0.01" name="amount" required></div><div class="full"><button class="btn">Add overhead</button></div></form>@endif</div></div>

<div class="card"><h3 style="margin-top:0">Production wastage</h3>
<table class="nodt"><thead><tr><th>When</th><th>Item</th><th class="n">Qty</th><th>Stage</th><th>Reason</th><th class="n">Cost</th></tr></thead><tbody>@forelse($b->waste as $x)<tr><td>{{ $x->created_at->format('d M H:i') }}</td><td>{{ $x->stock_item_id ? ($items[$x->stock_item_id] ?? '') : 'The product' }}</td><td class="n">{{ $x->qty + 0 }}</td><td>{{ ucfirst($x->stage) }}</td><td>{{ $x->reason }}</td><td class="n">{{ $m($x->cost_cents) }}</td></tr>@empty<tr><td colspan="6" class="muted">Nothing lost.</td></tr>@endforelse</tbody></table>
@if($open && $canMake)<form method="post" action="{{ route('batches.waste', $b) }}" class="row mt" style="gap:8px;flex-wrap:wrap;align-items:flex-end">@csrf
<div><label>What was lost</label><select name="line_id"><option value="">The product itself</option>@foreach($b->lines as $l)<option value="{{ $l->id }}">{{ $items[$l->stock_item_id] ?? '' }}</option>@endforeach</select></div><div><label>Qty</label><input type="number" step="0.001" min="0.001" name="qty" style="width:100px" required></div>
<div><label>Stage</label><select name="stage">@foreach(['prep' => 'Preparation', 'cooking' => 'Cooking', 'handling' => 'Handling', 'spoilage' => 'Spoilage', 'other' => 'Other'] as $k => $v)<option value="{{ $k }}">{{ $v }}</option>@endforeach</select></div>
<div style="flex:1;min-width:180px"><label>Reason</label><input type="text" name="reason" maxlength="255" required></div><button class="btn">Record loss</button></form>@endif</div>

@if($b->status === 'completed')
<div class="card"><h3 style="margin-top:0">Production transfers</h3>
<p class="muted">{{ $b->actual_qty + 0 }} {{ $units[$b->stock_item_id] ?? '' }} made at {{ $m($b->unit_cost_cents) }} each; {{ $sent + 0 }} transferred.</p>
<table class="nodt"><thead><tr><th>When</th><th>From</th><th>To</th><th class="n">Qty</th><th class="n">Unit cost</th></tr></thead><tbody>@forelse($b->transfers as $x)<tr><td>{{ $x->created_at->format('d M H:i') }}</td><td>{{ $storageNames[$x->from_storage_id] ?? '' }}</td><td>{{ $storageNames[$x->to_storage_id] ?? '' }}</td><td class="n">{{ $x->qty + 0 }}</td><td class="n">{{ $m($x->unit_cost_cents) }}</td></tr>@empty<tr><td colspan="5" class="muted">Nothing transferred.</td></tr>@endforelse</tbody></table>
@if($canMake && $sent < $b->actual_qty)<form method="post" action="{{ route('batches.transfer', $b) }}" class="row mt" style="gap:8px;flex-wrap:wrap;align-items:flex-end">@csrf
<div><label>Send to</label><select name="to_storage_id">@foreach($storages as $st)@if($st->id !== $b->target_storage_id)<option value="{{ $st->id }}">{{ $st->name }}</option>@endif @endforeach</select></div><div><label>Qty</label><input type="number" step="0.001" min="0.001" name="qty" style="width:110px" value="{{ round($b->actual_qty - $sent, 3) + 0 }}" required></div><div style="flex:1;min-width:160px"><label>Note</label><input type="text" name="note" maxlength="255"></div><button class="btn">Transfer</button></form>@endif</div>
@endif

@if($b->status === 'cancelled')<div class="card err">Cancelled: {{ $b->cancel_reason }}. Lost so far: {{ $m($b->waste_cents) }}.</div>@endif
@if($open && $canMake)<div class="card"><form method="post" action="{{ route('batches.cancel', $b) }}" class="row" style="gap:8px;align-items:flex-end" onsubmit="return confirm('Cancel this order? Unused ingredients go back to stock.')">@csrf<div style="flex:1"><label>Cancel this order</label><input type="text" name="reason" placeholder="Reason" maxlength="255" required></div><button class="btn">Cancel order</button></form></div>@endif
</div>
@endsection
