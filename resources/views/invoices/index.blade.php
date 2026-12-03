@extends('layouts.app')
@section('title', 'Supplier invoices')
@section('content')
<h1>Supplier invoices</h1>
<p class="sub">Invoices are checked against the order and what was received. Enter one from the order's page once goods have arrived. Paying approved invoices comes with the finance part.</p>
@if($payables)<div class="card"><h3 style="margin-top:0">Approved, still to pay</h3><table class="nodt"><tr><th>Supplier</th><th>Invoice</th><th>Due</th><th class="n">Amount</th><th></th></tr>
@foreach($payables as $p)<tr><td>{{ $p['supplier'] }}</td><td><a href="{{ route('invoices.show', $p['id']) }}">{{ $p['invoice_no'] }}</a></td><td>{{ $p['due'] }}</td><td class="n">{{ number_format($p['amount_cents']/100, 2) }}</td><td>@if($p['days_late'] > 0)<span class="badge warn">{{ $p['days_late'] }} day{{ $p['days_late'] === 1 ? '' : 's' }} late</span>@endif</td></tr>@endforeach</table></div>@endif
@include('partials.date-range', ['dr' => $dr, 'action' => route('invoices.index'), 'keep' => ['status' => $status]])
<div class="card"><form method="get"><label>Status</label><select name="status" onchange="this.form.submit()" style="max-width:220px"><option value="">All</option>@foreach(['entered','approved','paid','disputed','void'] as $s)<option value="{{ $s }}" {{ $status === $s ? 'selected' : '' }}>{{ ucfirst($s) }}</option>@endforeach</select></form></div>
<div class="card"><table><thead><tr><th>Invoice</th><th>Supplier</th><th>Order</th><th>Site</th><th>Due</th><th>Status</th><th>Invoice date</th><th class="n">Total</th><th></th></tr></thead><tbody>
@foreach($rows as $i)<tr><td><a href="{{ route('invoices.show', $i) }}">{{ $i->invoice_no }}</a></td><td>{{ $i->supplier->name }}</td><td>{{ $i->order->number }}</td><td>{{ $siteNames[$i->site_id] ?? '' }}</td><td>{{ $i->due_date->toDateString() }}</td><td>{{ ucfirst($i->status) }}</td><td>{{ $i->invoice_date->toDateString() }}</td><td class="n">{{ number_format($i->stated_total_cents/100, 2) }}</td><td style="white-space:nowrap">@if(in_array($i->status, ['entered','disputed']) && auth()->user()->allows('purchasing.manage'))<a class="btn" href="{{ route('invoices.edit', $i) }}">Edit</a> @endif @include('partials.txn-delete', ['type' => 'supplier_invoice', 'm' => $i]) @if($i->exceptions)<span class="badge warn">{{ count($i->exceptions) }} difference{{ count($i->exceptions) === 1 ? '' : 's' }}</span>@endif</td></tr>@endforeach</tbody></table>
@if($rows->isEmpty())<p class="muted">No invoices yet.</p>@endif</div>
@endsection
