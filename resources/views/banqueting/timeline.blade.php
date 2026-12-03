@extends('layouts.app')
@section('title', 'Reservation timeline')
@section('content')
@include('banqueting._desk_nav')
@php($d = \Illuminate\Support\Carbon::createFromFormat('!Y-m-d', $date))
<div class="toolbar"><div><h1>Timeline</h1><p class="sub" style="margin:0">Each venue across the day: table bookings and banquets, by the site's own clock.</p></div>
@if($site)<div class="pills"><span style="color:var(--muted)"><b style="color:var(--ink)">{{ $t['count'] }}</b> bookings · <b style="color:var(--ink)">{{ $t['covers'] }}</b> covers</span>@if($can)<a class="btn primary" href="{{ route('bq.reservations') }}">+ New entry</a>@endif</div>@endif</div>
@if(! $site)<div class="card"><p class="muted" style="margin:0">No site available to you.</p></div>@else
<form method="get" class="toolbar" id="tlf"><div class="pills"><a class="pill" href="{{ route('bq.timeline', ['site_id' => $site->id, 'date' => $d->copy()->subDay()->toDateString()]) }}">‹</a>
<input type="date" name="date" value="{{ $date }}" onchange="this.form.submit()"><a class="pill" href="{{ route('bq.timeline', ['site_id' => $site->id, 'date' => $d->copy()->addDay()->toDateString()]) }}">›</a>
<a class="pill" href="{{ route('bq.timeline', ['site_id' => $site->id]) }}">Today</a></div>
<select name="site_id" onchange="this.form.submit()">@foreach($sites as $s)<option value="{{ $s->id }}" {{ $s->id === $site->id ? 'selected' : '' }}>{{ $s->code }} · {{ $s->name }}</option>@endforeach</select></form>
@php($span = $t['endHour'] - $t['startHour'])
@php($nowPct = $date === now($t['tz'])->format('Y-m-d') ? (now($t['tz'])->hour * 60 + now($t['tz'])->minute - $t['startHour'] * 60) / ($span * 60) * 100 : null)
<div class="tl"><div class="hd"><div style="padding:8px 14px">VENUES</div><div class="hrs" style="grid-template-columns:repeat({{ $span }},1fr);display:grid">@for($h = $t['startHour']; $h < $t['endHour']; $h++)<span>{{ sprintf('%02d:00', $h) }}</span>@endfor</div></div>
@forelse($t['rows'] as $row)<div class="rw"><div class="name">{{ $row['venue']?->name ?? 'No venue' }}@if($row['venue'])<small>{{ $row['venue']->seated_capacity }} seats</small>@endif</div>
<div class="lane" style="background-size:{{ 100 / $span }}% 100%">@if($nowPct !== null && $nowPct >= 0 && $nowPct <= 100)<span class="now" style="left:{{ round($nowPct, 2) }}%"></span>@endif
@foreach($row['items'] as $i)<a class="bar2 {{ $i['kind'] === 'event' ? ($i['status'] === 'quoted' ? 'quoted' : 'event') : $i['status'] }}" style="left:{{ $i['left'] }}%;width:{{ $i['width'] }}%" title="{{ $i['title'] }}" href="{{ $i['kind'] === 'event' ? route('bq.event', $i['id']) : route('bq.reservation', $i['id']) }}">{{ $i['label'] }}</a>@endforeach</div></div>
@empty<div style="padding:18px" class="muted">No venues are set up for this site yet. Add them under Setup.</div>@endforelse</div>
<div class="legend"><span><i style="background:#0e5266"></i>Confirmed</span><span><i style="background:#14a9c4"></i>Requested</span><span><i style="background:#157a55"></i>Seated</span><span><i style="background:#94a3b8"></i>Completed</span><span><i style="background:#b3342a"></i>No-show</span><span><i style="background:#7a4cc2"></i>Banquet</span></div>
@endif
@endsection
