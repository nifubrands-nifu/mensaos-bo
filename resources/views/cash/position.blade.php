@extends('layouts.app')
@section('title', 'Cash position')
@section('content')
<h1>Cash position</h1>
<p class="sub">Where the money is, what is about to be paid out, and what moved in the last 30 days. Cash flow over longer periods is in <a href="{{ route('accounting.report', ['type' => 'cash_flow']) }}">the Cash Flow Statement</a>.</p>
@php $cur = $locations->groupBy(fn ($l) => $l['a']->currency)->map(fn ($g) => $g->sum('balance')); @endphp
<div class="row" style="gap:12px;flex-wrap:wrap">
@foreach($cur as $c => $t)<div class="card" style="min-width:200px"><div class="muted">Cash and bank in {{ $c }}</div><div style="font-size:26px;font-weight:700">{{ number_format($t/100, 2) }}</div></div>@endforeach
<div class="card" style="min-width:200px"><div class="muted">Bills due in 30 days</div><div style="font-size:26px;font-weight:700">{{ number_format($billsTotal/100, 2) }}</div><a href="{{ route('bills.index') }}">{{ $bills->count() }} bill{{ $bills->count() === 1 ? '' : 's' }}</a></div>
<div class="card" style="min-width:200px"><div class="muted">Petty vouchers approved, not paid</div><div style="font-size:26px;font-weight:700">{{ number_format($vouchersApproved/100, 2) }}</div><a href="{{ route('petty.index') }}">Petty cash</a></div></div>
<div class="card"><h3 style="margin-top:0">Cash locations</h3><table><thead><tr><th>Location</th><th>Kind</th><th>Site</th><th>Currency</th><th class="n">Balance</th><th class="n">Float</th></tr></thead><tbody>
@foreach($locations as $l)<tr><td><a href="{{ route('finance.account', $l['a']) }}">{{ $l['a']->name }}</a></td><td>{{ $kinds[$l['a']->kind] }}</td><td>{{ $l['a']->site_id ? ($siteNames[$l['a']->site_id] ?? '') : 'Head office' }}</td><td>{{ $l['a']->currency }}</td><td class="n">{{ number_format($l['balance']/100, 2) }}</td><td class="n">{{ $l['a']->float_cents ? number_format($l['a']->float_cents/100, 2) : '' }}</td></tr>@endforeach</tbody></table>
@if($locations->isEmpty())<p class="muted">No cash locations yet.</p>@endif<p class="muted">The POS cash register is counted at each till shift. Add a safe, a petty cash box, a till float or a mobile money wallet for every other place cash is kept.</p></div>
<div class="card"><h3 style="margin-top:0">Next 30 days: what has to be paid</h3><table><thead><tr><th>Due</th><th>Payment</th><th>Pay to</th><th class="n">Amount</th></tr></thead><tbody>
@foreach($bills as $b)<tr><td>{{ $b->due_date->toDateString() }} @if($b->isOverdue())<span class="badge off">Overdue</span>@endif</td><td><a href="{{ route('bills.show', $b) }}">{{ $b->payment->name }}</a></td><td>{{ $b->payment->payee }}</td><td class="n">{{ $b->currency }} {{ number_format($b->amount_cents/100, 2) }}</td></tr>@endforeach</tbody></table>
@if($bills->isEmpty())<p class="muted">Nothing due.</p>@endif</div>
<div class="card"><h3 style="margin-top:0">Money moved in the last 30 days</h3><table><thead><tr><th>Type</th><th class="n">In</th><th class="n">Out</th></tr></thead><tbody>
@foreach($moves as $m)<tr><td>{{ ucfirst(str_replace('_', ' ', $m->type)) }}</td><td class="n">{{ $m->money_in ? number_format($m->money_in/100, 2) : '' }}</td><td class="n">{{ $m->money_out ? number_format($m->money_out/100, 2) : '' }}</td></tr>@endforeach</tbody></table>
@if($moves->isEmpty())<p class="muted">No movement yet. Transfers between your own accounts are left out.</p>@endif</div>
@endsection
