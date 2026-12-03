@extends('layouts.app')
@section('title', 'Reservations')
@section('content')
@php($keep = request()->only('site_id', 'q'))
@php($st = ['requested' => 'info', 'confirmed' => 'ok', 'seated' => 'ok', 'completed' => 'mute', 'cancelled' => 'bad', 'no_show' => 'bad'])
@include('banqueting._desk_nav')
<div class="toolbar"><div><h1>Reservations</h1><p class="sub" style="margin:0">Manage all your bookings. A party above the group size waits for approval; a full venue cannot be booked.</p></div>
<div class="pills"><a class="btn" href="{{ request()->fullUrlWithQuery(['csv' => 1]) }}">CSV</a>@if($can)<button type="button" class="btn primary" onclick="document.getElementById('drawer').classList.add('open')">+ New entry</button>@endif</div></div>
@if(session('ok'))<div class="flash ok">{{ session('ok') }}</div>@endif
@if($errors->has('form'))<div class="flash bad">{{ $errors->first('form') }}</div>@endif
<div class="kpis">
<div class="kpi"><div><small>Today's reservations</small><b>{{ $today['today'] }}</b></div><i>▦</i></div>
<div class="kpi"><div><small>Expected covers</small><b>{{ $today['lunch'] + $today['dinner'] }}</b><small>Lunch {{ $today['lunch'] }} · Dinner {{ $today['dinner'] }}</small></div><i>☺</i></div>
<a class="kpi warn" href="{{ route('bq.reservations', ['status' => 'requested'] + $keep) }}"><div><small>Waiting for approval</small><b>{{ $today['requests'] }}</b></div><i>◔</i></a>
<div class="kpi ok"><div><small>Seated now</small><b>{{ $today['seated'] }}</b></div><i>✓</i></div></div>
<div class="pills" style="margin-bottom:12px">@foreach(\App\Services\ReservationDeskService::RANGES as $k => $l)<a class="pill {{ $range === $k ? 'on' : '' }}" href="{{ route('bq.reservations', ['range' => $k] + $keep) }}">{{ $l }}</a>@endforeach</div>
<div class="card">
<form method="get" class="toolbar"><input type="hidden" name="range" value="{{ $range === 'custom' ? '' : $range }}">
<input type="search" name="q" value="{{ request('q') }}" placeholder="Search guest, code or phone…" style="min-width:260px">
<select name="site_id"><option value="">All sites</option>@foreach($sites as $s)<option value="{{ $s->id }}" {{ (int) request('site_id') === $s->id ? 'selected' : '' }}>{{ $s->code }} · {{ $s->name }}</option>@endforeach</select>
<input type="date" name="from" value="{{ request('from') }}" title="From"><input type="date" name="to" value="{{ request('to') }}" title="To"><button class="btn">Filter</button></form>
<div class="pills" style="margin-bottom:14px"><a class="pill {{ ! request('status') ? 'on' : '' }}" href="{{ route('bq.reservations', request()->except('status')) }}">All <span class="chip mute">{{ $counts->sum() }}</span></a>
@foreach(\App\Services\BookingService::STATUSES as $k => $l)<a class="pill {{ request('status') === $k ? 'on' : '' }}" href="{{ route('bq.reservations', ['status' => $k] + request()->except('status')) }}">{{ $l }} <span class="chip mute">{{ (int) ($counts[$k] ?? 0) }}</span></a>@endforeach</div>
<table class="nodt"><thead><tr><th>Guest</th><th>Date</th><th>Time</th><th class="n">Party</th><th>Venue</th><th>Source</th><th>Status</th></tr></thead><tbody>
@foreach($rows as $x)@php($tz = $tzMap[$x->site_id] ?: config('app.timezone'))@php($local = $x->starts_at->copy()->setTimezone($tz))
<tr><td><a href="{{ route('bq.reservation', $x) }}"><b>{{ $x->guest_name }}</b></a> <span class="chip mute">{{ $x->number }}</span><br><small class="muted">{{ $x->phone }}</small></td><td>{{ $local->format('j M Y') }}</td><td>{{ $local->format('H:i') }}</td><td class="n">{{ $x->party_size }}</td><td>{{ $venueMap[$x->venue_id] ?? '—' }}@if($x->table_label) <small class="muted">/ {{ $x->table_label }}</small>@endif</td><td><span class="chip mute">{{ ucfirst($x->source ?? 'staff') }}</span></td>
<td><span class="chip {{ $st[$x->status] ?? 'mute' }}">{{ strtolower(\App\Services\BookingService::STATUSES[$x->status]) }}</span>@if($x->status === 'requested' && $can)<form method="post" action="{{ route('bq.reservation.move', $x) }}" class="inline">@csrf<input type="hidden" name="to" value="confirmed"><button class="chip ok" style="border:0;cursor:pointer">Approve</button></form>@endif</td></tr>@endforeach</tbody></table>
@if($rows->isEmpty())<p class="muted">No reservations match.</p>@endif</div>
@if($can)
<div class="drawer {{ $openNew ? 'open' : '' }}" id="drawer" onclick="if(event.target===this)this.classList.remove('open')"><form method="post" action="{{ route('bq.reservation.store') }}" class="panel">@csrf<input type="hidden" name="key" value="{{ $key }}"><input type="hidden" name="type" id="dtype" value="reservation">
<div class="dh"><h2 style="margin:0;font-family:var(--serif)">New entry</h2><button type="button" class="x" onclick="document.getElementById('drawer').classList.remove('open')">×</button></div>
<div class="db">
<div class="types"><label><input type="radio" name="t" checked onchange="setType('reservation')"><span><b>Reservation</b><small>Book a table in advance</small></span></label><label><input type="radio" name="t" onchange="setType('walkin')"><span><b>Walk-in</b><small>No booking, seated now</small></span></label><label><input type="radio" name="t" onchange="setType('waitlist')"><span><b>Waitlist</b><small>Notify when a table is free</small></span></label></div>
<label>Party size</label><div class="sizes">@foreach(range(1, 8) as $n)<label><input type="radio" name="size" value="{{ $n }}" {{ $n === 2 ? 'checked' : '' }} onchange="document.getElementById('party').value=this.value"><span>{{ $n }}</span></label>@endforeach<label><input type="radio" name="size" value="" onchange="document.getElementById('party').focus()"><span>More</span></label></div>
<input type="number" name="party_size" id="party" min="1" required value="2">
<div class="row"><div><label>Site</label><select name="site_id" required>@foreach($sites as $s)<option value="{{ $s->id }}" {{ (int) ($pre['site_id'] ?? 0) === $s->id ? 'selected' : '' }}>{{ $s->code }} · {{ $s->name }}</option>@endforeach</select></div><div><label>Venue (optional)</label><select name="venue_id"><option value="">No venue</option>@foreach($venues as $v)<option value="{{ $v->id }}" {{ (int) ($pre['venue_id'] ?? 0) === $v->id ? 'selected' : '' }}>{{ $siteMap[$v->site_id] ?? '' }} · {{ $v->name }} ({{ $v->seated_capacity }})</option>@endforeach</select></div></div>
<div class="row" id="when"><div><label>Date (site time)</label><input type="date" name="date" value="{{ $pre['date'] ?? now()->toDateString() }}"></div><div><label>Time</label><input type="time" name="time" value="{{ $pre['time'] ?? '19:00' }}"></div><div><label>Minutes</label><input type="number" name="duration_min" min="15" max="480" placeholder="auto"></div></div>
<label>Name</label><input type="text" name="guest_name" maxlength="100" placeholder="Guest name">
<div class="row"><div><label>Phone</label><input type="text" name="phone" maxlength="40"></div><div><label>Customer number (optional)</label><input type="text" name="customer"></div></div>
<label>Table</label><select name="table_id"><option value="">No table yet</option>@foreach($tables as $t)<option value="{{ $t->id }}" {{ (int) ($pre['table_id'] ?? 0) === $t->id ? 'selected' : '' }}>{{ $venueMap[$t->venue_id] ?? '' }} · {{ $t->label }} ({{ $t->seats }} seats)</option>@endforeach</select>
<label class="check"><input type="checkbox" name="force" value="1" style="width:auto"> Push tables together if the party is bigger</label>
<div id="wl" style="display:none"><label>Quoted wait (minutes)</label><input type="number" name="quoted_minutes" min="0" max="480"></div>
<label>Notes</label><textarea name="notes" maxlength="255" rows="3" placeholder="Special requests, allergy info, etc."></textarea></div>
<div class="df"><button type="button" class="btn" onclick="document.getElementById('drawer').classList.remove('open')">Cancel</button><button class="btn primary">Save</button></div></form></div>
<script>function setType(t){var f=document.querySelector('#drawer form');document.getElementById('dtype').value=t;document.getElementById('when').style.display=t==='reservation'?'':'none';document.getElementById('wl').style.display=t==='waitlist'?'':'none';f.action=t==='waitlist'?'{{ route('bq.waitlist.add') }}':'{{ route('bq.reservation.store') }}';}</script>
@endif
@endsection
