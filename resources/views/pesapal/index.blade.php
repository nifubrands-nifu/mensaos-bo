@extends('layouts.app')
@section('title', 'Card payments')
@section('content')
<h1>Card payments</h1>
<p class="muted">Buyers of online tickets can pay by card on Pesapal's own page, so card details never reach this system. M-Pesa for online tickets uses the <a href="{{ route('mpesa.index') }}">M-Pesa setup</a> (it also needs the Lipa na M-Pesa passkey there).</p>
<div class="card"><b>Status:</b> @if($ready)<span class="badge ok">Ready to take card payments</span>@elseif(! $s['enabled'])<span class="badge off">Switched off</span>@elseif(! $s['has_keys'])<span class="badge warn">Keys missing</span>@else<span class="badge warn">Register the notification address below</span>@endif</div>
@if($canManage)
<form method="post" action="{{ route('pesapal.save') }}" class="card">@csrf<h3 style="margin-top:0">Settings</h3>
<div class="row" style="gap:12px;flex-wrap:wrap;align-items:end">
<div><label>Environment</label><select name="environment"><option value="sandbox" {{ $s['environment'] === 'sandbox' ? 'selected' : '' }}>Sandbox (testing)</option><option value="live" {{ $s['environment'] === 'live' ? 'selected' : '' }}>Live</option></select></div>
<div><label>Consumer key {{ $s['has_keys'] ? '(saved)' : '' }}</label><input type="password" name="consumer_key" autocomplete="off" placeholder="{{ $s['has_keys'] ? 'leave empty to keep' : '' }}"></div>
<div><label>Consumer secret {{ $s['has_keys'] ? '(saved)' : '' }}</label><input type="password" name="consumer_secret" autocomplete="off" placeholder="{{ $s['has_keys'] ? 'leave empty to keep' : '' }}"></div>
<div><label><input type="checkbox" name="enabled" value="1" {{ $s['enabled'] ? 'checked' : '' }}> Accept card payments for online tickets</label></div>
<div><button class="btn primary">Save</button></div></div>
@error('consumer_key')<p class="err">{{ $message }}</p>@enderror</form>
<div class="card"><h3 style="margin-top:0">Notification address (IPN)</h3>
<p class="muted">Pesapal calls this address when a payment changes. It contains a secret: do not share it. Changing the keys or the environment needs a new registration.</p>
<p><code>{{ $ipn }}</code></p>
<p>@if($s['ipn_id'] && $s['ipn_url'] === $ipn)<span class="badge ok">Registered</span>@elseif($s['registered_note'])<span class="badge warn">{{ $s['registered_note'] }}</span>@else<span class="badge warn">Not registered yet</span>@endif</p>
<form method="post" action="{{ route('pesapal.register') }}">@csrf<button class="btn">Register with Pesapal</button></form></div>
@endif
@endsection
