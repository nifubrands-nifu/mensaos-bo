@extends('layouts.app')
@section('title', 'Enter invoice')
@section('content')
<h1>Enter supplier invoice · {{ $po->number }}</h1>
<p class="sub">{{ $po->supplier->name }} · {{ $po->site->name }}. Type what the paper invoice says. Quantities start at what was received and not yet invoiced, prices at the order price. Differences are flagged, not blocked.</p>
<form method="post" action="{{ route('invoices.store') }}" class="card" style="max-width:860px">@csrf<input type="hidden" name="po" value="{{ $po->id }}">
<div class="row" style="gap:12px;flex-wrap:wrap"><div style="flex:1;min-width:200px"><label>Supplier's invoice number</label><input type="text" name="invoice_no" maxlength="60" value="{{ old('invoice_no') }}" required></div>
<div style="width:220px"><label>Supplier's eTIMS invoice no.</label><input type="text" name="supplier_cu_no" maxlength="60" value="{{ old('supplier_cu_no') }}" placeholder="From the eTIMS receipt"></div>
<div style="width:180px"><label>Invoice date</label><input type="date" name="invoice_date" value="{{ old('invoice_date', now()->toDateString()) }}" required></div>
<div style="width:200px"><label>Total on the invoice</label><input type="number" step="0.01" min="0" name="stated_total" value="{{ old('stated_total') }}" required></div></div>
<table class="nodt mt"><thead><tr><th>Item</th><th class="n">Received, not yet invoiced</th><th style="width:140px">Invoiced qty</th><th style="width:150px">Unit price</th><th style="width:230px">Line discount (optional)</th></tr></thead><tbody>
@foreach($po->lines as $n => $l)<tr><td>{{ $l->item->name }} ({{ $l->item->unit }})<input type="hidden" name="lines[{{ $n }}][purchase_order_line_id]" value="{{ $l->id }}"></td><td class="n">{{ $left[$l->id] + 0 }}</td>
<td><input type="number" step="0.001" min="0" name="lines[{{ $n }}][qty]" value="{{ old("lines.$n.qty", $left[$l->id] > 0 ? $left[$l->id] + 0 : '') }}"></td><td><input type="number" step="0.01" min="0" name="lines[{{ $n }}][unit_cost]" value="{{ old("lines.$n.unit_cost", ($l->standard_unit_cost_cents ?: $l->unit_cost_cents) / 100) }}"></td>
<td style="white-space:nowrap"><select name="lines[{{ $n }}][discount_type]" style="width:92px"><option value="">None</option><option value="percent" @selected(old("lines.$n.discount_type") === 'percent')>%</option><option value="fixed" @selected(old("lines.$n.discount_type") === 'fixed')>Amount</option></select> <input type="number" step="0.01" min="0" name="lines[{{ $n }}][discount_value]" value="{{ old("lines.$n.discount_value") }}" style="width:90px" placeholder="0"></td></tr>@endforeach</tbody></table>
<p class="muted">Discount only the lines that were discounted on the paper invoice. A percentage or amount comes off that line's total; the other lines stay at full price. The unit price is the price printed before the discount.</p>
<h3 class="mt">Adjustments <span class="muted" style="font-weight:normal">(optional: discount, self-pickup allowance, rebate, delivery allowance)</span></h3>
<table class="nodt"><thead><tr><th>Adjustment</th><th style="width:140px">Amount (credit)</th><th>Reference</th><th>Remarks</th></tr></thead><tbody>
@for($a = 0; $a < 3; $a++)<tr><td><select name="adjustments[{{ $a }}][adjustment_item_id]"><option value="">—</option>@foreach($adjItems as $ai)<option value="{{ $ai->id }}" {{ (int) old("adjustments.$a.adjustment_item_id") === $ai->id ? 'selected' : '' }}>{{ $ai->name }}</option>@endforeach</select></td>
<td><input type="number" step="0.01" min="0" name="adjustments[{{ $a }}][amount]" value="{{ old("adjustments.$a.amount") }}"></td><td><input type="text" maxlength="80" name="adjustments[{{ $a }}][reference]" value="{{ old("adjustments.$a.reference") }}"></td><td><input type="text" maxlength="255" name="adjustments[{{ $a }}][remarks]" value="{{ old("adjustments.$a.remarks") }}"></td></tr>@endfor</tbody></table>
<p class="muted">Credits lower what is payable; the total on the invoice is the lines less the adjustments. They are separate records: the order's prices are not changed. A credit may need approval before the invoice can be approved.</p>
<p class="mt"><button class="btn primary">Enter invoice</button> <a class="btn" href="{{ route('purchasing.show', $po) }}">Cancel</a></p></form>
@endsection
