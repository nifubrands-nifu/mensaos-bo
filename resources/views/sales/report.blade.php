@extends('layouts.app')
@section('title', $r['title'])
@section('content')
@php
$fmt = function ($v, $kind) {
    if ($v === null || $v === '') return '—';
    return match ($kind) {
        'money' => number_format($v / 100, 2),
        'qty' => rtrim(rtrim(number_format((float) $v, 3), '0'), '.'),
        'pct' => number_format($v, 1).'%',
        'int' => number_format($v),
        default => $v,
    };
};
$qs = http_build_query(['from' => $from, 'to' => $to, 'site_id' => $siteId]);
@endphp
<h1>{{ $r['title'] }}</h1><p class="sub">{{ $r['note'] }} Basis: closed sales by business date; each currency stays separate.</p>
@include('sales._tabs', ['active' => $type, 'qs' => $qs])
<form class="card" method="get"><div class="row"><div><label>From</label><input type="date" name="from" value="{{ $from }}"></div><div><label>To</label><input type="date" name="to" value="{{ $to }}"></div>
<div><label>Site</label><select name="site_id"><option value="">All</option>@foreach($sites as $s)<option value="{{ $s->id }}" {{ $siteId == $s->id ? 'selected' : '' }}>{{ $s->name }}</option>@endforeach</select></div>
<button class="btn primary">Show</button>@if(auth()->user()->allows('sales.export'))<a class="btn" href="{{ route('sales.report.export', $type) }}?{{ $qs }}">Download CSV</a>@endif</div></form>
@php
$moneyKey = collect($r['columns'])->search(fn ($c) => $c[1] === 'money'); $labelKey = collect($r['columns'])->keys()->first(fn ($k) => in_array($k, ['name', 'waiter', 'category', 'cashier'], true)) ?? collect($r['columns'])->keys()->first();
$top = $moneyKey !== false ? collect($r['rows'])->sortByDesc(fn ($x) => $x[$moneyKey] ?? 0)->take(10) : collect();
@endphp
@if($top->isNotEmpty())<div class="chart-row">@include('partials.chart', ['title' => $r['columns'][$moneyKey][0].' — top '.$top->count(), 'type' => 'hbar', 'labels' => $top->map(fn ($x) => (string) ($x[$labelKey] ?? ''))->values()->all(), 'values' => $top->map(fn ($x) => ($x[$moneyKey] ?? 0) / 100)->values()->all(), 'fmt' => 'money'])</div>@endif
<div class="card" style="overflow-x:auto"><table><tr>@foreach($r['columns'] as $c)<th class="{{ in_array($c[1], ['money','int','qty','pct']) ? 'n' : '' }}">{{ $c[0] }}</th>@endforeach</tr>
@forelse($r['rows'] as $row)<tr>@foreach($r['columns'] as $k => $c)<td class="{{ in_array($c[1], ['money','int','qty','pct']) ? 'n' : '' }}">{{ $fmt($row[$k] ?? null, $c[1]) }}</td>@endforeach</tr>
@empty<tr><td colspan="{{ count($r['columns']) }}" class="muted">Nothing in this period.</td></tr>@endforelse</table></div>
@endsection
