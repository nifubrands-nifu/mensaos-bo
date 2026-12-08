@extends('layouts.app')
@section('title', 'Websites & QR codes')
@section('content')
<h1>Online ordering</h1>
<p class="sub">A website for each outlet. It works in one of three modes: a <b>QR menu</b> guests browse on their phone, a <b>delivery / collection</b> site, or <b>dine-in ordering</b> from a QR code on each table. Orders reach the tills within seconds.</p>
<div style="display:flex;gap:6px;flex-wrap:wrap;margin-bottom:14px"><a class="btn sm primary" href="{{ route('online.index') }}">Websites</a><a class="btn sm" href="{{ route('online.menus') }}">Web menus</a><a class="btn sm" href="{{ route('online.orders') }}">Online orders @if($open)<span class="badge">{{ $open }}</span>@endif</a><a class="btn sm" href="{{ route('online.zones') }}">Delivery zones</a><a class="btn sm" href="{{ route('online.stock') }}">Sold out</a>@if($canEdit)<a class="btn sm" href="{{ route('online.create') }}">+ Add website</a>@endif</div>
@if(session('ok'))<p class="ok">{{ session('ok') }}</p>@endif
<div class="card">
@if($websites->isEmpty())<p class="muted">No website yet. Add one: choose the outlet, the mode and the menu, and it is live at once.</p>
@else<table class="nodt"><tr><th>Website</th><th>Mode</th><th>Outlet</th><th>Menu</th><th></th></tr>
@foreach($websites as $w)<tr><td><b>{{ $w->name }}</b> @unless($w->is_active)<span class="badge off">Off</span>@endunless<br><a href="{{ $w->url() }}" target="_blank" rel="noopener" class="muted">{{ $w->url() }}</a></td><td>{{ \App\Models\Website::MODES[$w->mode] }}</td><td>{{ $w->site->name }}</td><td>{{ $w->menu?->name ?? 'Everything the outlet sells' }}</td>
<td><a class="btn sm" href="{{ route('online.qr', $w) }}">QR codes</a> <a class="btn sm" href="{{ route('online.edit', $w) }}">Edit</a></td></tr>@endforeach</table>@endif
</div>
@endsection
