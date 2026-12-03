@extends('layouts.app')
@section('title', 'Leave calendar')
@section('content')
@php
    $today = now()->toDateString();
    $step = ['month' => 'month', 'week' => 'week', 'day' => 'day'][$view];
    $prev = $anchor->copy()->{'sub'.ucfirst($step).($step === 'month' ? 'NoOverflow' : '')}()->toDateString();
    $next = $anchor->copy()->{'add'.ucfirst($step).($step === 'month' ? 'NoOverflow' : '')}()->toDateString();
    $url = fn ($d, $v = null) => route('leave.calendar', ['view' => $v ?? $view, 'd' => $d]);
    $title = $view === 'month' ? $anchor->format('F Y') : ($view === 'week' ? $from->format('d M').' – '.$to->format('d M Y') : $anchor->format('l, d F Y'));
    $typeIds = $rows->pluck('leave_type_id')->unique()->values();
    $allTypes = $typeNames->keys()->values();
    $col = fn ($id) => 'c'.(((int) $allTypes->search($id)) % 6);
    $pend = $rows->where('status', 'requested');
    $first = $anchor->copy()->startOfMonth();
    $mstart = $first->copy()->startOfWeek(\Illuminate\Support\Carbon::MONDAY);
    $on = fn ($ds) => $rows->filter(fn ($r) => $r->starts_on->toDateString() <= $ds && $r->ends_on->toDateString() >= $ds);
@endphp
<div class="hr">
<div class="hr-head"><div><h1>Leave calendar</h1><p class="sub">Approved leave and requests still waiting.</p></div>
<div class="hr-tools"><div class="nav2"><a href="{{ $url($prev) }}">‹</a><b>{{ $title }}</b><a href="{{ $url($next) }}">›</a></div>
<a class="btn" href="{{ $url($today) }}">Today</a>
<div class="seg2"><a href="{{ $url($anchor->toDateString(), 'day') }}" class="{{ $view === 'day' ? 'on' : '' }}">Daily</a><a href="{{ $url($anchor->toDateString(), 'week') }}" class="{{ $view === 'week' ? 'on' : '' }}">Weekly</a><a href="{{ $url($anchor->toDateString(), 'month') }}" class="{{ $view === 'month' ? 'on' : '' }}">Monthly</a></div>
<a class="btn cta" href="{{ route('leave.index') }}">Leave requests</a></div></div>

<div class="calwrap">
<aside>
<div class="panel mini">
<h4><a href="{{ $url($first->copy()->subMonth()->toDateString()) }}" style="text-decoration:none">‹</a><span>{{ $first->format('F Y') }}</span><a href="{{ $url($first->copy()->addMonth()->toDateString()) }}" style="text-decoration:none">›</a></h4>
<div class="g">@foreach(['M','T','W','T','F','S','S'] as $h)<b>{{ $h }}</b>@endforeach
@for($i = 0; $i < 42; $i++)
@php $d = $mstart->copy()->addDays($i); $ds = $d->toDateString(); @endphp
@if($i >= 35 && $d->month !== $first->month)@break @endif
<a href="{{ $url($ds, $view === 'month' ? 'day' : $view) }}" class="{{ $d->month !== $first->month ? 'o' : '' }} {{ $ds === $today ? 't' : '' }} {{ $ds === $anchor->toDateString() && $ds !== $today ? 'sel' : '' }} {{ $on($ds)->isNotEmpty() ? 'has' : '' }}">{{ $d->day }}</a>
@endfor</div></div>

<div class="remind"><small>{{ $pend->isNotEmpty() ? 'Waiting for a decision' : 'Nothing waiting' }}</small>
@if($pend->isNotEmpty())@php $pr = $pend->first(); @endphp<b>{{ $names[$pr->employee_id] ?? '' }}</b><small>{{ $typeNames[$pr->leave_type_id] ?? '' }} · {{ $pr->starts_on->format('d M') }}{{ $pr->ends_on->ne($pr->starts_on) ? ' – '.$pr->ends_on->format('d M') : '' }}</small>
<div style="margin-top:10px"><a class="btn small" href="{{ route('leave.show', $pr) }}">Open request</a>@if($pend->count() > 1) <small>+{{ $pend->count() - 1 }} more</small>@endif</div>
@else<b>All clear</b>@endif</div>

<div class="panel filt"><h4 style="margin:0 0 6px;font:700 15px var(--serif)">Filters</h4>
@foreach($typeNames as $id => $nm)<label><input type="checkbox" class="tf" value="{{ $id }}" checked><span class="dot {{ 'b'.(((int) $allTypes->search($id)) % 6) }}"></span>{{ $nm }}</label>@endforeach
<label><input type="checkbox" id="showWait" checked><span class="dot" style="background:repeating-linear-gradient(135deg,#ccc 0 3px,#fff 3px 6px);border:1px solid #bbb"></span>Waiting requests</label></div>
</aside>

<div class="panel" id="cal">
@if($view === 'month')
<div class="mo">@foreach(['Mon','Tue','Wed','Thu','Fri','Sat','Sun'] as $h)<div class="h">{{ $h }}</div>@endforeach
@for($i = 0; $i < 42; $i++)
@php $d = $mstart->copy()->addDays($i); $ds = $d->toDateString(); $ev = $on($ds); @endphp
@if($i >= 35 && $d->month !== $first->month)@break @endif
<div class="d {{ $d->month !== $first->month ? 'out' : '' }} {{ $ds === $today ? 'today' : '' }} {{ $d->isWeekend() ? 'rest' : '' }}"><div class="n"><span>{{ $d->day }}</span>@if(isset($holidays[$ds]))<small>{{ $holidays[$ds] }}</small>@endif</div>
@foreach($ev->take(3) as $r)<a class="ev2 {{ $col($r->leave_type_id) }} {{ $r->status === 'requested' ? 'wait' : '' }}" data-t="{{ $r->leave_type_id }}" data-w="{{ $r->status === 'requested' ? 1 : 0 }}" href="{{ route('leave.show', $r) }}" title="{{ $names[$r->employee_id] ?? '' }}, {{ $typeNames[$r->leave_type_id] ?? '' }}">{{ $names[$r->employee_id] ?? '' }}</a>@endforeach
@if($ev->count() > 3)<a class="more" href="{{ $url($ds, 'day') }}">+{{ $ev->count() - 3 }} more</a>@endif</div>
@endfor</div>
@elseif($view === 'week')
<div class="wk">
@for($i = 0; $i < 7; $i++)
@php $d = $from->copy()->addDays($i); $ds = $d->toDateString(); @endphp
<div><div class="dh {{ $ds === $today ? 'today' : '' }} {{ isset($holidays[$ds]) ? 'hol' : '' }} {{ $d->isWeekend() ? 'rest' : '' }}"><small>{{ $d->format('D') }}</small><b>{{ $d->day }}</b>@if(isset($holidays[$ds]))<small>{{ $holidays[$ds] }}</small>@endif</div>
<div class="col" style="margin-top:8px">
@foreach($on($ds) as $r)
<a class="ev2 {{ $col($r->leave_type_id) }} {{ $r->status === 'requested' ? 'wait' : '' }}" data-t="{{ $r->leave_type_id }}" data-w="{{ $r->status === 'requested' ? 1 : 0 }}" href="{{ route('leave.show', $r) }}"><span class="who">@include('partials.avatar', ['name' => $names[$r->employee_id] ?? '', 'size' => 'sm'])<b>{{ $names[$r->employee_id] ?? '' }}</b></span><small>{{ $typeNames[$r->leave_type_id] ?? '' }}{{ $r->status === 'requested' ? ' · waiting' : '' }}</small></a>
@endforeach</div></div>
@endfor</div>
@else
@php $ds = $anchor->toDateString(); $ev = $on($ds); @endphp
@if(isset($holidays[$ds]))<p><span class="st warn">{{ $holidays[$ds] }}</span></p>@endif
<div class="rows">
@forelse($ev as $r)
<a class="rowcard {{ $r->status === 'requested' ? 'warn' : 'ok' }}" data-t="{{ $r->leave_type_id }}" data-w="{{ $r->status === 'requested' ? 1 : 0 }}" href="{{ route('leave.show', $r) }}" style="grid-template-columns:2fr 1.4fr 1.4fr auto;text-decoration:none;color:inherit">
<span class="who">@include('partials.avatar', ['name' => $names[$r->employee_id] ?? ''])<b>{{ $names[$r->employee_id] ?? '' }}</b></span>
<span><span class="k">Type</span>{{ $typeNames[$r->leave_type_id] ?? '' }}</span>
<span><span class="k">Dates</span>{{ $r->starts_on->format('d M') }}{{ $r->ends_on->ne($r->starts_on) ? ' – '.$r->ends_on->format('d M') : '' }}</span>
<span class="st {{ $r->status === 'requested' ? 'warn' : 'ok' }}">{{ $r->status === 'requested' ? 'Waiting' : 'Approved' }}</span></a>
@empty<div class="card muted">Nobody is on leave on this day.</div>@endforelse</div>
@endif
<p class="muted" style="margin:14px 0 0">Colour shows the leave type. Striped cards are waiting for a decision.</p>
</div></div></div>
<script>
(function () {
  var cal = document.getElementById('cal');
  function apply() {
    var on = {}; document.querySelectorAll('.tf').forEach(function (c) { on[c.value] = c.checked; });
    var w = document.getElementById('showWait').checked;
    cal.querySelectorAll('[data-t]').forEach(function (e) { e.style.display = (on[e.dataset.t] === false || (e.dataset.w === '1' && !w)) ? 'none' : ''; });
  }
  document.querySelectorAll('.tf, #showWait').forEach(function (c) { c.addEventListener('change', apply); });
})();
</script>
@endsection
