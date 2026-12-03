@extends('layouts.app')
@section('title', 'Corporate accounts')
@section('content')
@php($m = fn($c) => number_format($c/100, 2))
<h1>Corporate accounts</h1>
<p class="sub">Companies that charge to an account: a credit limit, payment terms and the people allowed to charge. The balance is the sum of its ledger.</p>
@if($errors->has('form'))<div class="card err">{{ $errors->first('form') }}</div>@endif
@if($can)
<form method="post" action="{{ route('programs.account.save') }}" class="card" style="max-width:900px">@csrf
<h3 style="margin-top:0">New account</h3>
<div class="row" style="gap:12px;flex-wrap:wrap">
<div style="flex:2;min-width:220px"><label>Company</label><select name="customer_id" required><option value="">Choose…</option>@foreach($companies as $c)<option value="{{ $c->id }}">{{ $c->display_name }} ({{ $c->number }})</option>@endforeach</select></div>
<div style="width:150px"><label>Credit limit</label><input type="text" name="credit_limit" value="{{ old('credit_limit') }}" required></div>
<div style="width:150px"><label>Offline limit</label><input type="text" name="offline_limit" value="{{ old('offline_limit', '0') }}"></div>
<div style="width:110px"><label>Terms (days)</label><input type="number" name="terms_days" min="0" max="180" value="{{ old('terms_days', 30) }}"></div>
<div style="width:200px"><label>Billing reference</label><input type="text" name="billing_ref" maxlength="60" value="{{ old('billing_ref') }}"></div>
<div style="width:220px"><label>Billing email</label><input type="email" name="billing_email" value="{{ old('billing_email') }}"></div></div>
<p class="muted">The offline limit is the most one sale may charge when the till cannot reach us. Only company customers without an account are listed: add the company in the Directory first.</p>
<p class="mt"><button class="btn primary">Create account</button></p></form>
<form method="post" action="{{ route('programs.account.sync') }}" class="card">@csrf<button class="btn">Bring in charges from sales</button> <span class="muted">Sales paid on an account become charges. Safe to run again.</span></form>
@endif
<div class="card"><table><thead><tr><th>Account</th><th>Company</th><th>Status</th><th class="n">Limit</th><th class="n">Balance</th><th class="n">Available</th></tr></thead><tbody>
@foreach($rows as $a)<tr><td><a href="{{ route('programs.account', $a) }}">{{ $a->number }}</a></td><td>{{ $names[$a->customer_id] ?? '' }}</td><td>{{ ucfirst(str_replace('_', ' ', $a->status)) }} @if($a->over_limit)<span class="badge off">Over limit</span>@endif</td><td class="n">{{ $m($a->credit_limit_cents) }}</td><td class="n">{{ $m($svc->balance($a)) }}</td><td class="n">{{ $m($svc->available($a)) }}</td></tr>@endforeach</tbody></table>
@if($rows->isEmpty())<p class="muted">No corporate accounts yet.</p>@endif</div>
@endsection
