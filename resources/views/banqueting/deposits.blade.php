@extends('layouts.app')
@section('title', 'Deposit rules')
@section('content')
<h1>Deposit rules</h1>
<p class="sub">Ask for a deposit by day, date range, time, area or party size. The highest-priority matching rule applies; if two tie, the more specific one wins. An amount of 0 means "no deposit" for that case (use it to exempt a day or area). A booking keeps the terms it was made under, so changing a rule never changes an existing booking.</p>
@if(session('ok'))<div class="card ok">{{ session('ok') }}</div>@endif
@if($errors->any())<div class="card err">@foreach($errors->all() as $e){{ $e }}<br>@endforeach</div>@endif
@if(! $site)<p class="muted">No site available to you.</p>@else
<form method="get" class="row"><div><label>Site</label><select name="site" onchange="this.form.submit()">@foreach($sites as $x)<option value="{{ $x->id }}" {{ $x->id === $site->id ? 'selected' : '' }}>{{ $x->code }} — {{ $x->name }}</option>@endforeach</select></div></form>
<div class="card"><table><thead><tr><th>Rule</th><th>Applies</th><th>Priority</th><th>Pay within</th><th>Refund</th><th></th></tr></thead><tbody>
@forelse($rules as $x)<tr><td>{{ $x->name }} @unless($x->is_active)<span class="badge off">Off</span>@endunless</td><td>{{ \App\Services\DepositRuleService::describe($x) }}</td><td>{{ $x->priority }}</td><td>{{ $x->hold_hours }} h</td>
<td>{{ \App\Services\DepositRuleService::POLICIES[$x->refund_policy] }}@if($x->refund_policy === 'until') ({{ $x->refund_hours }} h)@endif</td>
<td>@if($can)<a href="{{ route('bq.deposits', ['site' => $site->id, 'rule' => $x->id]) }}">Edit</a> <form method="post" action="{{ route('bq.deposits.delete', $x) }}" style="display:inline" onsubmit="return confirm('Remove this rule?')">@csrf<button class="btn">Remove</button></form>@endif</td></tr>
@empty<tr><td colspan="6" class="muted">No rules: no deposit is asked.</td></tr>@endforelse</tbody></table></div>
@if($can)
@php($e = $edit)
<form method="post" action="{{ route('bq.deposits.save') }}" class="card" style="max-width:1000px">@csrf<input type="hidden" name="site_id" value="{{ $site->id }}">@if($e)<input type="hidden" name="id" value="{{ $e->id }}">@endif
<h3 style="margin-top:0">{{ $e ? 'Edit rule' : 'New rule' }}</h3>
<div class="row" style="gap:12px;flex-wrap:wrap">
<div style="width:220px"><label>Name</label><input type="text" name="name" maxlength="80" required value="{{ old('name', $e?->name) }}"></div>
<div style="width:100px"><label>Priority</label><input type="number" name="priority" min="0" max="1000" value="{{ old('priority', $e?->priority ?? 10) }}"></div>
<div style="width:180px"><label>Area</label><select name="venue_id"><option value="">All areas</option>@foreach($venues as $v)<option value="{{ $v->id }}" {{ (string) old('venue_id', $e?->venue_id) === (string) $v->id ? 'selected' : '' }}>{{ $v->name }}</option>@endforeach</select></div>
<div style="width:140px"><label>From date</label><input type="date" name="date_from" value="{{ old('date_from', $e?->date_from?->toDateString()) }}"></div>
<div style="width:140px"><label>To date</label><input type="date" name="date_to" value="{{ old('date_to', $e?->date_to?->toDateString()) }}"></div>
<div style="width:100px"><label>From time</label><input type="text" name="time_from" placeholder="18:00" value="{{ old('time_from', $e?->time_from) }}"></div>
<div style="width:100px"><label>To time</label><input type="text" name="time_to" placeholder="22:00" value="{{ old('time_to', $e?->time_to) }}"></div>
<div style="width:110px"><label>Smallest party</label><input type="number" name="min_party" min="1" value="{{ old('min_party', $e?->min_party ?? 1) }}"></div>
<div style="width:110px"><label>Largest party</label><input type="number" name="max_party" min="1" value="{{ old('max_party', $e?->max_party) }}"></div></div>
<label>Days (none ticked = every day)</label><div class="row" style="gap:12px">@foreach(['Sun','Mon','Tue','Wed','Thu','Fri','Sat'] as $i => $d)<label class="check" style="width:auto"><input type="checkbox" name="weekdays[]" value="{{ $i }}" {{ in_array($i, (array) old('weekdays', $e?->weekdays ?? []), true) ? 'checked' : '' }}> {{ $d }}</label>@endforeach</div>
<div class="row" style="gap:12px;flex-wrap:wrap">
<div style="width:160px"><label>Charge</label><select name="mode">@foreach(\App\Services\DepositRuleService::MODES as $k => $l)<option value="{{ $k }}" {{ old('mode', $e?->mode) === $k ? 'selected' : '' }}>{{ $l }}</option>@endforeach</select></div>
<div style="width:120px"><label>Amount</label><input type="text" name="amount" value="{{ old('amount', $e ? number_format($e->amount_cents / 100, 2, '.', '') : '') }}" placeholder="500.00"></div>
<div style="width:120px"><label>Cap (optional)</label><input type="text" name="max_amount" value="{{ old('max_amount', $e?->max_cents !== null ? number_format($e->max_cents / 100, 2, '.', '') : '') }}"></div>
<div style="width:130px"><label>Hours to pay</label><input type="number" name="hold_hours" min="1" value="{{ old('hold_hours', $e?->hold_hours ?? 24) }}"></div>
<div style="width:270px"><label>Refunds</label><select name="refund_policy">@foreach(\App\Services\DepositRuleService::POLICIES as $k => $l)<option value="{{ $k }}" {{ old('refund_policy', $e?->refund_policy ?? 'until') === $k ? 'selected' : '' }}>{{ $l }}</option>@endforeach</select></div>
<div style="width:150px"><label>Refunds close (h before)</label><input type="number" name="refund_hours" min="0" value="{{ old('refund_hours', $e?->refund_hours ?? 24) }}"></div></div>
<label class="check"><input type="checkbox" name="is_active" value="1" {{ old('is_active', $e?->is_active ?? true) ? 'checked' : '' }}> Active</label>
<p class="muted">Money is recorded here, not collected: guests are told how to pay (see Online booking › payment instructions) and staff record what arrived on the reservation. The hold starts when the booking is confirmed; unpaid bookings release their table when it runs out.</p>
<p class="mt"><button class="btn primary">Save rule</button>@if($e) <a href="{{ route('bq.deposits', ['site' => $site->id]) }}">Cancel</a>@endif</p></form>
@endif
@endif
@endsection
