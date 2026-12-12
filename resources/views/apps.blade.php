@extends('layouts.app')
@section('title','Phone apps')
@section('content')
<h1>Phone apps</h1>
<p class="sub">Installable apps that run on a phone. Open the address on the phone, sign in, then use the browser menu, "Install app" (Android Chrome) or "Add to Home Screen" (iPhone Safari). They need this site to be served over HTTPS.</p>
@php $apps = [['Staff', 'staff', 'For every employee: your profile as HR holds it, schedule, leave requests, how you are doing and the leaderboard for your department.', 'Any employee whose Back Office login is linked to their staff record in HR (give the login the role staff). Sign in with that email and password.'], ['Stock count', 'stock', 'Count stock on the shelf, scan or type item codes, and submit the count. Works offline and sends later.', 'People named as responsible in Stock take plan (they need the stock adjustment permission). Counts can only be started in the planned shift.'], ['Owner', 'owner', 'Sales, money (cash, bills, expenses), costs (food cost, wastage, stock takes) and people, with charts, plus the approvals waiting for you and alerts.', 'Anyone who can view sales. Sign in with the Back Office email and password.'], ['Smart Control', 'control', 'Live operations: expected revenue, open and closed orders, tables, who is serving how many guests, reservations, deliveries and the events of the shift with dangerous operations flagged. The till sends its picture every few seconds.', 'Anyone who can view sales (events need the audit permission). Sign in with the Back Office email and password. Needs the tills connected.'], ['Member', 'member', 'For your customers: loyalty points, history and vouchers. Sign in with a code sent to the customer.', 'Customers, not staff. Share this address or print it on receipts.']]; @endphp
<div class="grid" style="display:grid;grid-template-columns:repeat(auto-fit,minmax(280px,1fr));gap:14px">
@foreach($apps as [$name, $slug, $what, $who])
@php $url = url('/app/'.$slug).'/'; @endphp
<div class="card"><h3 style="margin-top:0">{{ $name }}</h3><p>{{ $what }}</p><p class="muted">{{ $who }}</p>
<p><input type="text" readonly value="{{ $url }}" onclick="this.select()" style="width:100%"></p>
<p><a class="btn primary" href="{{ $url }}" target="_blank" rel="noopener">Open</a> <button type="button" class="btn" onclick="navigator.clipboard&&navigator.clipboard.writeText('{{ $url }}');this.textContent='Copied'">Copy address</button></p></div>
@endforeach
<div class="card"><h3 style="margin-top:0">Waiter app</h3><p>Take orders from a phone or a tablet: tables, items, sending to the kitchen. It runs on the main till's own network, not here.</p><p class="muted">Open <b>Tools &gt; Connected devices</b> on the main till, press <b>Connect a device</b> and choose <b>Waiter phone</b> (or <b>Waiter station</b>). The till shows a one-time code and the address to open on the phone (the main till's address followed by <code>/pair</code>); after pairing, the phone opens the waiter app at the main till's address followed by <code>/waiter/</code>. Waiter terminals are counted by your licence.</p></div>
</div>
@if($required)
<h2 style="margin-top:28px">Devices</h2>
<p class="sub">Each phone must be set up before it can use the Employee, Stock, Owner or Smart Control app. Add the device here, then open the app's address on the phone and type the code it shows you once. Your plan limits how many devices each app may have; removing a device frees its place and signs it out.</p>
@if(session('device_code'))@php $c = session('device_code'); @endphp
<div class="card" style="border-left:4px solid var(--pink,#e0457b)"><b>Setup code for {{ $c['name'] }} ({{ $labels[$c['app']] }})</b><div style="font-size:28px;letter-spacing:.2em;font-weight:800;margin:8px 0">{{ $c['code'] }}</div><span class="muted">Shown once. It works once and expires in {{ $c['hours'] }} hours. Open {{ url('/app/'.$c['app']).'/' }} on the phone and enter it.</span></div>
@endif
@if(session('ok'))<div class="flash ok">{{ session('ok') }}</div>@endif
@if($errors->has('device'))<div class="flash bad">{{ $errors->first('device') }}</div>@endif
@foreach($labels as $slug => $label)
<div class="card"><h3 style="margin-top:0">{{ $label }} <small class="muted">{{ $usage[$slug]['used'] }} @if($usage[$slug]['limit'] !== null)of {{ $usage[$slug]['limit'] }} @endif in use</small></h3>
@php $rows = $devices[$slug] ?? collect(); @endphp
@if($rows->isEmpty())<p class="muted">No devices set up yet.</p>@else
<table class="table"><tr><th>Device</th><th>Status</th><th>Last seen</th><th></th></tr>
@foreach($rows as $d)<tr><td>{{ $d->name }}</td><td>{{ $d->registered_at ? 'Set up' : 'Waiting for its code (expires '.$d->code_expires_at?->diffForHumans().')' }}</td><td>{{ $d->last_seen_at ? $d->last_seen_at->diffForHumans() : '—' }}</td>
<td>@if($manage)<form method="post" action="{{ route('apps.devices.destroy', $d) }}" onsubmit="return confirm('Remove this device? It is signed out straight away.')">@csrf @method('DELETE')<button class="btn">Remove</button></form>@endif</td></tr>@endforeach</table>
@endif
@if($manage)<form method="post" action="{{ route('apps.devices.store') }}" style="display:flex;gap:8px;flex-wrap:wrap;margin-top:8px">@csrf<input type="hidden" name="app" value="{{ $slug }}"><input name="name" placeholder="Device name, for example Chef Joseph's phone" maxlength="80" style="flex:1;min-width:200px"><button class="btn primary">Add device</button></form>@endif
</div>
@endforeach
@endif
@endsection
