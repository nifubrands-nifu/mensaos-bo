@extends('layouts.app')
@section('title', $po->number)
@section('content')
@php($m = fn($c) => number_format($c/100, 2))
<h1>{{ $po->number }} <span class="badge">{{ str_replace('_',' ',ucfirst($po->status)) }}</span></h1>
<p class="no-print" style="margin:0 0 8px">@include('documents._print', ['type' => 'lpo', 'id' => $po->id])</p>
<p class="sub">{{ $po->supplier->name }} → {{ $po->site->name }}@if($po->expected_date) · expected {{ $po->expected_date->toDateString() }}@endif @if($po->notes) · {{ $po->notes }}@endif</p>
<div class="card"><table class="nodt"><thead><tr><th>Item</th><th class="n">Ordered</th><th class="n">Received</th><th class="n">Outstanding</th><th class="n">Unit cost</th><th class="n">Line total</th></tr></thead><tbody>
@foreach($po->lines as $l)<tr><td>{{ $l->item->name }} ({{ $l->item->unit }})</td><td class="n">{{ $l->qty + 0 }}</td><td class="n">{{ $l->received_qty + 0 }}</td><td class="n">{{ round($l->qty - $l->received_qty, 3) + 0 }}</td><td class="n">{{ $m($l->unit_cost_cents) }}</td><td class="n">{{ $m(round($l->qty * $l->unit_cost_cents)) }}</td></tr>@endforeach
<tr><th colspan="5" class="n">Total</th><th class="n">{{ $m($po->totalCents()) }}</th></tr></tbody></table></div>
@php($acts = collect(\App\Services\PurchasingService::TRANSITIONS)->filter(fn($t) => in_array($po->status, $t[0]) && $u->allows($t[2])))
@if($acts->isNotEmpty() || ($po->status === 'draft' && $u->allows('purchasing.manage')))
<div class="card"><h3 style="margin-top:0">Actions</h3>
@if($po->status === 'draft' && $u->allows('purchasing.manage'))<a class="btn" href="{{ route('purchasing.edit', $po) }}">Edit draft</a>@endif
@foreach($acts as $a => $t)
<form method="post" action="{{ route('purchasing.act', [$po, $a]) }}" class="inline" style="margin-right:8px">@csrf
@if($t[3])<input type="text" name="reason" placeholder="Reason" required style="width:220px;display:inline-block">@endif
<button class="btn {{ $a === 'approve' || $a === 'submit' ? 'primary' : '' }}" @if(in_array($a, ['cancel','close','reject'])) onclick="return confirm('{{ ucfirst($a) }} this order?')" @endif>{{ ucfirst($a) }}</button></form>
@endforeach</div>
@endif
@if(in_array($po->status, ['approved','partially_received']) && $u->allows('stock.receive'))
<form method="post" action="{{ route('purchasing.receive', $po) }}" class="card">@csrf<input type="hidden" name="key" value="{{ $key }}">
<h3 style="margin-top:0">Receive goods</h3><p class="muted">Enter what actually arrived. You cannot receive more than is outstanding. Stock is added at the agreed cost.</p>
<table class="nodt"><thead><tr><th>Item</th><th class="n">Outstanding</th><th style="width:130px">Received now</th><th>Batch, expiry, temperature</th></tr></thead><tbody>
@foreach($po->lines as $l)@php($left = round($l->qty - $l->received_qty, 3))<tr><td>{{ $l->item->name }}</td><td class="n">{{ $left + 0 }} {{ $l->item->unit }}</td><td>@if($left > 0)<input type="number" step="0.001" min="0" max="{{ $left }}" name="qty[{{ $l->id }}]">@else<span class="muted">complete</span>@endif</td>
<td>@if($left > 0)@if($l->item->tracks_batches)<input type="text" name="batch[{{ $l->id }}][batch_no]" placeholder="Batch no." size="9" maxlength="40"> <input type="date" name="batch[{{ $l->id }}][expiry]" title="Expiry date"> @endif @if($l->item->temp_max_c !== null)<input type="number" step="0.1" name="batch[{{ $l->id }}][temperature]" placeholder="°C (max {{ $l->item->temp_max_c + 0 }})" size="8" style="width:110px"> <input type="text" name="batch[{{ $l->id }}][temp_note]" placeholder="Why accepted if too warm" size="16" maxlength="250">@endif @endif</td></tr>@endforeach</tbody></table>
<div class="row" style="gap:12px;flex-wrap:wrap"><div style="flex:1;min-width:200px"><label>Delivery note / invoice no.</label><input type="text" name="reference" maxlength="80"></div><div style="flex:2;min-width:240px"><label>Notes</label><input type="text" name="notes" maxlength="255"></div></div>
<p class="mt"><button class="btn primary">Receive into stock</button></p></form>
@endif
@if(in_array($po->status, ['partially_received','received','closed']) && $u->allows('purchasing.manage'))<p><a class="btn" href="{{ route('invoices.new', ['po' => $po->id]) }}">Enter a supplier invoice</a></p>@endif
@if($receipts->isNotEmpty())<div class="card"><h3 style="margin-top:0">Deliveries</h3><table class="nodt"><tr><th>#</th><th>When</th><th>Reference</th><th>Notes</th><th></th></tr>
@foreach($receipts as $r)<tr><td>{{ $r->id }}</td><td>{{ $r->created_at?->format('Y-m-d H:i') }}</td><td>{{ $r->reference }}</td><td>{{ $r->notes }}</td><td class="n">@include('documents._print', ['type' => 'grn', 'id' => $r->id, 'label' => 'Print GRN'])</td></tr>@endforeach</table></div>@endif
<div class="card"><h3 style="margin-top:0">History</h3><table class="nodt"><tr><th>When</th><th>Action</th><th>By</th><th>Reason</th></tr>
@foreach($history as $h)<tr><td>{{ $h->created_at?->format('Y-m-d H:i') }}</td><td>{{ $h->action }}</td><td>{{ \App\Models\User::find($h->actor_user_id)?->name ?? '—' }}</td><td>{{ $h->reason }}</td></tr>@endforeach</table></div>
<p><a class="btn" href="{{ route('purchasing.orders') }}">Back to orders</a></p>
@endsection
