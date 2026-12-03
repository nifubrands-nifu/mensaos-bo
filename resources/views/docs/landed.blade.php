@extends('layouts.app')
@section('title', 'Landed costs')
@section('content')
<h1>Landed costs</h1>
<p class="sub">Freight, duty and handling added to a delivery after the goods are in. The amount is spread over the lines of the receipt, by value or by quantity, and added to the value of the stock on hand, so the average cost rises. Cost that belongs to stock already used has nothing to attach to and is shown as "not applied".</p>
@if($errors->has('form'))<div class="card err">{{ $errors->first('form') }}</div>@endif
<form method="get" class="card"><div class="row" style="gap:12px;align-items:end"><div><label>Goods receipt</label><select name="receipt"><option value="">Choose…</option>@foreach($receipts as $x)<option value="{{ $x->id }}" {{ $rc && $rc->id === $x->id ? 'selected' : '' }}>#{{ $x->id }} · {{ $x->created_at->format('Y-m-d') }}{{ $x->reference ? ' · '.$x->reference : '' }}</option>@endforeach</select></div><div><button class="btn">Open</button></div></div></form>
@if($rc)
<div class="card"><h3 style="margin-top:0">Receipt #{{ $rc->id }}{{ $po ? ' on '.$po->number : '' }}</h3>
<table class="nodt"><tr><th>Item</th><th class="n">Quantity</th><th class="n">Cost each</th></tr>@foreach($rcLines as $l)<tr><td>{{ $items[$l->stock_item_id] ?? '?' }}</td><td class="n">{{ $l->qty + 0 }}</td><td class="n">{{ number_format($l->unit_cost_cents / 100, 2) }}</td></tr>@endforeach</table></div>
@if($can)<form method="post" action="{{ route('docs.landed.add') }}" class="card">@csrf<input type="hidden" name="receipt" value="{{ $rc->id }}"><div class="row" style="gap:12px;flex-wrap:wrap;align-items:end">
<div><label>Cost</label><input type="text" name="label" maxlength="80" placeholder="Freight" required></div><div><label>Amount</label><input type="number" step="0.01" min="0.01" name="amount" required size="10"></div>
<div><label>Spread</label><select name="basis">@foreach($bases as $k => $l)<option value="{{ $k }}">{{ $l }}</option>@endforeach</select></div><div style="flex:1;min-width:160px"><label>Note</label><input type="text" name="note" maxlength="255"></div><div><button class="btn primary">Add</button></div></div></form>@endif
<div class="card"><table><thead><tr><th>Cost</th><th class="n">Amount</th><th>Spread</th><th>Status</th><th></th></tr></thead><tbody>
@foreach($costs as $c)<tr><td>{{ $c->label }}@if($c->lines->where('applied', false)->count()) <span class="muted">({{ $c->lines->where('applied', false)->count() }} line(s) not applied: no stock on hand)</span>@endif</td><td class="n">{{ number_format($c->amount_cents / 100, 2) }}</td><td>{{ $bases[$c->basis] ?? $c->basis }}</td><td>{{ $c->status === 'voided' ? 'Voided: '.$c->void_reason : 'Posted' }}</td>
<td>@if($can && $c->status === 'posted')<form method="post" action="{{ route('docs.landed.void', $c) }}" class="row" style="gap:6px">@csrf<input type="text" name="reason" placeholder="Reason" required maxlength="255" size="14"><button class="btn">Void</button></form>@endif</td></tr>@endforeach</tbody></table>
@if($costs->isEmpty())<p class="muted">No landed costs on this receipt.</p>@endif</div>
@endif
@endsection
