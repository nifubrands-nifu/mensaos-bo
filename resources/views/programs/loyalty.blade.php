@extends('layouts.app')
@section('title', 'Loyalty')
@section('content')
<h1>Loyalty</h1>
<p class="sub">Points are earned on closed sales that carry the customer, by the rule in force on the sale's date. A redemption is decided here, once, so it cannot be spent twice.</p>
@if($errors->has('form'))<div class="card err">{{ $errors->first('form') }}</div>@endif
<div class="card"><h3 style="margin-top:0">Rule in force</h3>
@if($current)<p>{{ $current->points_per_unit }} point(s) for every {{ number_format($current->earn_unit_cents / 100, 2) }} spent (from {{ $current->effective_from->toDateString() }}). One point is worth {{ number_format($current->redeem_value_cents / 100, 2) }}.@if($current->expiry_months) Points expire after {{ $current->expiry_months }} months.@endif
@if($current->tiers)<br>Tiers: @foreach($current->tiers as $t){{ $t['name'] }} from {{ $t['from_points'] }} points ({{ $t['multiplier_pct'] }}%){{ ! $loop->last ? ', ' : '' }}@endforeach @endif</p>@else<p class="muted">No rule yet, so nothing is earned.</p>@endif
@if($can)<form method="post" action="{{ route('programs.loyalty.accrue') }}" style="display:inline">@csrf<button class="btn">Post points for sales</button></form> <form method="post" action="{{ route('programs.loyalty.expire') }}" style="display:inline">@csrf<button class="btn">Expire old points</button></form>@endif</div>
@if($can)
<form method="post" action="{{ route('programs.loyalty.rule') }}" class="card" style="max-width:900px">@csrf<h3 style="margin-top:0">New rule</h3>
<div class="row" style="gap:12px;flex-wrap:wrap"><div><label>Starts on</label><input type="date" name="effective_from" value="{{ now()->toDateString() }}" required></div>
<div><label>Spend that earns points</label><input type="text" name="earn_unit" value="{{ old('earn_unit', '100') }}" required></div><div style="width:110px"><label>Points per step</label><input type="number" name="points_per_unit" value="{{ old('points_per_unit', 1) }}"></div>
<div><label>Value of one point</label><input type="text" name="redeem_value" value="{{ old('redeem_value', '1') }}" required></div><div style="width:130px"><label>Expiry (months)</label><input type="number" name="expiry_months" value="{{ old('expiry_months') }}"></div><div style="width:130px"><label>Smallest redemption</label><input type="number" name="min_redeem_points" value="{{ old('min_redeem_points', 0) }}"></div></div>
<label>Tiers (one per line: name, points in the last 12 months, multiplier %)</label><textarea name="tiers" rows="3" placeholder="Silver,500,125&#10;Gold,2000,150">{{ old('tiers') }}</textarea>
<label>Tenders that earn nothing (comma separated, e.g. voucher, gift)</label><input type="text" name="exclude_methods" value="{{ old('exclude_methods', 'voucher, gift') }}">
<label>Reason</label><input type="text" name="reason" maxlength="255" required value="{{ old('reason') }}"><p class="mt"><button class="btn primary">Save rule</button></p></form>
@endif
<div class="card"><h3 style="margin-top:0">Earlier and planned rules</h3><table class="nodt"><tr><th>From</th><th class="n">Per step</th><th class="n">Point value</th><th>Expiry</th><th>Reason</th></tr>
@foreach($rules as $r)<tr><td>{{ $r->effective_from->toDateString() }}</td><td class="n">{{ $r->points_per_unit }} / {{ number_format($r->earn_unit_cents / 100, 2) }}</td><td class="n">{{ number_format($r->redeem_value_cents / 100, 2) }}</td><td>{{ $r->expiry_months ? $r->expiry_months.' months' : 'never' }}</td><td>{{ $r->reason }}</td></tr>@endforeach</table></div>
<div class="card"><h3 style="margin-top:0">Members</h3>
<form method="get" class="row" style="gap:8px;align-items:end"><div><label>Find a customer to enrol</label><input type="text" name="q" value="{{ $q }}"></div><button class="btn">Search</button></form>
@if($found->isNotEmpty() && $can)<table class="nodt mt">@foreach($found as $c)<tr><td>{{ $c->display_name }} ({{ $c->number }})</td><td><form method="post" action="{{ route('programs.loyalty.enroll') }}">@csrf<input type="hidden" name="customer_id" value="{{ $c->id }}"><button class="btn">Enrol</button></form></td></tr>@endforeach</table>@endif
<table class="mt"><thead><tr><th>Customer</th><th>Status</th><th>Tier</th><th class="n">Points</th></tr></thead><tbody>
@foreach($members as $a)@php($t = $svc->tierFor($a->id))<tr><td><a href="{{ route('programs.loyalty.member', $a) }}">{{ $names[$a->customer_id]->display_name ?? '' }}</a> <span class="muted">{{ $names[$a->customer_id]->number ?? '' }}</span></td><td>{{ ucfirst($a->status) }}</td><td>{{ $t['name'] ?? '' }}</td><td class="n">{{ $svc->balance($a) }}</td></tr>@endforeach</tbody></table>
@if($members->isEmpty())<p class="muted">No members yet.</p>@endif</div>
@endsection
