@extends('layouts.app')
@section('title','Two-step sign-in')
@section('content')
<div class="card login-card" style="max-width:380px;margin:60px auto"><h2 style="margin-top:0">Enter your code</h2>
<p class="sub">Open your authenticator app and type the 6-digit code for MensaOS Back Office.</p>
@if($errors->any())<div class="card err">{{ $errors->first() }}</div>@endif
<form method="post" action="/login/mfa">@csrf
<input name="code" inputmode="numeric" autocomplete="one-time-code" maxlength="12" required autofocus>
<p class="mt"><button class="btn primary">Continue</button></p></form></div>
@endsection
