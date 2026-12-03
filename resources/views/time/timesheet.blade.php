@extends('layouts.app')
@section('title', 'Timesheets')
@section('content')
<div class="hr">
<div class="hr-head"><div><h1>Timesheets</h1>
<p class="sub">Hours worked from attendance, against the published rota. Overtime is hours above {{ $limit }} in a Monday to Sunday week within the range. The POS records no breaks, so none are deducted. Review against local employment law before paying from this.</p></div>
<div class="hr-tools"><form method="get"><input type="date" name="from" value="{{ $from }}"><input type="date" name="to" value="{{ $to }}">
<select name="site"><option value="">All sites</option>@foreach($sites as $s)<option value="{{ $s->id }}" {{ (int) $site === $s->id ? 'selected' : '' }}>{{ $s->name }}</option>@endforeach</select><button class="btn">Show</button></form>
<a class="btn" href="{{ route('time.timesheet', ['from' => $from, 'to' => $to, 'site' => $site, 'csv' => 1]) }}">Download CSV</a>
<a class="btn" href="{{ route('time.attendance', ['from' => $from, 'to' => $to]) }}">Attendance records</a></div></div>
@php
    $list = collect($rows);
    $tot = $list->sum('hours'); $ot = $list->sum('overtime_hours'); $sch = $list->sum('scheduled_hours'); $ns = $list->sum('no_shows'); $op = $list->sum('open');
    $max = max(1, $list->max(fn ($r) => max($r['hours'], $r['scheduled_hours'])));
@endphp
<div class="stats">
<div class="stat"><small>People</small><b>{{ $list->count() }}</b></div>
<div class="stat"><small>Hours worked</small><b>{{ number_format($tot, 1) }}</b><em class="{{ $tot >= $sch ? 'up' : 'down' }}">{{ number_format($sch, 1) }} scheduled</em></div>
<div class="stat {{ $ot > 0 ? 'warn' : '' }}"><small>Overtime</small><b>{{ number_format($ot, 1) }}</b><em>over {{ $limit }} h a week</em></div>
<div class="stat {{ $ns ? 'bad' : '' }}"><small>No-shows</small><b>{{ $ns }}</b><em>rota shift, no clock-in</em></div>
<div class="stat {{ $op ? 'warn' : '' }}"><small>Open records</small><b>{{ $op }}</b><em>no clock-out</em></div>
</div>
<div class="rows">
<div class="rowcard head" style="grid-template-columns:2fr 3fr .9fr .9fr .8fr .8fr"><span>Person</span><span>Worked vs scheduled</span><span>Worked</span><span>Overtime</span><span>No-shows</span><span>Open</span></div>
@foreach($list as $r)
<div class="rowcard {{ $r['no_shows'] || $r['open'] ? 'warn' : '' }}" style="grid-template-columns:2fr 3fr .9fr .9fr .8fr .8fr">
<div class="who">@include('partials.avatar', ['name' => $r['name']])<div><b>{{ $r['name'] }}</b><small>{{ $r['number'] }}</small></div></div>
<div><div class="pbar {{ $r['overtime_hours'] > 0 ? 'over' : '' }}" style="height:9px"><i style="width:{{ round($r['hours'] / $max * 100) }}%"></i></div>
<div class="pbar" style="height:4px;margin-top:4px;opacity:.6"><i style="width:{{ round($r['scheduled_hours'] / $max * 100) }}%;background:#9CB4C6"></i></div></div>
<div><span class="k">Worked</span><b>{{ number_format($r['hours'], 2) }}</b> <small class="muted">/ {{ number_format($r['scheduled_hours'], 2) }}</small></div>
<div>@if($r['overtime_hours'] > 0)<span class="st warn">{{ number_format($r['overtime_hours'], 2) }}</span>@else<span class="muted">—</span>@endif</div>
<div>@if($r['no_shows'])<span class="st bad">{{ $r['no_shows'] }}</span>@else<span class="muted">—</span>@endif</div>
<div>@if($r['open'])<span class="st warn">{{ $r['open'] }}</span>@else<span class="muted">—</span>@endif</div>
</div>
@endforeach
@if(! $rows)<div class="card muted">No attendance or published shifts in that range.</div>@endif
</div>
</div>
@endsection
