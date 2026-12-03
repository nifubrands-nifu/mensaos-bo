@extends('layouts.app')
@section('title', 'M-Pesa')
@section('content')
<h1>M-Pesa</h1>
<p class="sub">Every M-Pesa payment that reached this business: the ones a till asked for (STK push) and the ones guests paid to the paybill or till number themselves (C2B). A C2B payment waits here until a till matches it to a bill.</p>
@if(session('ok'))<div class="card ok">{{ session('ok') }}</div>@endif
@if(session('warn'))<div class="card warn">{{ session('warn') }}</div>@endif
@if($errors->any())<div class="card err">{{ $errors->first() }}</div>@endif
<div class="card"><div class="row" style="gap:28px;flex-wrap:wrap">
<div><div class="muted">Received</div><strong style="font-size:22px">{{ number_format($totals['in'] / 100, 2) }}</strong><div class="muted">{{ $totals['count'] }} payment(s)</div></div>
<div><div class="muted">Paid in, not yet matched to a bill</div><strong style="font-size:22px">{{ number_format($totals['unclaimed'] / 100, 2) }}</strong><div class="muted">{{ $totals['unclaimed_count'] }} C2B payment(s)</div></div>
<div><div class="muted">Failed or cancelled</div><strong style="font-size:22px">{{ $totals['failed'] }}</strong></div></div></div>
<form method="get" class="card"><div class="row" style="gap:12px;flex-wrap:wrap;align-items:end">
<div><label>Kind</label><select name="kind"><option value="">All</option><option value="stk" {{ request('kind') === 'stk' ? 'selected' : '' }}>STK push</option><option value="c2b" {{ request('kind') === 'c2b' ? 'selected' : '' }}>C2B (guest paid)</option></select></div>
<div><label>Status</label><select name="status"><option value="">All</option>@foreach(['received' => 'Received, not matched', 'claimed' => 'Matched to a bill', 'failed' => 'Failed'] as $k => $v)<option value="{{ $k }}" {{ request('status') === $k ? 'selected' : '' }}>{{ $v }}</option>@endforeach</select></div>
<div><label>From</label><input type="date" name="from" value="{{ request('from') }}"></div><div><label>To</label><input type="date" name="to" value="{{ request('to') }}"></div>
<div><label>Code, account or bill</label><input type="text" name="q" value="{{ request('q') }}" style="width:170px"></div>
<div><button class="btn">Filter</button> <a class="btn" href="{{ route('mpesa.export', request()->query()) }}">Export CSV</a></div></div></form>
<div class="card"><table><thead><tr><th>Time (UTC)</th><th>Kind</th><th>Receipt</th><th class="n">Amount</th><th>Account</th><th>Phone</th><th>Status</th><th>Site</th><th>Bill</th></tr></thead><tbody>
@forelse($rows as $t)<tr><td>{{ $t->trans_time?->format('Y-m-d H:i') }}</td><td>{{ strtoupper($t->kind) }}</td><td>{{ $t->trans_id ?? '—' }}</td><td class="n">{{ number_format($t->amount_cents / 100, 2) }}</td><td>{{ $t->bill_ref }}</td><td>{{ $t->phone_masked }}</td>
<td><span class="badge {{ ['received' => 'warn', 'claimed' => 'ok', 'failed' => 'off'][$t->status] }}">{{ ['received' => 'Not matched', 'claimed' => 'Matched', 'failed' => 'Failed'][$t->status] }}</span>@if($t->failure)<div class="muted">{{ $t->failure }}</div>@endif</td><td>{{ $t->site?->code }}</td><td>{{ $t->order_ref }}</td></tr>
@empty<tr><td colspan="9" class="muted">Nothing yet.</td></tr>@endforelse</tbody></table></div>
@if($canManage)
<form method="post" action="{{ route('mpesa.save') }}" class="card">@csrf<h3 style="margin-top:0">Settings</h3>
<div class="row" style="gap:12px;flex-wrap:wrap;align-items:end">
<div><label>Environment</label><select name="environment"><option value="sandbox" {{ $settings['environment'] === 'sandbox' ? 'selected' : '' }}>Sandbox (testing)</option><option value="live" {{ $settings['environment'] === 'live' ? 'selected' : '' }}>Live</option></select></div>
<div><label>Paybill or till number</label><input type="text" name="shortcode" value="{{ old('shortcode', $settings['shortcode']) }}" inputmode="numeric" style="width:140px"></div>
<div><label>Consumer key {{ $settings['has_keys'] ? '(saved)' : '' }}</label><input type="password" name="consumer_key" autocomplete="off" placeholder="{{ $settings['has_keys'] ? 'leave empty to keep' : '' }}"></div>
<div><label>Consumer secret {{ $settings['has_keys'] ? '(saved)' : '' }}</label><input type="password" name="consumer_secret" autocomplete="off" placeholder="{{ $settings['has_keys'] ? 'leave empty to keep' : '' }}"></div>
<div><label>Lipa na M-Pesa passkey {{ $settings['has_passkey'] ? '(saved)' : '' }}</label><input type="password" name="passkey" autocomplete="off" placeholder="{{ $settings['has_passkey'] ? 'leave empty to keep' : 'needed for online ticket payments' }}"></div>
<div><label><input type="checkbox" name="enabled" value="1" {{ $settings['enabled'] ? 'checked' : '' }}> Accept C2B payments</label></div>
<div><label><input type="checkbox" name="qr_enabled" value="1" {{ $settings['qr_enabled'] ? 'checked' : '' }}> Show an M-Pesa QR on the till</label></div>
<div><label>QR merchant name (shown to the guest, max 26)</label><input type="text" name="merchant_name" maxlength="26" value="{{ old('merchant_name', $settings['merchant_name']) }}"></div>
<div><label>QR pays a</label><select name="qr_type"><option value="BG" {{ $settings['qr_type'] === 'BG' ? 'selected' : '' }}>Till number (buy goods)</option><option value="PB" {{ $settings['qr_type'] === 'PB' ? 'selected' : '' }}>Paybill</option></select></div>
<div><button class="btn primary">Save</button></div></div></form>
<div class="card"><h3 style="margin-top:0">Addresses for Safaricom</h3>
<p class="muted">The tills fetch the STK address by themselves. The C2B addresses are registered with Safaricom once (button below, or on the Safaricom portal). They contain a secret: do not share them.</p>
<table><tr><td>STK results</td><td><code>{{ $urls['stk'] }}</code></td></tr><tr><td>C2B confirmation</td><td><code>{{ $urls['c2b_confirmation'] }}</code></td></tr><tr><td>C2B validation</td><td><code>{{ $urls['c2b_validation'] }}</code></td></tr></table>
<p>@if($settings['registered_at'])<span class="badge ok">Registered {{ \Illuminate\Support\Carbon::parse($settings['registered_at'])->diffForHumans() }}</span>@elseif($settings['registered_note'])<span class="badge warn">{{ $settings['registered_note'] }}</span>@else<span class="badge off">Not registered</span>@endif</p>
<form method="post" action="{{ route('mpesa.register') }}" style="display:inline">@csrf<button class="btn">Register C2B addresses with Safaricom</button></form>
<form method="post" action="{{ route('mpesa.rotate') }}" style="display:inline" onsubmit="return confirm('Make a new secret? The old addresses stop working until you register again.')">@csrf<button class="btn">Make a new secret</button></form></div>
@endif
@endsection
