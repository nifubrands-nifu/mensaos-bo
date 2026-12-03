@extends('layouts.app')
@section('title', 'Reservation analytics')
@section('content')
@include('banqueting._desk_nav')
@php($max = max(1, collect($a['days'])->map(fn ($d) => array_sum($d))->max() ?? 1))
@php($dayTot = collect($a['days'])->map(fn ($g) => array_sum($g)))
<div class="chart-row">@include('partials.chart', ['title' => 'Bookings by day', 'type' => 'bar', 'labels' => $dayTot->keys()->map(fn ($d) => substr($d, 5))->all(), 'values' => $dayTot->values()->all()])
@include('partials.chart', ['title' => 'Where bookings came from', 'type' => 'donut', 'labels' => array_keys($a['sources']), 'values' => array_values($a['sources'])])</div>
<div class="toolbar"><div><h1>Analytics</h1><p class="sub" style="margin:0">Reservation performance and guest insights. The figures count bookings taken, cancellations and no-shows included; "Guests" is how many people were booked in, not how many came. The cancellation and no-show rates are their share of the total.</p></div></div>
<form method="get" class="toolbar"><div class="pills">@foreach(array_diff_key(\App\Services\ReservationDeskService::RANGES, ['upcoming' => 1]) as $k => $l)<a class="pill {{ $range === $k ? 'on' : '' }}" href="{{ route('bq.analytics', ['range' => $k, 'site_id' => $siteId]) }}">{{ $l }}</a>@endforeach</div>
<input type="hidden" name="range" value="{{ $range }}"><select name="site_id" onchange="this.form.submit()"><option value="">All sites</option>@foreach($sites as $s)<option value="{{ $s->id }}" {{ $siteId === $s->id ? 'selected' : '' }}>{{ $s->code }} · {{ $s->name }}</option>@endforeach</select></form>
<div class="kpis">
<div class="kpi"><div><small>Bookings</small><b>{{ $a['total'] }}</b><small>{{ $a['guests'] }} guests</small></div><i>▦</i></div>
<div class="kpi ok"><div><small>Returning guests</small><b>{{ $a['returning'] }}%</b></div><i>↺</i></div>
<div class="kpi warn"><div><small>Cancellations</small><b>{{ $a['cancelled'] }}%</b></div><i>✕</i></div>
<div class="kpi bad"><div><small>No-shows</small><b>{{ $a['no_show'] }}%</b></div><i>!</i></div>
<div class="kpi"><div><small>Avg. party size</small><b>{{ $a['avg_party'] }}</b></div><i>☺</i></div></div>
<div class="row" style="gap:16px;flex-wrap:wrap;align-items:flex-start">
<div class="card" style="flex:2;min-width:320px"><h3 style="margin-top:0">Bookings per day</h3>
@if(! $a['days'])<p class="muted">No bookings in this period.</p>@else
<div style="display:flex;align-items:flex-end;gap:6px;height:180px;overflow-x:auto;padding-bottom:4px">@foreach($a['days'] as $day => $bySrc)@php($tot = array_sum($bySrc))
<div title="{{ $day }}: {{ $tot }}" style="flex:1;min-width:22px;display:flex;flex-direction:column;justify-content:flex-end;height:100%;align-items:center"><small class="muted" style="font-size:10.5px">{{ $tot }}</small>
<div style="width:100%;max-width:34px;height:{{ round($tot / $max * 150) }}px;display:flex;flex-direction:column-reverse;border-radius:7px;overflow:hidden">
@foreach(['staff' => '#072D59', 'online' => '#FD6E88', 'pos' => '#8da2b8'] as $src => $col)@if(! empty($bySrc[$src]))<i style="display:block;background:{{ $col }};height:{{ round($bySrc[$src] / $tot * 100) }}%"></i>@endif @endforeach</div><small class="muted" style="font-size:10px">{{ substr($day, 8) }}</small></div>@endforeach</div>
<div class="legend"><span><i style="background:#072D59"></i>Staff</span><span><i style="background:#FD6E88"></i>Online</span><span><i style="background:#8da2b8"></i>POS</span></div>@endif</div>
<div class="card" style="flex:1;min-width:260px"><h3 style="margin-top:0">By source</h3><div class="bars">@foreach(['staff' => 'Staff', 'online' => 'Online', 'pos' => 'POS'] as $k => $l)<div class="b"><span>{{ $l }}</span><div class="t"><i style="width:{{ $a['total'] ? round(($a['sources'][$k] ?? 0) / $a['total'] * 100) : 0 }}%"></i></div><b>{{ $a['sources'][$k] ?? 0 }}</b></div>@endforeach</div></div></div>
@endsection
