@extends('layouts.app')
@section('title', $a->number)
@section('content')
@php($m = fn($c) => number_format($c/100, 2))
<h1>{{ $a->number }} · {{ $customer->display_name ?? '' }}</h1>
<p class="sub">{{ ucfirst(str_replace('_', ' ', $a->status)) }} · limit {{ $m($a->credit_limit_cents) }} · terms {{ $a->terms_days }} days · balance <strong>{{ $m($svc->balance($a)) }}</strong> · available {{ $m($svc->available($a)) }}@if($a->over_limit) · <span class="err">over its limit</span>@endif</p>
@if($errors->has('form'))<div class="card err">{{ $errors->first('form') }}</div>@endif
<div class="card"><h3 style="margin-top:0">Ageing as at {{ $to }}</h3><table class="nodt"><tr><th>Not yet due</th><th class="n">1–30</th><th class="n">31–60</th><th class="n">61–90</th><th class="n">Over 90</th><th class="n">Credit not applied</th><th class="n">Total</th></tr>
<tr><td class="n">{{ $m($age['current']) }}</td><td class="n">{{ $m($age['d1_30']) }}</td><td class="n">{{ $m($age['d31_60']) }}</td><td class="n">{{ $m($age['d61_90']) }}</td><td class="n">{{ $m($age['d90_plus']) }}</td><td class="n">{{ $m($age['unapplied_credit']) }}</td><td class="n"><strong>{{ $m($age['total']) }}</strong></td></tr></table></div>
<form method="get" class="card"><div class="row" style="gap:12px;flex-wrap:wrap;align-items:end"><div><label>From</label><input type="date" name="from" value="{{ $from }}"></div><div><label>To</label><input type="date" name="to" value="{{ $to }}"></div><div><button class="btn">Statement</button> <a class="btn" href="{{ request()->fullUrlWithQuery(['csv' => 1]) }}">CSV</a></div></div></form>
<div class="card"><table><thead><tr><th>Date</th><th>Type</th><th>Reference</th><th>Note</th><th class="n">Amount</th><th class="n">Balance</th><th></th></tr></thead><tbody>
<tr><td>{{ $st['from'] }}</td><td colspan="4">Opening balance</td><td class="n">{{ $m($st['opening']) }}</td><td></td></tr>
@foreach($st['rows'] as $r)<tr><td>{{ $r['date'] }}</td><td>{{ $r['type'] }}</td><td>{{ $r['reference'] }}</td><td>{{ $r['reason'] }}</td><td class="n">{{ $m($r['amount']) }}</td><td class="n">{{ $m($r['balance']) }}</td>
<td>@if($can && $r['type'] !== 'reversal')<form method="post" action="{{ route('programs.account.reverse', $r['id']) }}" style="display:flex;gap:4px">@csrf<input type="text" name="reason" placeholder="Reason" required style="width:120px"><button class="btn">Reverse</button></form>@endif</td></tr>@endforeach</tbody></table></div>
@if($can && $a->status !== 'closed')
<div class="row" style="gap:12px;flex-wrap:wrap;align-items:flex-start">
<form method="post" action="{{ route('programs.account.payment', $a) }}" class="card" style="flex:1;min-width:280px">@csrf<h3 style="margin-top:0">Record a payment</h3>
<label>Amount</label><input type="text" name="amount" required><label>Paid into</label><select name="financial_account_id" required>@foreach($fin as $f)<option value="{{ $f->id }}">{{ $f->name }}</option>@endforeach</select>
<label>Reference</label><input type="text" name="reference" maxlength="80" required><p class="mt"><button class="btn primary">Record payment</button></p></form>
<form method="post" action="{{ route('programs.account.adjust', $a) }}" class="card" style="flex:1;min-width:280px">@csrf<h3 style="margin-top:0">Credit note or correction</h3>
<label>Type</label><select name="kind"><option value="credit">Credit note (lowers the balance)</option><option value="adjustment">Adjustment (+ or −)</option></select>
<label>Amount</label><input type="text" name="amount" required><label>Reason</label><input type="text" name="reason" maxlength="255" required><p class="mt"><button class="btn">Record</button></p></form></div>
@php($reqs = \App\Models\CreditLimitRequest::where('corporate_account_id', $a->id)->orderByDesc('id')->limit(10)->get())
@if($reqs->count())<div class="card"><h3 style="margin-top:0">Credit limit requests</h3>@include('programs._limit_rows', ['reqs' => $reqs, 'can' => $can, 'names' => \App\Models\User::whereIn('id', $reqs->pluck('requested_by')->merge($reqs->pluck('decided_by'))->filter())->pluck('name', 'id'), 'm' => $m])</div>@endif
<form method="post" action="{{ route('programs.account.save') }}" class="card" style="max-width:900px">@csrf<input type="hidden" name="id" value="{{ $a->id }}"><h3 style="margin-top:0">Terms</h3>
<div class="row" style="gap:12px;flex-wrap:wrap"><div style="width:150px"><label>Credit limit</label><input type="text" name="credit_limit" value="{{ $m($a->credit_limit_cents) }}"></div><div style="width:170px"><label>Temporary until (optional)</label><input type="date" name="valid_until" value=""></div><div style="width:150px"><label>Offline limit</label><input type="text" name="offline_limit" value="{{ $m($a->offline_limit_cents) }}"></div>
<div style="width:110px"><label>Terms (days)</label><input type="number" name="terms_days" value="{{ $a->terms_days }}"></div><div style="width:200px"><label>Billing reference</label><input type="text" name="billing_ref" value="{{ $a->billing_ref }}"></div><div style="width:220px"><label>Billing email</label><input type="email" name="billing_email" value="{{ $a->billing_email }}"></div>
<div style="flex:1;min-width:200px"><label>Reason (needed if the limit changes)</label><input type="text" name="reason" maxlength="255"></div></div><p class="mt"><button class="btn">Save terms</button></p></form>
<form method="post" action="{{ route('programs.account.status', $a) }}" class="card">@csrf<h3 style="margin-top:0">Status</h3><div class="row" style="gap:12px;flex-wrap:wrap;align-items:end">
<select name="status">@foreach($statuses as $k => $v)@if($k !== $a->status)<option value="{{ $k }}">{{ $v }}</option>@endif @endforeach</select><input type="text" name="reason" placeholder="Reason" required maxlength="255"><button class="btn">Change</button></div><p class="muted">Closing needs a zero balance and cannot be undone.</p></form>
@endif
<div class="card"><h3 style="margin-top:0">Who may charge</h3><table class="nodt"><tr><th>Name</th><th>Card</th><th class="n">Per charge limit</th><th></th></tr>
@foreach($people as $p)<tr><td>{{ $p->name }}</td><td>{{ $p->card_number }}</td><td class="n">{{ $p->per_txn_limit_cents !== null ? $m($p->per_txn_limit_cents) : '' }}</td><td>@if($can)<form method="post" action="{{ route('programs.person.remove', $p) }}">@csrf<button class="btn">Remove</button></form>@endif</td></tr>@endforeach</table>
@if($can && $a->status !== 'closed')<form method="post" action="{{ route('programs.person.add', $a) }}" class="row mt" style="gap:8px;flex-wrap:wrap;align-items:end">@csrf<div><label>Name</label><input type="text" name="name" required maxlength="100"></div><div><label>Card number</label><input type="text" name="card_number" maxlength="40"></div><div><label>Per charge limit</label><input type="text" name="per_txn_limit"></div><div><button class="btn">Add</button></div></form>@endif</div>
@endsection
