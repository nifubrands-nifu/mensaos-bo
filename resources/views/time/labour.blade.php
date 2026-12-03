@extends('layouts.app')
@section('title', 'Labour and sales')
@section('content')
@php($m = fn($c) => number_format($c/100, 2))
<h1>Labour and sales</h1>
<p class="sub">Closed sales against hours worked, per site and day. Use it for staffing patterns, never to judge one person on a single day.</p>
<form method="get" class="card row" style="gap:10px;flex-wrap:wrap;align-items:flex-end">
<div><label>From</label><input type="date" name="from" value="{{ $from }}"></div><div><label>To</label><input type="date" name="to" value="{{ $to }}"></div>
<div><label>Site</label><select name="site"><option value="">All</option>@foreach($sites as $s)<option value="{{ $s->id }}" {{ (int) $site === $s->id ? 'selected' : '' }}>{{ $s->name }}</option>@endforeach</select></div><div><button class="btn">Show</button></div></form>
<div class="card"><table class="nodt"><tr><th>Date</th><th>Site</th><th class="n">Sales {{ $cur }}</th><th class="n">Hours worked</th><th class="n">Sales per hour</th></tr>
@foreach($rows as $r)<tr><td>{{ $r['date'] }}</td><td>{{ $siteNames[$r['site_id']] ?? '' }}</td><td class="n">{{ $m($r['sales_cents']) }}</td><td class="n">{{ number_format($r['hours'], 2) }}</td><td class="n">{{ $r['per_hour_cents'] === null ? 'no hours' : $m($r['per_hour_cents']) }}</td></tr>@endforeach</table>
@if(! $rows)<p class="muted">Nothing in that range.</p>@endif</div>
@endsection
