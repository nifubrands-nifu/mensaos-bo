@extends('layouts.app')
@section('title', 'Guest programme options')
@section('content')
<h1>Guest programme options</h1>
@if(session('ok'))<div class="card ok">{{ session('ok') }}</div>@endif
@if($errors->any())<div class="card err">{{ $errors->first() }}</div>@endif
<form method="post" action="{{ route('loyalty.options.save') }}" class="card" style="max-width:760px">@csrf
<h3 style="margin-top:0">Tills, SMS and sign-in</h3>
<label>Which guests each till keeps</label>
<select name="customer_sync_scope"><option value="all" @selected($s['scope']==='all')>All guests (best for chains where guests visit any store)</option><option value="visited" @selected($s['scope']==='visited')>Only guests who have been served at that store</option></select>
<div class="row" style="gap:12px;flex-wrap:wrap"><div><label>Alert when SMS credit falls to</label><input type="number" step="0.01" min="0" name="sms_low_balance_threshold" value="{{ $s['sms'] }}" placeholder="blank = no alert"></div>
<div style="flex:1"><label>Send the alert to</label><input type="email" name="sms_low_balance_email" value="{{ $s['sms_to'] }}" maxlength="160"></div></div>
<p><label><input type="checkbox" name="mfa_required" value="1" @checked($s['mfa'])> Owners and anyone who manages settings or users must use two-step sign-in (a code from an authenticator app)</label></p>
<button class="btn primary">Save</button></form>
<h2>Customer Experience app</h2>
<form method="post" action="{{ route('loyalty.options.experience') }}" class="card" style="max-width:760px">@csrf
<p class="sub" style="margin-top:0">@if(!config('backoffice.member.enabled'))<b>The app is switched off.</b> Set <code>BO_MEMBER_APP=true</code> in the Back Office settings file to turn it on. @endif Choose the sections members see. A section also needs its page to be set up (booking switched on, an ordering website, a feedback form).</p>
@foreach(\App\Services\CustomerExperience::FEATURES as $k => $label)<p style="margin:4px 0"><label><input type="checkbox" name="f_{{ $k }}" value="1" @checked(\App\Services\CustomerExperience::enabledFeatures()[$k])> {{ $label }}</label></p>@endforeach
<label style="margin-top:10px">Topics members can choose to hear about (one per line or comma separated)</label>
<textarea name="topics" rows="3" maxlength="600">{{ implode("\n", \App\Services\CustomerExperience::topics()) }}</textarea>
<label>Privacy notice shown in the app</label>
<textarea name="privacy_notice" rows="6" maxlength="6000">{{ \App\Services\CustomerExperience::privacyNotice() }}</textarea>
<p class="muted">Changing the wording asks every member to accept the new version (now version {{ \App\Services\CustomerExperience::privacyVersion() }}). Have it checked against your data protection duties.</p>
<button class="btn primary">Save</button></form>
<h2>Birthday lists</h2>
<p class="sub">Every few days the store manager is emailed the guests served at that store whose birthday falls in the coming days.</p>
@foreach($sites as $site)@php($b = $bd[$site->id] ?? null)
<form method="post" action="{{ route('loyalty.options.birthday', $site) }}" class="card" style="max-width:760px">@csrf
<h3 style="margin-top:0">{{ $site->name }}</h3>
<div class="row" style="gap:12px;flex-wrap:wrap;align-items:end"><div><label>Send every (days, 1 to 45)</label><input type="number" name="interval_days" min="1" max="45" value="{{ $b->interval_days ?? 7 }}"></div>
<div><label>Look ahead (days)</label><input type="number" name="days_ahead" min="1" max="45" value="{{ $b->days_ahead ?? 7 }}"></div>
<div style="flex:1"><label>Email to</label><input type="email" name="recipient" maxlength="160" value="{{ $b->recipient ?? '' }}"></div></div>
<p><label><input type="checkbox" name="enabled" value="1" @checked($b?->enabled)> Send these lists</label>@if($b?->next_on) <span class="muted">Next: {{ $b->next_on }}</span>@endif</p>
<button class="btn primary">Save</button> <button class="btn" name="test" value="1">Save and send a test</button></form>@endforeach
@endsection
