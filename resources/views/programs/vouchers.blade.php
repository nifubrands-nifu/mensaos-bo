@extends('layouts.app')
@section('title', 'Vouchers')
@section('content')
<h1>Vouchers</h1>
<p class="sub">A voucher is checked and spent here, once, whichever till presents it. Cancelling one stops it at once.</p>
@if($errors->has('form'))<div class="card err">{{ $errors->first('form') }}</div>@endif
@if($can)
<form method="post" action="{{ route('programs.voucher.issue') }}" class="card" style="max-width:960px">@csrf<h3 style="margin-top:0">Issue vouchers</h3>
<div class="row" style="gap:12px;flex-wrap:wrap">
<div style="width:150px"><label>Kind</label><select name="kind"><option value="amount">Amount off</option><option value="percent">Percent off</option></select></div>
<div style="width:120px"><label>Value</label><input type="text" name="value" required value="{{ old('value') }}"></div>
<div style="width:140px"><label>Minimum spend</label><input type="text" name="min_spend" value="{{ old('min_spend') }}"></div>
<div style="width:160px"><label>Valid from</label><input type="date" name="valid_from" value="{{ old('valid_from') }}"></div>
<div style="width:160px"><label>Valid to</label><input type="date" name="valid_to" value="{{ old('valid_to') }}"></div>
<div style="width:100px"><label>Uses each</label><input type="number" name="max_uses" min="1" value="{{ old('max_uses', 1) }}"></div>
<div style="width:100px"><label>How many</label><input type="number" name="count" min="1" max="500" value="{{ old('count', 1) }}"></div>
<div style="width:200px"><label>Campaign</label><input type="text" name="campaign" maxlength="80" value="{{ old('campaign') }}"></div>
<div style="width:160px"><label>Own code (optional)</label><input type="text" name="code" maxlength="20" value="{{ old('code') }}"></div>
<div style="width:240px"><label>Only for customer</label><select name="customer_id"><option value="">Anyone</option>@foreach($customers as $c)<option value="{{ $c->id }}">{{ $c->display_name }} ({{ $c->number }})</option>@endforeach</select></div></div>
<p class="mt"><button class="btn primary">Issue</button></p></form>
@endif
<form method="get" class="card"><div class="row" style="gap:12px;flex-wrap:wrap;align-items:end"><div><label>Code</label><input type="text" name="q" value="{{ request('q') }}"></div>
<div><label>Campaign</label><select name="campaign"><option value="">All</option>@foreach($campaigns as $c)<option {{ request('campaign') === $c ? 'selected' : '' }}>{{ $c }}</option>@endforeach</select></div>
<div><label>State</label><select name="state"><option value="">All</option><option value="issued" {{ request('state') === 'issued' ? 'selected' : '' }}>Issued</option><option value="void" {{ request('state') === 'void' ? 'selected' : '' }}>Cancelled</option></select></div>
<div><button class="btn">Filter</button> @if($can)<a class="btn" href="{{ request()->fullUrlWithQuery(['csv' => 1]) }}">CSV</a>@endif</div></div></form>
<div class="card"><table><thead><tr><th>Code</th><th>Worth</th><th>Valid</th><th class="n">Used</th><th>Campaign</th><th>Status</th><th></th></tr></thead><tbody>
@foreach($rows as $v)<tr><td>{{ $v->code }}</td><td>{{ $v->kind === 'amount' ? number_format($v->value_cents / 100, 2) : ($v->percent_bp / 100).'%' }}@if($v->min_spend_cents) <span class="muted">min {{ number_format($v->min_spend_cents / 100, 2) }}</span>@endif</td>
<td>{{ $v->valid_from?->toDateString() }} – {{ $v->valid_to?->toDateString() }}</td><td class="n">{{ $v->uses }}/{{ $v->max_uses }}</td><td>{{ $v->campaign }}</td><td>{{ $v->status === 'void' ? 'Cancelled' : 'Issued' }}</td>
<td>@if($can && $v->status === 'issued')<form method="post" action="{{ route('programs.voucher.void', $v) }}" style="display:flex;gap:4px">@csrf<input type="text" name="reason" placeholder="Reason" required style="width:120px"><button class="btn">Cancel</button></form>@endif</td></tr>@endforeach</tbody></table>
@if($rows->isEmpty())<p class="muted">No vouchers match.</p>@endif</div>
@endsection
