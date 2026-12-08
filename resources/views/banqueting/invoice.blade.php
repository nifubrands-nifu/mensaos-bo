@extends('layouts.app')
@section('title', $inv->number)
@section('content')
@php($m = fn($c) => number_format($c / 100, 2))
<div class="card" style="max-width:820px">
<h1 style="margin-top:0">Invoice {{ $inv->number }}</h1>
<p>{{ $site->name }} · {{ $inv->invoice_date->toDateString() }}<br>Customer: <strong>{{ $customer->display_name }}</strong> ({{ $customer->number }})<br>Event: {{ $e->name }} ({{ $e->number }}) · {{ $venue->name ?? '' }} · {{ $inv->guests_billed }} guests billed</p>
<table><thead><tr><th>Description</th><th class="n">Qty</th><th class="n">Price</th><th class="n">VAT %</th><th class="n">Net</th><th class="n">VAT</th></tr></thead><tbody>
@foreach($inv->lines as $l)<tr><td>{{ $l['description'] }}</td><td class="n">{{ rtrim(rtrim(number_format($l['qty'], 2), '0'), '.') }}</td><td class="n">{{ $m($l['unit_price_cents']) }}</td><td class="n">{{ $l['tax_bp'] / 100 }}</td><td class="n">{{ $m($l['net_cents']) }}</td><td class="n">{{ $m($l['tax_cents']) }}</td></tr>@endforeach
<tr><th colspan="4" class="n">Subtotal / VAT</th><th class="n">{{ $m($inv->subtotal_cents) }}</th><th class="n">{{ $m($inv->tax_cents) }}</th></tr>
<tr><th colspan="4" class="n">Total</th><th class="n" colspan="2">{{ $m($inv->total_cents) }}</th></tr>
<tr><td colspan="4" class="n">Deposits and payments received</td><td class="n" colspan="2">{{ $m($inv->deposits_applied_cents) }}</td></tr>
<tr><th colspan="4" class="n">Balance charged to the corporate account</th><th class="n" colspan="2">{{ $m($inv->charged_to_account_cents) }}</th></tr></tbody></table>
@php($etx = \App\Models\EtimsEvent::where('doc_type', 'event_invoice')->where('doc_id', $inv->id)->first())
@if($etx)<p class="muted">eTIMS: {{ $etx->status }}@if($etx->cu_invoice_no) · KRA invoice {{ $etx->cu_invoice_no }}@endif @if($etx->error)· {{ $etx->error }}@endif</p>@endif
<p class="mt">@include('documents._print', ['type' => 'event_invoice', 'id' => $inv->id]) <a class="btn" href="{{ route('bq.event', $e) }}">Back to event</a></p></div>
@endsection
