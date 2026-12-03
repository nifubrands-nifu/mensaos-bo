@extends('layouts.app')
@section('title','Sign in')
@section('content')
@php($bg = \App\Services\BrandingService::get('bo_bg'))
@if($bg)<style>body{background:linear-gradient(rgba(7,13,34,.35),rgba(7,13,34,.55)),url('{{ route('brand.bg') }}?v={{ substr($bg->sha1, 0, 10) }}') center/cover no-repeat fixed !important;min-height:100vh}.card.login-card{background:rgba(255,255,255,.96);box-shadow:0 18px 60px rgba(0,0,0,.45)}</style>@endif
<div class="card login-card" style="max-width:380px;margin:60px auto">@php($logo = \App\Services\BrandingService::get('bo'))
@if($logo)<p style="text-align:center"><img src="{{ $logo->dataUri() }}" alt="Back Office" style="max-width:220px;max-height:90px"></p>@else<p style="text-align:center"><img src="{{ asset('brand/logo-horizontal-light.png') }}" alt="MensaOS Back Office" style="max-width:240px"></p>@endif<p class="sub">Sign in with your back office account.</p>
<form method="post" action="/login">@csrf
<label>Email or username</label><input type="text" name="email" value="{{ old('email') }}" required autofocus autocomplete="username">
<label>Password</label><input type="password" name="password" required>
<label class="check"><input type="checkbox" name="remember" value="1"> Keep me signed in</label>
<p class="mt"><button class="btn primary">Sign in</button></p></form></div>
@endsection
