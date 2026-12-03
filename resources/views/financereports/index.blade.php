@extends('layouts.app')
@section('title', 'Finance reports')
@section('content')
<h1>Finance reports</h1>
<p class="sub">Sales, ledger and analytics. Every report can be downloaded as CSV and is limited to the sites you can see.</p>
@if(! empty($overview['rows']))
@php
    $rows = collect($overview['rows'])->values();
    $cur = $rows->last();
    $prev = $rows->count() > 1 ? $rows[$rows->count() - 2] : null;
    $sum = fn ($k) => $rows->sum(fn ($r) => (int) ($r[$k] ?? 0));
    $chg = fn ($k) => $prev && ($prev[$k] ?? 0) != 0 ? round((($cur[$k] ?? 0) - $prev[$k]) / abs($prev[$k]) * 100, 1) : null;
@endphp
<h2 style="margin:6px 0 10px">Last 12 months at a glance</h2>
<div class="grid fin-tiles" style="margin-bottom:14px">
@foreach([['Revenue, '.$cur['month'], 'revenue'], ['Expenses, '.$cur['month'], 'expenses'], ['Profit, '.$cur['month'], 'profit']] as [$l, $k])<div class="card stat kpi"><span>{{ $l }}</span><b>{{ number_format(($cur[$k] ?? 0) / 100, 2) }}</b><span>@if($chg($k) !== null){{ $chg($k) >= 0 ? '▲' : '▼' }} {{ abs($chg($k)) }}% on {{ $prev['month'] }}@else No month before to compare @endif</span></div>@endforeach
<div class="card stat kpi"><span>Margin, {{ $cur['month'] }}</span><b>{{ $cur['margin'] !== null ? number_format($cur['margin'], 1).'%' : '—' }}</b><span>Profit over revenue</span></div>
<div class="card stat kpi"><span>12-month profit</span><b>{{ number_format($sum('profit') / 100, 2) }}</b><span>On revenue {{ number_format($sum('revenue') / 100, 2) }}</span></div></div>
<div class="chart-row">
@include('partials.chart', ['title' => 'Revenue, expenses and profit by month', 'type' => 'line', 'labels' => $rows->pluck('month')->all(), 'fmt' => 'money', 'sets' => [['name' => 'Revenue', 'values' => $rows->map(fn ($r) => round(($r['revenue'] ?? 0) / 100, 2))->all()], ['name' => 'Expenses', 'values' => $rows->map(fn ($r) => round(($r['expenses'] ?? 0) / 100, 2))->all()], ['name' => 'Profit', 'values' => $rows->map(fn ($r) => round(($r['profit'] ?? 0) / 100, 2))->all()]]])
@include('partials.chart', ['title' => 'Margin % by month', 'type' => 'bar', 'labels' => $rows->pluck('month')->all(), 'values' => $rows->map(fn ($r) => (float) ($r['margin'] ?? 0))->all(), 'fmt' => 'pct'])
</div>
@endif
@foreach($groups as $key => $label)@if(isset($types[$key]))
<div class="card"><h3 style="margin-top:0">{{ $label }}</h3><table class="nodt"><tbody>@foreach($types[$key] as $k => $t)<tr><td style="width:280px"><a href="{{ route('finreports.show', $k) }}"><b>{{ $t[0] }}</b></a></td><td class="muted">{{ $t[1] }}</td></tr>@endforeach</tbody></table></div>
@endif @endforeach
@endsection
