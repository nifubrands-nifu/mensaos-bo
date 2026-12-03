@extends('layouts.app')
@section('title','Phone apps')
@section('content')
<h1>Phone apps</h1>
<p class="sub">Installable apps that run on a phone. Open the address on the phone, sign in, then use the browser menu, "Install app" (Android Chrome) or "Add to Home Screen" (iPhone Safari). They need this site to be served over HTTPS.</p>
@php $apps = [['Staff', 'staff', 'For every employee: your profile as HR holds it, schedule, leave requests, how you are doing and the leaderboard for your department.', 'Any employee whose Back Office login is linked to their staff record in HR (give the login the role staff). Sign in with that email and password.'], ['Stock count', 'stock', 'Count stock on the shelf, scan or type item codes, and submit the count. Works offline and sends later.', 'People named as responsible in Stock take plan (they need the stock adjustment permission). Counts can only be started in the planned shift.'], ['Owner', 'owner', 'Sales, money (cash, bills, expenses), costs (food cost, wastage, stock takes) and people, with charts, plus the approvals waiting for you and alerts.', 'Anyone who can view sales. Sign in with the Back Office email and password.'], ['Member', 'member', 'For your customers: loyalty points, history and vouchers. Sign in with a code sent to the customer.', 'Customers, not staff. Share this address or print it on receipts.']]; @endphp
<div class="grid" style="display:grid;grid-template-columns:repeat(auto-fit,minmax(280px,1fr));gap:14px">
@foreach($apps as [$name, $slug, $what, $who])
@php $url = url('/app/'.$slug).'/'; @endphp
<div class="card"><h3 style="margin-top:0">{{ $name }}</h3><p>{{ $what }}</p><p class="muted">{{ $who }}</p>
<p><input type="text" readonly value="{{ $url }}" onclick="this.select()" style="width:100%"></p>
<p><a class="btn primary" href="{{ $url }}" target="_blank" rel="noopener">Open</a> <button type="button" class="btn" onclick="navigator.clipboard&&navigator.clipboard.writeText('{{ $url }}');this.textContent='Copied'">Copy address</button></p></div>
@endforeach
</div>
@endsection
