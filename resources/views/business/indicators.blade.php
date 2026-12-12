@extends('layouts.app')
@section('title', 'Business indicators')
@section('content')
<div class="toolbar"><div><h1>Business indicators</h1><p class="sub" style="margin:0">{{ $from }} to {{ $to }}, against {{ $pFrom }} to {{ $pTo }}.</p></div>@include('business._bar')</div>
<div class="stats">
@foreach($rows as $x)
@php($fmt = fn ($v) => $x['fmt'] === 'money' ? number_format($v / 100, 2) : number_format($v, $v == floor($v) ? 0 : 1))
<div class="stat {{ $x['pct'] !== null && $x['pct'] < 0 ? 'bad' : '' }}"><small>{{ $x['label'] }}</small><b>{{ $x['fmt'] === 'money' ? $cur.' ' : '' }}{{ $fmt($x['now']) }}</b>
<em class="{{ ($x['pct'] ?? 0) >= 0 ? 'up' : 'down' }}">@if($x['pct'] !== null){{ $x['pct'] >= 0 ? '▲' : '▼' }} {{ abs($x['pct']) }}% · @endif before {{ $fmt($x['was']) }}</em>@if($x['url'])<br><a href="{{ $x['url'] }}">Open ›</a>@endif</div>
@endforeach
</div>
<p class="muted">Money is shown in the currency with the most sales. Hours worked come from clock-ins; sales per hour worked divides sales by those hours.</p>
@endsection
