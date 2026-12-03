@extends('layouts.app')
@section('title', 'Petty cash vouchers')
@section('content')
<h1>Petty cash vouchers</h1>
<p class="sub">Small amounts paid out of a cash location. The cash comes from a bank withdrawal topped up into the box; every payout needs a voucher, an approval by someone else, and a receipt number.</p>
@if($errors->any())<div class="card err">{{ $errors->first() }}</div>@endif
<p><a class="btn primary" href="{{ route('petty.new') }}">New voucher</a></p>
<div class="card"><h3 style="margin-top:0">Cash locations and floats</h3>
<table><thead><tr><th>Location</th><th>Kept by</th><th class="n">In the box</th><th class="n">Float</th><th class="n">To top up</th><th class="n">Approved, not paid</th><th class="n">Paid out (30 days)</th>@if($canManage)<th>Top up from</th>@endif</tr></thead><tbody>
@foreach($locations as $l)@php $a = $l['a']; $p = $l['p']; @endphp
<tr><td><a href="{{ route('finance.account', $a) }}">{{ $a->name }}</a></td><td>{{ $a->custodian_id ? \App\Models\User::whereKey($a->custodian_id)->value('name') : '' }}</td>
<td class="n">{{ $a->currency }} {{ number_format($p['balance']/100, 2) }}</td><td class="n">{{ $p['float'] ? number_format($p['float']/100, 2) : '' }}</td>
<td class="n" style="{{ $p['shortfall'] ? 'color:#b00020;font-weight:700' : '' }}">{{ $p['shortfall'] ? number_format($p['shortfall']/100, 2) : '' }}</td>
<td class="n">{{ $p['approved_unpaid'] ? number_format($p['approved_unpaid']/100, 2) : '' }}</td><td class="n">{{ number_format($p['paid_30d']/100, 2) }}</td>
@if($canManage)<td><form method="post" action="{{ route('petty.topup', $a) }}" class="row" style="gap:6px;flex-wrap:nowrap">@csrf<select name="from" required>@foreach($banks->where('currency', $a->currency) as $b)<option value="{{ $b->id }}">{{ $b->name }}</option>@endforeach</select><input type="number" name="amount" step="0.01" min="0" placeholder="{{ $p['shortfall'] ? number_format($p['shortfall']/100, 2) : 'Amount' }}" style="width:110px"><button class="btn">Top up</button></form></td>@endif</tr>
@endforeach</tbody></table>
@if($locations->isEmpty())<p class="muted">No cash locations yet. Add a petty cash, safe, till float or mobile money account under Finances, Cash Balance.</p>@endif
<p class="muted">Leave the amount empty to bring the box back to its float. A top-up is a transfer from the bank, so the withdrawal is already accounted for.</p></div>
<div class="card"><form method="get" class="row" style="gap:12px;align-items:end;flex-wrap:wrap">
@if($canSeeAll)<div><label>Show</label><select name="scope" onchange="this.form.submit()"><option value="">My vouchers</option><option value="all" {{ $all ? 'selected' : '' }}>All vouchers at my sites</option></select></div>@endif
<div><label>Status</label><select name="status" onchange="this.form.submit()"><option value="">All</option>@foreach($labels as $k => $l)<option value="{{ $k }}" {{ $status === $k ? 'selected' : '' }}>{{ $l }}</option>@endforeach</select></div>
<div><label>Location</label><select name="account" onchange="this.form.submit()"><option value="">All</option>@foreach($locations as $l)<option value="{{ $l['a']->id }}" {{ (string) $account === (string) $l['a']->id ? 'selected' : '' }}>{{ $l['a']->name }}</option>@endforeach</select></div></form></div>
@include('partials.date-range', ['dr' => $dr, 'action' => route('petty.index'), 'keep' => ['scope' => request('scope'), 'status' => $status, 'account' => $account]])
<div class="card"><table><thead><tr><th>Voucher</th><th>Date</th><th>Paid to</th><th>Category</th><th>For</th><th>Location</th><th>Status</th><th class="n">Amount</th><th></th></tr></thead><tbody>
@foreach($rows as $v)<tr><td><a href="{{ route('petty.show', $v) }}">{{ $v->number }}</a></td><td>{{ $v->voucher_date->toDateString() }}</td><td>{{ $v->payee }}</td><td>{{ $v->category->name }}</td><td>{{ $v->description }}</td><td>{{ $v->account->name }}</td><td>{{ $labels[$v->status] }}</td><td class="n">{{ $v->currency }} {{ number_format($v->amount_cents/100, 2) }}</td>
<td style="white-space:nowrap">@if(in_array($v->status, ['draft','rejected']))<a class="btn" href="{{ route('petty.edit', $v) }}">Edit</a> @endif @include('partials.txn-delete', ['type' => 'petty_voucher', 'm' => $v])</td></tr>@endforeach</tbody></table>
@if($rows->isEmpty())<p class="muted">No vouchers here yet.</p>@endif</div>
@endsection
