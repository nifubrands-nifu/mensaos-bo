@extends('layouts.app')
@section('title', 'Exchange rates')
@section('content')
<h1>Exchange rates</h1>
<p class="sub">1 <em>from</em> currency = the rate in the <em>to</em> currency. A rate is entered, approved by someone else, and then holds until a newer one starts or it ends. Each sale keeps the rate that held when it closed, so a new rate never changes an old sale.
Reporting currency: <strong>{{ $reporting ?? 'not set' }}</strong> · times are in {{ $tz }}. <a href="{{ route('fx.currencies') }}">Currencies and rules</a> · <a href="{{ route('fx.report') }}">Sales in the reporting currency</a></p>
@if(session('ok'))<div class="card ok">{{ session('ok') }}</div>@endif
@if($errors->has('form'))<div class="card err">{{ $errors->first('form') }}</div>@endif
@if(! $reporting)<div class="card warn">No reporting currency is chosen yet, so sales are not being converted. An approver sets it under Currencies.</div>@endif
@if($can)
<form method="post" action="{{ route('fx.propose') }}" class="card">@csrf<h3 style="margin-top:0">Enter a rate</h3>
<div class="row" style="gap:12px;flex-wrap:wrap;align-items:end">
<div><label>From</label><select name="base" required>@foreach($currencies as $c)<option value="{{ $c->code }}" {{ old('base') === $c->code ? 'selected' : '' }}>{{ $c->code }}</option>@endforeach</select></div>
<div><label>To</label><select name="quote" required>@foreach($currencies as $c)<option value="{{ $c->code }}" {{ old('quote') === $c->code ? 'selected' : '' }}>{{ $c->code }}</option>@endforeach</select></div>
<div><label>Rate</label><input type="text" name="rate" inputmode="decimal" required value="{{ old('rate') }}" style="width:130px"></div>
<div><label>Kind</label><select name="kind">@foreach($kinds as $k => $v)<option value="{{ $k }}" {{ old('kind') === $k ? 'selected' : '' }}>{{ $v }}</option>@endforeach</select></div>
<div><label>Starts</label><input type="datetime-local" name="effective_at" required value="{{ old('effective_at', now($tz)->format('Y-m-d\TH:i')) }}"></div>
<div><label>Ends (optional)</label><input type="datetime-local" name="expires_at" value="{{ old('expires_at') }}"></div>
<div style="min-width:220px"><label>Note</label><input type="text" name="note" maxlength="255" value="{{ old('note') }}"></div>
<div><button class="btn primary">Enter</button> <a class="btn" href="{{ route('fx.import.form') }}">Import CSV</a></div></div></form>
@endif
<form method="get" class="card"><div class="row" style="gap:12px;flex-wrap:wrap;align-items:end">
<div><label>Status</label><select name="status"><option value="">All</option>@foreach($statuses as $k => $v)<option value="{{ $k }}" {{ request('status') === $k ? 'selected' : '' }}>{{ $v }}</option>@endforeach</select></div>
<div><label>From</label><input type="text" name="base" maxlength="3" style="width:70px" value="{{ request('base') }}"></div><div><label>To</label><input type="text" name="quote" maxlength="3" style="width:70px" value="{{ request('quote') }}"></div>
<div><button class="btn">Filter</button> <a class="btn" href="{{ route('fx.export', request()->only('base', 'quote')) }}">Export CSV</a></div></div></form>
<div class="card"><table><thead><tr><th>Pair</th><th class="n">Rate</th><th>Kind</th><th>Starts ({{ $tz }})</th><th>Ends</th><th>Status</th><th>Entered by</th><th>Approved by</th><th></th></tr></thead><tbody>
@foreach($rows as $r)<tr><td>{{ $r->base }} → {{ $r->quote }}</td><td class="n">{{ $r->text() }}</td><td>{{ $kinds[$r->kind] ?? $r->kind }}</td><td>{{ $r->effective_at->copy()->setTimezone($tz)->format('Y-m-d H:i') }}</td><td>{{ $r->expires_at?->copy()->setTimezone($tz)->format('Y-m-d H:i') }}</td>
<td><span class="badge {{ $r->status === 'approved' ? 'ok' : ($r->status === 'pending' ? 'warn' : 'off') }}">{{ $statuses[$r->status] }}</span>@if($r->note)<div class="muted">{{ $r->note }}</div>@endif @if($r->decision_note)<div class="muted">{{ $r->decision_note }}</div>@endif</td>
<td>{{ $users[$r->created_by] ?? '' }}</td><td>{{ $users[$r->approved_by] ?? '' }}</td>
<td>@if($r->status === 'pending')
 @if($canApprove)<form method="post" action="{{ route('fx.act', [$r, 'approve']) }}" style="display:inline">@csrf<button class="btn primary">Approve</button></form>
 <form method="post" action="{{ route('fx.act', [$r, 'reject']) }}" style="display:inline">@csrf<input type="text" name="note" placeholder="Why" required style="width:120px"><button class="btn">Reject</button></form>@endif
 @if($can)<form method="post" action="{{ route('fx.withdraw', $r) }}" style="display:inline">@csrf<button class="btn">Withdraw</button></form>@endif
@elseif($r->status === 'approved' && $canApprove)
 <form method="post" action="{{ route('fx.expire', $r) }}" style="display:inline">@csrf<input type="datetime-local" name="expires_at" required><input type="text" name="reason" placeholder="Why" required style="width:120px"><button class="btn">End</button></form>
@endif</td></tr>@endforeach</tbody></table>
@if($rows->isEmpty())<p class="muted">No rates yet.</p>@endif</div>
@endsection
