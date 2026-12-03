@extends('layouts.app')
@section('title', $po ? 'Edit '.$po->number : 'New purchase order')
@section('content')
<h1>{{ $po ? 'Edit '.$po->number : 'New purchase order' }}</h1>
<p class="sub">Saved as a draft. Nothing is ordered until it is submitted and approved. Unit cost is what you agreed with the supplier and is kept on the order.</p>
@php($rows = old('lines', $po ? $po->lines->map(fn($l) => ['stock_item_id' => $l->stock_item_id, 'qty' => $l->qty + 0, 'unit_cost' => ($l->standard_unit_cost_cents ?? $l->unit_cost_cents) / 100, 'discount_type' => $l->discount_type, 'discount_value' => $l->discount_value !== null ? $l->discount_value + 0 : ''])->all() : []))
@php($rows = array_pad(array_values($rows), max(5, count($rows) + 2), ['stock_item_id' => '', 'qty' => '', 'unit_cost' => '', 'discount_type' => '', 'discount_value' => '']))
<form method="post" action="{{ $po ? route('purchasing.update', $po) : route('purchasing.create') }}" class="card" style="max-width:900px">@csrf
<div class="row" style="gap:12px;flex-wrap:wrap">
<div style="flex:1;min-width:200px"><label>Deliver to site</label><select name="site_id">@foreach($sites as $s)<option value="{{ $s->id }}" {{ (int) old('site_id', $po->site_id ?? 0) === $s->id ? 'selected' : '' }}>{{ $s->name }}</option>@endforeach</select></div>
<div style="flex:1;min-width:200px"><label>Supplier</label><select name="supplier_id">@foreach($suppliers as $s)<option value="{{ $s->id }}" {{ (int) old('supplier_id', $po->supplier_id ?? 0) === $s->id ? 'selected' : '' }}>{{ $s->name }}</option>@endforeach</select></div>
<div style="width:170px"><label>Expected on</label><input type="date" name="expected_date" value="{{ old('expected_date', optional($po->expected_date ?? null)->toDateString()) }}"></div></div>
<label>Notes</label><input type="text" name="notes" maxlength="500" value="{{ old('notes', $po->notes ?? '') }}">
<table class="nodt mt"><thead><tr><th>Stock item</th><th style="width:140px">Quantity</th><th style="width:160px">Standard unit cost</th>@if(config('backoffice.purchase_adjustments.allow_discounts', true))<th style="width:130px">One-off discount</th><th style="width:110px">Value</th>@endif</tr></thead><tbody>
@foreach($rows as $n => $l)<tr><td><select name="lines[{{ $n }}][stock_item_id]"><option value="">—</option>@foreach($items as $i)<option value="{{ $i->id }}" {{ (int) ($l['stock_item_id'] ?? 0) === $i->id ? 'selected' : '' }}>{{ $i->name }} ({{ $i->unit }})</option>@endforeach</select></td>
<td><input type="number" step="0.001" min="0" name="lines[{{ $n }}][qty]" value="{{ $l['qty'] ?? '' }}"></td><td><input type="number" step="0.01" min="0" name="lines[{{ $n }}][unit_cost]" value="{{ $l['unit_cost'] ?? '' }}"></td>@if(config('backoffice.purchase_adjustments.allow_discounts', true))<td><select name="lines[{{ $n }}][discount_type]"><option value="">None</option><option value="percent" {{ ($l['discount_type'] ?? '') === 'percent' ? 'selected' : '' }}>Percentage %</option><option value="fixed" {{ ($l['discount_type'] ?? '') === 'fixed' ? 'selected' : '' }}>Fixed amount</option></select></td><td><input type="number" step="0.01" min="0" name="lines[{{ $n }}][discount_value]" value="{{ $l['discount_value'] ?? '' }}"></td>@endif</tr>@endforeach</tbody></table>
<p class="muted">A one-off discount applies to this order only: the standard cost, the item's price and the supplier's price list are never changed. Stock is received at the discounted cost. Leave unused rows empty. Save again to get more rows.</p>
<p class="mt"><button class="btn primary">Save draft</button> <a class="btn" href="{{ $po ? route('purchasing.show', $po) : route('purchasing.orders') }}">Cancel</a></p></form>
@endsection
