@extends('layouts.app')
@section('title', 'Delivery zones')
@section('content')
<h1>Delivery zones</h1>
<p class="sub">Where each outlet delivers. A website decides a delivery point is inside a zone by a <b>radius</b> around the outlet, an <b>area drawn on a map</b>, or the <b>district</b> name. Fees and minimums are set on each zone under <a href="{{ route('config.index', 'delivery_zone') }}">Delivery zones &amp; fees</a>.</p>
<div style="display:flex;gap:6px;flex-wrap:wrap;margin-bottom:14px"><a class="btn sm" href="{{ route('online.index') }}">Websites</a><a class="btn sm primary" href="{{ route('online.zones') }}">Zones on a map</a><a class="btn sm" href="{{ route('config.index', 'delivery_zone') }}">Zones &amp; fees</a><a class="btn sm" href="{{ route('sites.index') }}">Outlet coordinates</a></div>
@if(session('ok'))<p class="ok">{{ session('ok') }}</p>@endif
@php($missing = $sites->filter(fn ($s) => $s->latitude === null))
@if($missing->isNotEmpty())<p class="notice" style="color:#b45309">Radius zones are measured from the outlet, which needs its latitude and longitude: {{ $missing->pluck('name')->join(', ') }} {{ $missing->count() > 1 ? 'have' : 'has' }} none yet (<a href="{{ route('sites.index') }}">Sites</a>).</p>@endif
<div class="card">@if($zones->isEmpty())<p class="muted">No delivery zones yet. <a href="{{ route('config.index', 'delivery_zone') }}">Add one</a>, then set its shape here.</p>@else<table class="nodt"><tr><th>Zone</th><th>Shape</th><th>Fee</th><th></th></tr>
@foreach($zones as $z)@php($d = $z->data ?? [])<tr><td><b>{{ $z->name }}</b> <span class="muted">{{ $d['areas'] ?? '' }}</span></td><td>{{ ['district' => 'District name', 'radius' => 'Radius '.number_format(($d['radius_m'] ?? 0)).' m', 'polygon' => 'Drawn area'][$d['shape'] ?? 'district'] }}</td>
<td>{{ ! empty($d['fee_tiers']) ? 'By order amount' : number_format((float) ($d['fee'] ?? 0), 2) }}</td><td><a class="btn sm" href="{{ route('online.zone', $z->id) }}">{{ $canEdit ? 'Set on map' : 'View map' }}</a></td></tr>@endforeach</table>@endif</div>
@endsection
