@extends('layouts.app')
@section('title','Two-step sign-in')
@section('content')
<h1>Two-step sign-in</h1>
@if(session('ok'))<div class="card ok">{{ session('ok') }}</div>@endif
@if(session('err'))<div class="card err">{{ session('err') }}</div>@endif
@if($errors->any())<div class="card err">{{ $errors->first() }}</div>@endif
@if($on)
<div class="card" style="max-width:560px"><p>Two-step sign-in is <b>on</b> for your account. After your password you will be asked for a code from your authenticator app.</p>
@if($required)<p class="muted">Your role must keep this on.</p>@else
<form method="post" action="/account/mfa/off">@csrf<label>Your password</label><input type="password" name="password" required><p class="mt"><button class="btn">Turn off</button></p></form>@endif</div>
@else
<div class="card" style="max-width:560px"><p>1. In your authenticator app (Google Authenticator, Microsoft Authenticator, Authy), add an account by typing this key:</p>
<p><code style="font-size:1.1em;letter-spacing:.08em">{{ $secret }}</code></p><p class="muted">Account name: {{ Auth::user()->email ?: Auth::user()->username }}. Or open this link on the phone that has the app: <a href="{{ $uri }}">{{ $uri }}</a></p>
<p>2. Type the 6-digit code it shows:</p>
<form method="post" action="/account/mfa">@csrf<input name="code" inputmode="numeric" autocomplete="one-time-code" maxlength="12" required><p class="mt"><button class="btn primary">Turn on</button></p></form></div>
@endif
@endsection
