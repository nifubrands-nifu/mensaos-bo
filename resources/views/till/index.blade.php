@extends('layouts.app')
@section('title','Till shifts')
@section('content')
@php($m = fn($c) => number_format($c / 100, 2))
<h1>Till shifts</h1>
<p class="sub">Every till shift the POS reports. Open one to see its receipts and its X report (ongoing) or Z report (closed).</p>
<div class="legend">
<a class="{{ empty($f['state']) ? 'on' : '' }}" href="{{ route('till.index', array_diff_key($f, ['state' => 1])) }}"><span class="chip mute">All {{ array_sum($counts) }}</span></a>
@foreach($states as $k => $d)<a class="{{ ($f['state'] ?? '') === $k ? 'on' : '' }}" href="{{ route('till.index', array_merge($f, ['state' => $k])) }}"><span class="chip st-{{ $d['tone'] }}">{{ $d['label'] }} {{ $counts[$k] }}</span></a>@endforeach
</div>
<form class="card" method="get"><div class="row" style="gap:10px;flex-wrap:wrap;align-items:end">
<div><label>Opened from</label><input type="date" name="from" value="{{ $f['from'] ?? '' }}"></div><div><label>to</label><input type="date" name="to" value="{{ $f['to'] ?? '' }}"></div>
<div><label>Site</label><select name="site_id"><option value="">All</option>@foreach($sites as $s)<option value="{{ $s->id }}" {{ ($f['site_id'] ?? '') == $s->id ? 'selected' : '' }}>{{ $s->name }}</option>@endforeach</select></div>
<div><label>Cashier</label><input type="text" name="q" value="{{ $f['q'] ?? '' }}"></div>
@if(! empty($f['state']))<input type="hidden" name="state" value="{{ $f['state'] }}">@endif
<button class="btn primary">Filter</button></div></form>
<div class="card" style="padding:0;overflow:auto"><table class="nodt"><thead><tr><th>Shift</th><th>Site</th><th>Cashier</th><th>Opened</th><th>Closed</th><th class="n">Receipts</th><th class="n">Takings</th><th class="n">Difference</th><th>State</th></tr></thead><tbody>
@forelse($rows as $s)@php($st = \App\Services\ShiftDeskService::state($s))@php($d = \App\Services\ShiftDeskService::STATES[$st])@php($x = $sales[$s->site_id.':'.$s->pos_shift_id] ?? ['count' => 0, 'takings' => 0])@php($diff = \App\Services\ShiftDeskService::difference($s))
<tr class="row-{{ $d['tone'] }}"><td><a href="{{ route('till.shift', $s->id) }}">#{{ $s->pos_shift_id }}</a></td><td>{{ $siteNames[$s->site_id] ?? '' }}</td><td>@php($em = $employees[$s->cashier_code] ?? null)@if($em)<a href="{{ route('hr.show', $em) }}">{{ $em->display_name }}</a> <small class="muted">{{ $em->number }}</small>@else{{ $s->cashier }}@if($s->cashier_code) <small class="muted">{{ $s->cashier_code }}</small>@endif @endif</td><td>{{ $s->opened_at?->format('j M H:i') }}</td><td>{{ $s->closed_at?->format('j M H:i') ?? '—' }}</td>
<td class="n">{{ $x['count'] }}</td><td class="n">{{ $m($x['takings']) }}</td><td class="n {{ $s->status !== 'closed' || $diff === 0 ? 'zero' : '' }}">@if($s->status !== 'closed')—@elseif($diff === 0)0.00 @else{{ $diff > 0 ? '+' : '−' }}{{ $m(abs($diff)) }}@endif</td>
<td><span class="chip st-{{ $d['tone'] }}">{{ $d['label'] }}</span></td></tr>
@empty<tr><td colspan="9" class="muted">No shifts match.</td></tr>@endforelse</tbody></table></div>
<p class="muted">Takings are money received in the shift (complimentary bills count as zero). Times are shown in UTC.</p>
@endsection
