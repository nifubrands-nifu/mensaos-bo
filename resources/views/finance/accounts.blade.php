@extends('layouts.app')
@section('title', 'Accounts & balances')
@section('content')
@php($m = fn($c) => number_format($c/100, 2))
<h1>Accounts &amp; balances</h1>
@php($lastPost = \App\Models\Setting::get('gl_last_auto_post'))
@php($notPlaced = app(\App\Services\CashHandlingService::class)->outstanding(auth()->user(), 20))
<p class="sub" style="margin-top:-6px">Books: @if($lastPost)posted automatically, last at {{ \Illuminate\Support\Carbon::parse($lastPost)->diffForHumans() }}@else not yet posted automatically (the scheduler must be running, or use Accounting &gt; Post to books)@endif.</p>
@if(count($notPlaced))<div class="flash bad"><b>{{ count($notPlaced) }} accepted shift(s) have cash not yet put in a safe or banked</b>: @foreach($notPlaced as $n)<a href="{{ route('till.shift', $n['shift']->id) }}">#{{ $n['shift']->pos_shift_id }} {{ $n['shift']->cashier }} ({{ number_format($n['left'] / 100, 2) }})</a>@if(! $loop->last), @endif @endforeach</div>@endif
@php($pos = $rows->filter(fn ($x) => $x['balance'] > 0)->sortByDesc('balance')->take(10))
@if($pos->isNotEmpty())<div class="chart-row">@include('partials.chart', ['title' => 'Balances by account', 'type' => 'hbar', 'labels' => $pos->map(fn ($x) => $x['a']->name)->values()->all(), 'values' => $pos->map(fn ($x) => $x['balance'] / 100)->values()->all(), 'fmt' => 'money'])</div>@endif
<p class="sub">Cash, bank and petty-cash accounts. A balance is the sum of its entries; mistakes are reversed, never edited. An account never goes below zero.</p>
@if($can)
<form method="post" action="{{ route('finance.accounts.save') }}" class="card" style="max-width:860px">@csrf
@if($edit)<input type="hidden" name="id" value="{{ $edit->id }}">@endif
<h3 style="margin-top:0">{{ $edit ? 'Edit '.$edit->name : 'New account' }}</h3>
<div class="row" style="gap:12px;flex-wrap:wrap">
<div style="flex:2;min-width:200px"><label>Name</label><input type="text" name="name" value="{{ old('name', $edit->name ?? '') }}" required></div>
<div style="width:150px"><label>Kind</label><select name="kind">@foreach($kinds as $k => $v)<option value="{{ $k }}" {{ old('kind', $edit->kind ?? 'bank') === $k ? 'selected' : '' }}>{{ $v }}</option>@endforeach</select></div>
<div style="width:110px"><label>Currency</label><input type="text" name="currency" maxlength="3" value="{{ old('currency', $edit->currency ?? '') }}" required></div>
<div style="flex:1;min-width:180px"><label>Site</label><select name="site_id"><option value="">Head office</option>@foreach($sites as $s)<option value="{{ $s->id }}" {{ (int) old('site_id', $edit->site_id ?? 0) === $s->id ? 'selected' : '' }}>{{ $s->name }}</option>@endforeach</select></div>
@unless($edit)<div style="width:170px"><label>Opening balance</label><input type="number" step="0.01" min="0" name="opening" value="{{ old('opening') }}"></div>@endunless</div>
<div class="row" style="gap:12px;flex-wrap:wrap">
<div style="width:200px"><label>Float (top-up level)</label><input type="number" step="0.01" min="0" name="float" value="{{ old('float', isset($edit) ? $edit->float_cents / 100 : '') }}" title="For petty cash, a till or a safe: the amount it is topped back up to"></div>
<div style="flex:1;min-width:200px"><label>Held by (custodian)</label><select name="custodian_id"><option value="">Nobody in particular</option>@foreach($users as $u)<option value="{{ $u->id }}" {{ (int) old('custodian_id', $edit->custodian_id ?? 0) === $u->id ? 'selected' : '' }}>{{ $u->name }}</option>@endforeach</select></div>
<div style="flex:2;min-width:220px"><label>Notes (where it is kept, wallet number …)</label><input type="text" name="notes" maxlength="255" value="{{ old('notes', $edit->notes ?? '') }}"></div></div>
<label><input type="checkbox" name="is_active" value="1" {{ old('is_active', $edit->is_active ?? true) ? 'checked' : '' }}> Active</label>
<p class="mt"><button class="btn primary">Save account</button> @if($edit)<a class="btn" href="{{ route('finance.accounts') }}">Cancel</a>@endif</p></form>
@endif
<div class="card"><table><thead><tr><th>Account</th><th>Kind</th><th>Site</th><th>Currency</th><th class="n">Balance</th><th></th></tr></thead><tbody>
@foreach($rows as $r)<tr><td><a href="{{ route('finance.account', $r['a']) }}">{{ $r['a']->name }}</a> @unless($r['a']->is_active)<span class="badge off">Off</span>@endunless</td><td>{{ $kinds[$r['a']->kind] ?? '' }}</td><td>{{ $r['a']->site_id ? ($siteNames[$r['a']->site_id] ?? '') : 'Head office' }}</td><td>{{ $r['a']->currency }}</td><td class="n">{{ $m($r['balance']) }}</td><td>@if($can)<a href="{{ route('finance.accounts', ['edit' => $r['a']->id]) }}">Edit</a>@endif</td></tr>@endforeach</tbody></table>
@if($rows->isEmpty())<p class="muted">No accounts yet.</p>@endif</div>
<div class="card"><h3 style="margin-top:0">What we owe suppliers</h3><p class="muted">Approved supplier invoices not yet paid. Amounts are in each invoice's own site currency.</p>
<table class="nodt"><tr><th>Supplier</th><th class="n">Open invoices</th><th class="n">Owed</th><th class="n">Overdue</th><th class="n">Paid to date</th></tr>
@foreach($balances as $b)<tr><td>{{ $b['supplier'] }}</td><td class="n">{{ $b['open_invoices'] }}</td><td class="n">{{ $m($b['owed_cents']) }}</td><td class="n">{{ $m($b['overdue_cents']) }}</td><td class="n">{{ $m($b['paid_cents']) }}</td></tr>@endforeach</table>
@if(! $balances)<p class="muted">Nothing owed or paid yet.</p>@endif</div>
@endsection
