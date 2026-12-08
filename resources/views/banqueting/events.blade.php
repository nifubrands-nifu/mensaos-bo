@extends('layouts.app')
@section('title', 'Events')
@section('content')
@php($chip = ['enquiry' => 'info', 'quoted' => 'warn', 'confirmed' => 'ok', 'completed' => 'mute', 'invoiced' => 'mute', 'cancelled' => 'bad'])
<div class="toolbar"><div><h1>Events &amp; banqueting</h1><p class="sub" style="margin:0">Enquiry, quotation, confirmation against a deposit, the day, then one invoice. Ticketed events sell entrance tickets and scan them at the gate.</p></div>
<div class="pills">@if($can)<a class="btn" href="{{ request()->fullUrlWithQuery(['csv' => 1]) }}">CSV</a><a class="btn primary" href="{{ route('bq.event.ticketed') }}">🎟 + New ticketed event</a><a class="btn" href="{{ route('bq.event.new') }}">+ New banquet / private event</a>@endif</div></div>
@if(session('ok'))<div class="flash ok">{{ session('ok') }}</div>@endif
<div class="kpis">
<div class="kpi"><div><small>Coming up</small><b>{{ $rows->filter(fn ($e) => $e->starts_at->gte(now()) && in_array($e->status, ['quoted', 'confirmed']))->count() }}</b></div><i>▦</i></div>
<div class="kpi warn"><div><small>Waiting for confirmation</small><b>{{ $rows->whereIn('status', ['enquiry', 'quoted'])->count() }}</b></div><i>◔</i></div>
<div class="kpi ok"><div><small>Confirmed</small><b>{{ $rows->where('status', 'confirmed')->count() }}</b></div><i>✓</i></div>
<div class="kpi"><div><small>Ticketed events</small><b>{{ $rows->where('is_ticketed', true)->count() }}</b></div><i>🎟</i></div></div>
<div class="pills" style="margin-bottom:12px"><a class="pill {{ ! request('status') ? 'on' : '' }}" href="{{ route('bq.events', request()->except('status')) }}">All</a>@foreach(\App\Services\EventService::STATUSES as $k => $v)<a class="pill {{ request('status') === $k ? 'on' : '' }}" href="{{ route('bq.events', ['status' => $k] + request()->except('status')) }}">{{ $v }}</a>@endforeach</div>
@include('partials.date-range', ['dr' => $dr, 'action' => route('bq.events'), 'keep' => ['status' => request('status'), 'q' => request('q'), 'site_id' => request('site_id')]])
<div class="card"><form method="get" class="toolbar"><input type="hidden" name="status" value="{{ request('status') }}"><input type="search" name="q" value="{{ request('q') }}" placeholder="Search events, customers or numbers" style="min-width:260px">
<select name="site_id"><option value="">All sites</option>@foreach($sites as $s)<option value="{{ $s->id }}" {{ (int) request('site_id') === $s->id ? 'selected' : '' }}>{{ $s->code }}</option>@endforeach</select><button class="btn">Filter</button></form>
<table class="nodt"><thead><tr><th>Event</th><th>Customer</th><th>Venue</th><th>When (UTC)</th><th class="n">Guests</th><th class="n">Held</th><th>Status</th><th></th></tr></thead><tbody>
@foreach($rows as $e)<tr><td><a href="{{ route('bq.event', $e) }}"><b>{{ $e->name }}</b></a> <span class="chip mute">{{ $e->number }}</span>@if($e->is_ticketed) <a class="chip info" href="{{ route('bq.tickets', $e) }}" style="text-decoration:none">🎟 ticketed</a>@endif</td><td>{{ $names[$e->customer_id] ?? '' }}</td><td>{{ $venueMap[$e->venue_id] ?? '' }}</td><td>{{ $e->starts_at->utc()->format('j M Y H:i') }}</td>
<td class="n">{{ $e->guests_final ?: ($e->guests_guaranteed ?: $e->guests_expected) }}</td><td class="n">{{ number_format($svc->held($e) / 100, 2) }}</td><td><span class="chip {{ $chip[$e->status] ?? 'mute' }}">{{ strtolower(\App\Services\EventService::STATUSES[$e->status]) }}</span></td><td style="white-space:nowrap">@if($can && in_array($e->status, ['enquiry','quoted']))<a class="btn" href="{{ route('bq.event.edit', $e) }}">Edit</a> @endif @include('partials.txn-delete', ['type' => 'event', 'm' => $e])</td></tr>@endforeach</tbody></table>
@if($rows->isEmpty())<p class="muted">No events match.</p>@endif</div>
@endsection
