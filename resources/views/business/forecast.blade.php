@extends('layouts.app')
@section('title', 'Forecast')
@push('head')<style>.stat small{display:block;color:var(--muted);font-size:13px}.stat em{display:block;font-style:normal;color:var(--muted);font-size:12px;margin-top:2px}.stat em.up{color:var(--ok)}.stat em.down{color:var(--bad)}</style>
<style>@media print{aside,.toolbar form,.btn,#menuBtn,.bar{display:none!important}.content{margin:0!important;padding:0!important}.card{break-inside:avoid;box-shadow:none}}.dl{margin-left:auto;display:flex;gap:6px;flex-wrap:wrap}.charts2{display:grid;grid-template-columns:repeat(auto-fit,minmax(340px,1fr));gap:14px;margin-bottom:10px}</style>@endpush
@section('content')
@php($m = $f['meta'])
@php($money = fn ($c) => number_format($c / 100, 0))
@php($tabs = ['accuracy' => 'Forecast vs actual', 'days' => 'Coming days', 'dishes' => 'Dishes', 'bookings' => 'Reservations'] + ($canBuy ? ['buy' => 'Raw materials and buying'] : []) + ['special' => 'Special days'])
@php($next = collect($f['days'])->take(7)->filter(fn ($d) => $d['covers'] !== null))
@php($conf = ['high' => 'ok', 'medium' => 'warn', 'low' => 'bad', 'none' => 'muted'])
<div class="toolbar"><div><h1>Forecast</h1><p class="sub" style="margin:0">What to expect over the coming days, from your own sales, guest counts and bookings.</p></div>
<form method="get"><input type="hidden" name="tab" value="{{ $tab }}"><select name="site" onchange="this.form.submit()" aria-label="Site"><option value="">All sites</option>@foreach($sites as $s)<option value="{{ $s->id }}" @selected($siteId === $s->id)>{{ $s->name }}</option>@endforeach</select>
<select name="days" onchange="this.form.submit()" aria-label="Days ahead">@foreach([7 => 'Next 7 days', 14 => 'Next 14 days', 28 => 'Next 28 days'] as $k => $v)<option value="{{ $k }}" @selected($days === $k)>{{ $v }}</option>@endforeach</select></form></div>
@if(session('ok'))<p class="ok">{{ session('ok') }}</p>@endif
@if(session('err'))<p class="card" style="border-color:var(--bad);color:var(--bad)">{{ session('err') }}</p>@endif
@foreach($m['warnings'] as $w)<p class="card" style="border-color:var(--warn);color:var(--warn)">{{ $w }}</p>@endforeach
@if($next->isNotEmpty())
<div class="stats">
<div class="stat"><small>Covers, next {{ $next->count() }} days</small><b>{{ number_format($next->sum('covers')) }}</b>@if($m['trend']['covers'] != 0)<em class="{{ $m['trend']['covers'] >= 0 ? 'up' : 'down' }}">{{ $m['trend']['covers'] >= 0 ? '▲' : '▼' }} {{ abs($m['trend']['covers']) }}% recent trend</em>@endif</div>
<div class="stat"><small>Sales, next {{ $next->count() }} days</small><b>{{ $cur }} {{ $money($next->sum('sales')) }}</b>@if($m['trend']['sales'] != 0)<em class="{{ $m['trend']['sales'] >= 0 ? 'up' : 'down' }}">{{ $m['trend']['sales'] >= 0 ? '▲' : '▼' }} {{ abs($m['trend']['sales']) }}% recent trend</em>@endif</div>
<div class="stat"><small>Busiest day</small>@php($peak = $next->sortByDesc('sales')->first())<b>{{ $peak['dow'] }} {{ \Carbon\Carbon::parse($peak['date'])->format('j M') }}</b><em>{{ number_format($peak['covers']) }} covers</em></div>
<div class="stat"><small>Booked covers</small><b>{{ number_format($next->sum('booked')) }}</b><em>{{ $next->sum('bookings') }} bookings</em></div>
</div>
@endif
<div style="display:flex;gap:6px;flex-wrap:wrap;margin:10px 0">@foreach($tabs as $k => $l)<a class="btn sm {{ $tab === $k ? 'primary' : '' }}" href="{{ route('forecast.index', ['tab' => $k, 'site' => $siteId, 'days' => $days]) }}">{{ $l }}</a>@endforeach
@php($part = ['accuracy' => 'accuracy', 'dishes' => 'dishes', 'buy' => 'buy'][$tab] ?? 'days')
@if($tab !== 'special')<span class="dl"><a class="btn sm" href="{{ route('forecast.csv', ['part' => $part, 'site' => $siteId, 'days' => $days, 'window' => $window ?? 28]) }}" title="Download this tab as a spreadsheet file">Download CSV</a><button type="button" class="btn sm" onclick="window.print()" title="Print this page, or save it as a PDF">Print or save as PDF</button></span>@endif</div>

@if($tab === 'days')
@php($lab = collect($f['days'])->map(fn ($d) => \Carbon\Carbon::parse($d['date'])->format('D j M'))->all())
@if(collect($f['days'])->contains(fn ($d) => $d['covers'] !== null))
<div class="charts2">
@include('partials.chart', ['title' => 'Sales forecast and likely range', 'type' => 'line', 'labels' => $lab, 'fmt' => 'money', 'cur' => $cur,
  'sets' => [['name' => 'Forecast sales', 'values' => collect($f['days'])->map(fn ($d) => round(($d['sales'] ?? 0) / 100, 2))->all(), 'color' => '#072D59']],
  'band' => ['lo' => collect($f['days'])->map(fn ($d) => round(($d['sales_lo'] ?? 0) / 100, 2))->all(), 'hi' => collect($f['days'])->map(fn ($d) => round(($d['sales_hi'] ?? 0) / 100, 2))->all(), 'name' => 'Likely range', 'color' => '#072D59']])
@include('partials.chart', ['title' => 'Covers: expected and booked', 'type' => 'bar', 'labels' => $lab,
  'sets' => [['name' => 'Expected covers', 'values' => collect($f['days'])->map(fn ($d) => $d['covers'] ?? 0)->all(), 'color' => '#072D59'], ['name' => 'Booked', 'values' => collect($f['days'])->map(fn ($d) => $d['booked'])->all(), 'color' => '#FD6E88']]])
</div>
@endif
<div class="card"><table class="nodt"><thead><tr><th>Day</th><th class="n">Covers</th><th class="n">Sales</th><th class="n">Likely range</th><th class="n">Spend per cover</th><th class="n">Booked</th><th class="n">Walk-ins</th><th>Trust</th></tr></thead><tbody>
@foreach($f['days'] as $d)
<tr><td><b>{{ $d['dow'] }}</b> {{ \Carbon\Carbon::parse($d['date'])->format('j M') }}@if($d['event_guests'] > 0)<br><small class="muted">Event: {{ $d['event_guests'] }} guests (billed separately)</small>@endif
@foreach($d['factors'] as $x)<br><small style="color:var(--{{ $x['pct'] >= 0 ? 'ok' : 'bad' }})" title="{{ $kinds[$x['kind']] ?? '' }}">{{ $x['name'] }} {{ $x['pct'] > 0 ? '+' : '' }}{{ $x['pct'] }}%@if($x['applied_pct'] != $x['pct']) ({{ $x['applied_pct'] > 0 ? '+' : '' }}{{ $x['applied_pct'] }}% overall)@endif</small>@endforeach
@if($d['weather'])<br><small class="muted" title="Weather from Open-Meteo. The effect is learned from this site's own days of the same kind.">{{ $d['weather']['label'] }}, {{ round($d['weather']['temp']) }}°@if($d['weather']['rain'] >= 1) · {{ round($d['weather']['rain']) }} mm rain @endif
@if($d['weather']['pct'] != 0)<span style="color:var(--{{ $d['weather']['pct'] >= 0 ? 'ok' : 'bad' }})"> · {{ $d['weather']['pct'] > 0 ? '+' : '' }}{{ $d['weather']['pct'] }}% from weather</span>@elseif($d['weather']['cat'] !== 'fair' && $d['weather']['n'] < 3)<span> · not enough {{ strtolower($d['weather']['label']) }} days yet to learn from</span>@endif</small>@endif</td>
@if($d['covers'] === null)<td colspan="6" class="muted">Not enough history for this weekday yet.</td><td></td>
@else
<td class="n"><b>{{ $d['closed'] ? 'Closed' : number_format($d['covers']) }}</b>@if($d['adjusted'])<br><small class="muted" title="Bookings say this day will be busier than usual">raised by bookings</small>@endif
@if($d['learn'])<br><small style="color:var(--{{ $d['learn']['sales_pct'] >= 0 ? 'ok' : 'bad' }})" title="Learned from how this weekday's forecasts compared with what was sold ({{ $d['learn']['n'] }} days). Switch off under Forecast vs actual.">learned {{ $d['learn']['sales_pct'] > 0 ? '+' : '' }}{{ $d['learn']['sales_pct'] }}%</small>@endif</td>
<td class="n"><b>{{ $cur }} {{ $money($d['sales']) }}</b></td><td class="n">{{ $money($d['sales_lo']) }} to {{ $money($d['sales_hi']) }}</td>
<td class="n">{{ $d['spend'] !== null ? $money($d['spend']) : '—' }}</td><td class="n">{{ $d['booked'] ?: '—' }}@if($d['requested'])<br><small class="muted">{{ $d['requested'] }} waiting</small>@endif</td><td class="n">{{ $d['walkins'] !== null ? number_format($d['walkins']) : '—' }}</td>
<td><span style="color:var(--{{ $conf[$d['confidence']] }})">{{ ucfirst($d['confidence']) }}</span><br><small class="muted">{{ $d['history'] }} {{ $d['dow'] }}s</small></td>
@endif</tr>
@endforeach
</tbody></table></div>
<p><a href="{{ route('forecast.csv', ['part' => 'days', 'site' => $siteId, 'days' => $days]) }}">Download as a spreadsheet</a></p>
@elseif($tab === 'accuracy')
@php($a = $acc)
<div class="card" style="display:flex;gap:14px;flex-wrap:wrap;justify-content:space-between;align-items:center"><div style="max-width:720px"><b>Forecast against actual</b>
<p class="muted" style="margin:4px 0 0">Every morning the forecast for the coming days is saved. When a day is over it is compared with what was sold. The forecast learns from its own misses and corrects the next one by itself, and every correction is shown on the Coming days tab.</p></div>
<form method="get" style="display:flex;gap:6px;align-items:center"><input type="hidden" name="tab" value="accuracy"><input type="hidden" name="site" value="{{ $siteId }}"><input type="hidden" name="days" value="{{ $days }}"><select name="window" onchange="this.form.submit()" aria-label="Period">@foreach([14 => 'Last 14 days', 28 => 'Last 28 days', 56 => 'Last 8 weeks'] as $k => $v)<option value="{{ $k }}" @selected($window === $k)>{{ $v }}</option>@endforeach</select></form></div>
@if(! $has_snaps)
<div class="card"><b>Nothing saved yet.</b> <span class="muted">The first forecast is saved at 05:20 tomorrow. To start learning today, replay the last 8 weeks: for each day that traded, the forecast is worked out from only what was known before it, then compared with what happened.</span>
@if($canSet)<form method="post" action="{{ route('forecast.backtest') }}" style="margin-top:8px">@csrf<input type="hidden" name="site" value="{{ $siteId }}"><button class="btn primary">Replay the last 8 weeks</button></form>@endif</div>
@elseif(! $a['rows'])
<div class="card muted">No finished days to compare in this period yet. Saved forecasts are compared once their day is over.@if($canSet) <form method="post" action="{{ route('forecast.backtest') }}" style="display:inline">@csrf<input type="hidden" name="site" value="{{ $siteId }}"><button class="btn sm">Replay the last 8 weeks</button></form>@endif</div>
@else
@php($sm = $a['summary'])
<div class="stats">
<div class="stat"><small>Average miss (sales)</small><b>{{ $sm['mape'] }}%</b><em>{{ $sm['n'] }} days compared</em></div>
<div class="stat"><small>Leans</small><b style="color:var(--{{ abs($sm['bias']) < 3 ? 'ok' : 'warn' }})">{{ abs($sm['bias']) < 1 ? 'Balanced' : ($sm['bias'] > 0 ? 'Too low' : 'Too high') }}</b><em>{{ $sm['bias'] > 0 ? '+' : '' }}{{ $sm['bias'] }}% on average</em></div>
<div class="stat"><small>Inside the likely range</small><b>{{ $sm['in_range'] !== null ? $sm['in_range'].'%' : '—' }}</b><em>of days</em></div>
<div class="stat"><small>Average miss (covers)</small><b>{{ $sm['cov_mape'] }}%</b><em>{{ $cur }} {{ $money($sm['f_sales']) }} forecast, {{ $money($sm['a_sales']) }} sold</em></div>
</div>
@if($sm['backtest'])<p class="muted" style="margin:6px 0">{{ $sm['backtest'] }} of these {{ $sm['n'] }} days are replays: forecast from what was known before the day, using the weather and special days as recorded since, and without bookings.</p>@endif
@php($rows = collect($a['rows']))
<div class="charts" style="display:grid;grid-template-columns:repeat(auto-fit,minmax(340px,1fr));gap:14px">
@include('partials.chart', ['title' => 'Sales: forecast and actual', 'type' => 'line', 'labels' => $rows->map(fn ($x) => \Carbon\Carbon::parse($x['date'])->format('D j M'))->all(), 'fmt' => 'money', 'cur' => $cur,
  'sets' => [['name' => 'Actual', 'values' => $rows->map(fn ($x) => round($x['a_sales'] / 100, 2))->all(), 'color' => '#072D59'], ['name' => 'Forecast', 'values' => $rows->map(fn ($x) => round($x['f_sales'] / 100, 2))->all(), 'color' => '#FD6E88', 'dash' => true]],
  'band' => ['lo' => $rows->map(fn ($x) => round($x['lo'] / 100, 2))->all(), 'hi' => $rows->map(fn ($x) => round($x['hi'] / 100, 2))->all(), 'name' => 'Likely range', 'color' => '#FD6E88']])
@include('partials.chart', ['title' => 'Miss each day (actual against forecast)', 'type' => 'bar', 'labels' => $rows->map(fn ($x) => \Carbon\Carbon::parse($x['date'])->format('D j'))->all(), 'fmt' => 'pct',
  'sets' => [['name' => 'Actual vs forecast', 'values' => $rows->map(fn ($x) => $x['err'] ?? 0)->all(), 'color' => '#2A8FC4']], 'signColors' => ['#2A8FC4', '#FD6E88']])
</div>
<p class="muted" style="margin:2px 0 10px">Blue means more was sold than forecast, pink means less.</p>
<div class="card" style="overflow:auto"><table class="nodt"><thead><tr><th>Day</th><th>Weather</th><th class="n">Forecast</th><th class="n">Actual</th><th class="n">Miss</th><th class="n">Likely range</th><th class="n">Covers: forecast</th><th class="n">Actual</th><th class="n">Learned</th></tr></thead><tbody>
@foreach($rows->reverse() as $x)<tr><td><b>{{ $x['dow'] }}</b> {{ \Carbon\Carbon::parse($x['date'])->format('j M') }}@if($x['backtest'])<br><small class="muted">replay</small>@endif</td><td>{{ $x['weather'] ? (\App\Services\WeatherService::CATEGORIES[$x['weather']] ?? $x['weather']) : '—' }}</td>
<td class="n">{{ $money($x['f_sales']) }}</td><td class="n"><b>{{ $money($x['a_sales']) }}</b></td><td class="n" style="color:var(--{{ $x['err'] === null ? 'muted' : (abs($x['err']) <= 10 ? 'ok' : (abs($x['err']) <= 20 ? 'warn' : 'bad')) }})">{{ $x['err'] !== null ? ($x['err'] > 0 ? '+' : '').$x['err'].'%' : '—' }}</td>
<td class="n">{{ $x['hi'] ? $money($x['lo']).' to '.$money($x['hi']) : '—' }} @if($x['in_range'] !== null)<small style="color:var(--{{ $x['in_range'] ? 'ok' : 'bad' }})">{{ $x['in_range'] ? '✓' : '✗' }}</small>@endif</td>
<td class="n">{{ number_format($x['f_covers']) }}</td><td class="n">{{ number_format($x['a_covers']) }}</td><td class="n">{{ $x['learn'] != 0 ? ($x['learn'] > 0 ? '+' : '').$x['learn'].'%' : '—' }}</td></tr>@endforeach
</tbody></table></div>
@if(count($a['weekdays']))
<div class="card"><b>By weekday</b><table class="nodt" style="margin-top:6px"><thead><tr><th>Weekday</th><th class="n">Days</th><th class="n">Average miss</th><th class="n">Leans</th></tr></thead><tbody>
@foreach($a['weekdays'] as $w)<tr><td>{{ $w['dow'] }}</td><td class="n">{{ $w['n'] }}</td><td class="n">{{ $w['mape'] }}%</td><td class="n">{{ abs($w['bias']) < 1 ? 'Balanced' : ($w['bias'] > 0 ? 'Too low by '.$w['bias'].'%' : 'Too high by '.abs($w['bias']).'%') }}</td></tr>@endforeach</tbody></table></div>
@endif
@endif

<div class="card"><b>What it has learned</b>
<p class="muted" style="margin:4px 0 8px">Corrections are small and cautious: they grow only as the number of days behind them grows, and never exceed 20% for a weekday or 50% for a kind of weather. Days under a special day are left out of the weather learning, so a holiday is never blamed on rain.</p>
@forelse($learned as $l)
<div style="margin-bottom:10px"><b>{{ $l['site'] }}</b>@unless($l['has_coords'])<span class="muted"> · no latitude and longitude, so no weather. Add them under Sites.</span>@endunless
@if(count($l['weekdays']))<div class="muted" style="margin-top:4px">By weekday (sales): @foreach($l['weekdays'] as $w)<span style="margin-right:12px"><b>{{ $w['dow'] }}</b> <span style="color:var(--{{ $w['sales'] >= 0 ? 'ok' : 'bad' }})">{{ $w['sales'] > 0 ? '+' : '' }}{{ $w['sales'] }}%</span> <small>({{ $w['n'] }} days)</small></span>@endforeach</div>@else<div class="muted" style="margin-top:4px">No weekday corrections yet. Each weekday needs 3 compared days.</div>@endif
@if(count($l['weather']))<div class="muted" style="margin-top:4px">By weather: @foreach($l['weather'] as $cat => $w)<span style="margin-right:12px"><b>{{ \App\Services\WeatherService::CATEGORIES[$cat] ?? $cat }}</b> @if($w['n'] >= 3)<span style="color:var(--{{ $w['pct'] >= 0 ? 'ok' : 'bad' }})">{{ $w['pct'] > 0 ? '+' : '' }}{{ $w['pct'] }}%</span>@else<span>not enough days</span>@endif <small>({{ $w['n'] }} days)</small></span>@endforeach</div>@elseif($l['has_coords'])<div class="muted" style="margin-top:4px">No weather learned yet. It needs at least 3 days of each kind of weather beside 3 fair days of the same weekday.</div>@endif</div>
@empty<span class="muted">Nothing yet.</span>@endforelse</div>

@if($canSet)
<div class="card"><b>Weather and learning</b>
<p class="muted" style="margin:4px 0 8px">Weather comes from Open-Meteo using each site's latitude and longitude, refreshed every 3 hours. {{ $wx_last ? 'Last updated '.\Carbon\Carbon::parse($wx_last)->diffForHumans().'.' : 'Not fetched yet.' }}</p>
<form method="post" action="{{ route('forecast.learning') }}" class="row">@csrf
<div><label><input type="checkbox" name="forecast_weather" value="1" @checked($wx['on'])> Use the weather</label></div>
<div><label><input type="checkbox" name="forecast_learning" value="1" @checked($wx['learn'])> Learn from forecast against actual</label></div>
<div><label>Hot from (°C)</label><input type="number" name="weather_hot_c" min="15" max="50" value="{{ $wx['hot'] }}" style="width:90px"></div>
<div><label>Cool up to (°C)</label><input type="number" name="weather_cold_c" min="-10" max="30" value="{{ $wx['cold'] }}" style="width:90px"></div>
<div><button class="btn primary">Save</button></div></form>
<div style="display:flex;gap:8px;flex-wrap:wrap;margin-top:10px"><form method="post" action="{{ route('forecast.weather') }}">@csrf<input type="hidden" name="site" value="{{ $siteId }}"><button class="btn sm">Update the weather now</button></form>
<form method="post" action="{{ route('forecast.backtest') }}" onsubmit="return confirm('Replay the last 8 weeks? Earlier replays are rebuilt.')">@csrf<input type="hidden" name="site" value="{{ $siteId }}"><button class="btn sm">Replay the last 8 weeks</button></form></div>
<p class="muted" style="margin:8px 0 0">Rain is 3 mm or more in a day, heavy rain 20 mm or more or a thunderstorm. A weather entry made by hand under Special days is not needed any more and would count twice.</p></div>
@endif
@elseif($tab === 'dishes')
@if(! count($f['dishes']))<p class="muted">No dish sales in the last 28 days to learn from.</p>
@else
@php($dates = array_keys($f['dishes'][0]['per_day']))
@php($topD = collect($f['dishes'])->take(10))
<div class="charts2">
@include('partials.chart', ['title' => 'Expected units over the period, top dishes', 'type' => 'hbar', 'labels' => $topD->pluck('name')->all(), 'sets' => [['name' => 'Units', 'values' => $topD->pluck('total')->all()]]])
@include('partials.chart', ['title' => 'Expected units each day, top 5', 'type' => 'line', 'labels' => collect($dates)->map(fn ($x) => \Carbon\Carbon::parse($x)->format('D j'))->all(),
  'sets' => collect($f['dishes'])->take(5)->map(fn ($x) => ['name' => $x['name'], 'values' => array_values($x['per_day'])])->all()])
</div>
<div class="card" style="overflow:auto"><table class="nodt"><thead><tr><th>Dish</th><th class="n">Sold, last 28 days</th>@foreach($dates as $d)<th class="n">{{ \Carbon\Carbon::parse($d)->format('D j') }}</th>@endforeach<th class="n">Total</th></tr></thead><tbody>
@foreach($f['dishes'] as $x)<tr><td><b>{{ $x['name'] }}</b></td><td class="n">{{ number_format($x['last28']) }}</td>@foreach($dates as $d)<td class="n">{{ $x['per_day'][$d] }}</td>@endforeach<td class="n"><b>{{ number_format($x['total']) }}</b></td></tr>@endforeach
</tbody></table></div>
<p class="muted">The 15 best sellers. Units follow {{ $m['basis'] === 'covers' ? 'the number of covers expected' : 'the sales value expected' }} each day.</p>
@endif
@elseif($tab === 'bookings')
@php($lab = collect($f['days'])->map(fn ($d) => \Carbon\Carbon::parse($d['date'])->format('D j M'))->all())
<div class="charts2">
@include('partials.chart', ['title' => 'Booked covers against forecast covers', 'type' => 'bar', 'labels' => $lab,
  'sets' => [['name' => 'Booked covers', 'values' => collect($f['days'])->map(fn ($d) => $d['booked'])->all(), 'color' => '#FD6E88'], ['name' => 'Forecast covers', 'values' => collect($f['days'])->map(fn ($d) => $d['covers'] ?? 0)->all(), 'color' => '#072D59']]])
@include('partials.chart', ['title' => 'Bookings, and those waiting for an answer', 'type' => 'bar', 'labels' => $lab,
  'sets' => [['name' => 'Bookings', 'values' => collect($f['days'])->map(fn ($d) => $d['bookings'])->all(), 'color' => '#2A8FC4'], ['name' => 'Waiting', 'values' => collect($f['days'])->map(fn ($d) => $d['requested'])->all(), 'color' => '#B04A64']]])
</div>
<div class="card"><table class="nodt"><thead><tr><th>Day</th><th class="n">Bookings</th><th class="n">Booked covers</th><th class="n">Forecast covers</th><th class="n">Walk-ins expected</th><th class="n">Waiting for an answer</th></tr></thead><tbody>
@foreach($f['days'] as $d)<tr><td><b>{{ $d['dow'] }}</b> {{ \Carbon\Carbon::parse($d['date'])->format('j M') }}</td><td class="n">{{ $d['bookings'] ?: '—' }}</td><td class="n">{{ $d['booked'] ?: '—' }}</td><td class="n">{{ $d['covers'] !== null ? number_format($d['covers']) : '—' }}</td><td class="n">{{ $d['walkins'] !== null ? number_format($d['walkins']) : '—' }}</td><td class="n">{{ $d['requested'] ?: '—' }}</td></tr>@endforeach
</tbody></table></div>
@php($p = $f['pace'])
<div class="card"><b>Demand for tables.</b> {{ $p['now'] }} bookings were made in the last 28 days ({{ number_format($p['covers_now']) }} covers), against {{ $p['was'] }} in the 28 days before @if($p['pct'] !== null)<b style="color:var(--{{ $p['pct'] >= 0 ? 'ok' : 'bad' }})">({{ $p['pct'] >= 0 ? '+' : '' }}{{ $p['pct'] }}%)</b>@endif.
@if($m['booking_share'])<br>Bookings usually make up about <b>{{ $m['booking_share'] }}%</b> of a day's covers here, so a day with more booked than that gets its forecast raised.@else<br class="muted">Not enough days with both bookings and sales yet to say what share of covers come from bookings, so bookings only lift a forecast when they exceed it outright.@endif</div>
@elseif($tab === 'special')
@if(count($special))
@include('partials.chart', ['title' => 'Effect you set against what happened last time (sales)', 'type' => 'bar', 'labels' => collect($special)->map(fn ($o) => $o['factor']->name)->all(), 'fmt' => 'pct',
  'sets' => [['name' => 'Effect you set', 'values' => collect($special)->map(fn ($o) => $o['factor']->effect_pct)->all(), 'color' => '#072D59'], ['name' => 'Last time', 'values' => collect($special)->map(fn ($o) => $o['sales_pct'] ?? 0)->all(), 'color' => '#FD6E88']]])
@endif
<div class="card"><b>Special days and expected events</b>
<p class="muted" style="margin:4px 0 0">Tell the forecast about days that will not behave like a usual weekday: a public holiday that is busier than a normal Monday, a protest or heavy rain that keeps guests away, a local event, a promotion, a planned closure. Each has an effect: +30 means 30% more covers and sales than the forecast would otherwise say, -40 means 40% less, -100 means closed. Several on the same day multiply. A day moved by one is trusted one step less.</p></div>
@if($canSet)
<div class="card"><b>{{ $edit ? 'Change this special day' : 'Add a special day' }}</b>
<form method="post" action="{{ route('forecast.special.save') }}" class="row" style="align-items:flex-end;gap:10px;flex-wrap:wrap">@csrf
<input type="hidden" name="id" value="{{ $edit?->id }}">
<div><label>What is happening</label><input type="text" name="name" maxlength="120" required value="{{ old('name', $edit?->name) }}" placeholder="Labour Day, Heavy rain, Protests in town"></div>
<div><label>Kind</label><select name="kind">@foreach($kinds as $k => $l)<option value="{{ $k }}" @selected(old('kind', $edit?->kind ?? 'holiday') === $k)>{{ $l }}</option>@endforeach</select></div>
<div><label>From</label><input type="date" name="starts_on" required value="{{ old('starts_on', $edit?->starts_on?->toDateString()) }}"></div>
<div><label>To (blank for one day)</label><input type="date" name="ends_on" value="{{ old('ends_on', $edit?->ends_on?->toDateString()) }}"></div>
<div><label>Effect on covers and sales (%)</label><input type="number" name="effect_pct" min="-100" max="300" step="1" required value="{{ old('effect_pct', $edit?->effect_pct ?? 0) }}" style="width:110px"></div>
<div><label>Applies to</label><select name="site_id"><option value="">Every site</option>@foreach($sites as $s)<option value="{{ $s->id }}" @selected((int) old('site_id', $edit?->site_id) === $s->id)>{{ $s->name }}</option>@endforeach</select></div>
<div><label>Note (optional)</label><input type="text" name="note" maxlength="300" value="{{ old('note', $edit?->note) }}"></div>
<label class="check"><input type="checkbox" name="yearly" value="1" @checked(old('yearly', $edit?->yearly))> Every year on these dates</label>
<button class="btn primary">{{ $edit ? 'Save changes' : 'Add' }}</button>@if($edit)<a class="btn" href="{{ route('forecast.index', ['tab' => 'special']) }}">Cancel</a>@endif</form>
@if($errors->any())<p class="bad" style="color:var(--bad)">{{ $errors->first() }}</p>@endif</div>
@endif
<div class="card" style="overflow:auto"><table class="nodt"><thead><tr><th>Special day</th><th>When</th><th>Applies to</th><th class="n">Effect used</th><th>Last time</th><th></th></tr></thead><tbody>
@forelse($special as $o)
@php($x = $o['factor'])
<tr style="{{ $x->is_active ? '' : 'opacity:.55' }}"><td><b>{{ $x->name }}</b><br><small class="muted">{{ $kinds[$x->kind] ?? $x->kind }}@if($x->note) · {{ $x->note }}@endif</small></td>
<td>{{ $x->starts_on->format('j M') }}@if($x->ends_on && ! $x->ends_on->isSameDay($x->starts_on)) to {{ $x->ends_on->format('j M') }}@endif{{ $x->yearly ? ', every year' : ' '.$x->starts_on->format('Y') }}</td>
<td>{{ $x->site?->name ?? 'Every site' }}</td>
<td class="n"><b style="color:var(--{{ $x->effect_pct >= 0 ? 'ok' : 'bad' }})">{{ $x->effect_pct <= -100 ? 'Closed' : ($x->effect_pct > 0 ? '+' : '').$x->effect_pct.'%' }}</b>{{ $x->is_active ? '' : ' (off)' }}</td>
<td>@if($o['last'])@if($o['closed'])<small>{{ \Carbon\Carbon::parse($o['last'])->format('j M Y') }}: no sales, closed</small>@elseif($o['sales_pct'] !== null)<small>{{ \Carbon\Carbon::parse($o['last'])->format('j M Y') }}: sales <b style="color:var(--{{ $o['sales_pct'] >= 0 ? 'ok' : 'bad' }})">{{ $o['sales_pct'] > 0 ? '+' : '' }}{{ $o['sales_pct'] }}%</b>@if($o['covers_pct'] !== null), covers {{ $o['covers_pct'] > 0 ? '+' : '' }}{{ $o['covers_pct'] }}%@endif<br><span class="muted">against {{ $o['n'] }} usual {{ \Carbon\Carbon::parse($o['last'])->format('l') }}s before it</span></small>@else<small class="muted">{{ \Carbon\Carbon::parse($o['last'])->format('j M Y') }}: too little history to compare</small>@endif @else<small class="muted">Not happened yet</small>@endif</td>
<td style="white-space:nowrap">@if($canSet)<a class="btn sm" href="{{ route('forecast.index', ['tab' => 'special', 'edit' => $x->id]) }}">Edit</a>
<form method="post" action="{{ route('forecast.special.toggle', $x) }}" style="display:inline">@csrf<button class="btn sm">{{ $x->is_active ? 'Turn off' : 'Turn on' }}</button></form>
<form method="post" action="{{ route('forecast.special.delete', $x) }}" style="display:inline" onsubmit="return confirm('Delete this special day?')">@csrf<button class="btn sm">Delete</button></form>@endif</td></tr>
@empty<tr><td colspan="6" class="muted">None yet. Add public holidays, events, protests, weather or promotions that you expect to change a day.</td></tr>@endforelse
</tbody></table></div>
@if($canSet)
<div class="card"><b>Public holidays that fall on the same date every year</b>
<p class="muted" style="margin:4px 0 8px">Adds New Year's Day, Labour Day, Madaraka Day, Mashujaa Day, Jamhuri Day, Christmas Day and Boxing Day, every year, with one effect. Choose it from how those days usually go for you, then fine-tune each one. Holidays that move (Good Friday, Easter Monday, Eid and others) and any new ones must be added by hand each year.</p>
<form method="post" action="{{ route('forecast.special.preset') }}" class="row" style="align-items:flex-end">@csrf<div><label>Effect (%)</label><input type="number" name="effect_pct" min="-100" max="300" value="0" style="width:110px"></div><button class="btn">Add these holidays</button></form></div>
@endif
<p class="muted">Weather and protests are entered by hand: the forecast does not read a weather service. The "Last time" column shows what the same special day actually did to sales, against a usual day of the same weekday, to help you choose a realistic effect.</p>
@elseif($tab === 'buy' && $canBuy)
@php($rows = collect($f['items']))
@php($buy = $rows->where('suggest', '>', 0))
@php($byCost = $buy->whereNotNull('cost_cents')->sortByDesc('cost_cents')->take(10))
@php($lowest = $rows->whereNotNull('days_left')->where('suggest', '>', 0)->sortBy('days_left')->take(10))
@if($byCost->isNotEmpty() || $lowest->isNotEmpty())
<div class="charts2">
@if($byCost->isNotEmpty())@include('partials.chart', ['title' => 'Estimated cost of what to order, largest first', 'type' => 'hbar', 'labels' => $byCost->pluck('name')->values()->all(), 'fmt' => 'money', 'cur' => $cur, 'sets' => [['name' => 'Cost', 'values' => $byCost->map(fn ($i) => round($i['cost_cents'] / 100, 2))->values()->all(), 'color' => '#FD6E88']]])@endif
@if($lowest->isNotEmpty())@include('partials.chart', ['title' => 'Days of stock left, lowest first', 'type' => 'hbar', 'labels' => $lowest->pluck('name')->values()->all(), 'sets' => [['name' => 'Days left', 'values' => $lowest->map(fn ($i) => round((float) $i['days_left'], 1))->values()->all()]]])@endif
</div>
@endif
<div class="stats"><div class="stat bad"><small>Order now</small><b>{{ $rows->where('status', 'now')->count() }}</b><em>stock will not last the delivery time</em></div><div class="stat"><small>To order soon</small><b>{{ $rows->where('status', 'soon')->count() }}</b></div>
<div class="stat"><small>Estimated spend</small><b>{{ $cur }} {{ $money($buy->sum('cost_cents')) }}</b><em>{{ $buy->whereNull('cost_cents')->count() ? $buy->whereNull('cost_cents')->count().' with no cost known' : 'at current cost' }}</em></div></div>
<div class="card" style="overflow:auto"><table class="nodt"><thead><tr><th>Item</th><th class="n">On hand</th><th class="n">On order</th><th class="n">Expected use, next {{ $m['settings']['horizon'] }} days</th><th class="n">Days left</th><th class="n">Order</th><th>Order by</th><th class="n">Cost</th></tr></thead><tbody>
@forelse($rows->take(300) as $i)
<tr><td><b>{{ $i['name'] }}</b><br><small class="muted">{{ $i['code'] }}</small></td><td class="n">{{ $i['on_hand'] }} {{ $i['unit'] }}</td><td class="n">{{ $i['on_order'] ?: '—' }}</td><td class="n">{{ $i['use'] ?: '—' }}</td>
<td class="n">{{ $i['days_left'] !== null ? $i['days_left'] : '—' }}</td><td class="n">@if($i['suggest'] > 0)<b>{{ $i['suggest'] }} {{ $i['unit'] }}</b>@else —@endif</td>
<td>@if($i['status'] === 'now')<b style="color:var(--bad)">Now</b>@elseif($i['order_by']){{ \Carbon\Carbon::parse($i['order_by'])->format('D j M') }}@else —@endif</td><td class="n">{{ $i['cost_cents'] !== null ? $money($i['cost_cents']) : '—' }}</td></tr>
@empty<tr><td colspan="8" class="muted">Nothing to plan yet. Items appear once they sell through a recipe, hold stock, or have a reorder level.</td></tr>@endforelse
</tbody></table></div>
<p><a href="{{ route('forecast.csv', ['part' => 'buy', 'site' => $siteId, 'days' => $days]) }}">Download the buying list</a> · <a href="{{ route('purchasing.orders') }}">Purchase orders</a></p>
<div class="card"><b>How much to buy</b><p class="muted" style="margin:4px 0 10px">The list is worked out to cover the days you buy for, plus the days a delivery takes and some safety days, less what is on hand and already ordered.</p>
@if($canSet)<form method="post" action="{{ route('forecast.settings') }}" class="row">@csrf
<div><label>Days to buy for</label><input type="number" name="forecast_buy_days" min="1" max="28" value="{{ $m['settings']['horizon'] }}"></div>
<div><label>Delivery takes (days)</label><input type="number" name="forecast_lead_days" min="0" max="30" value="{{ $m['settings']['lead'] }}"></div>
<div><label>Safety days</label><input type="number" name="forecast_safety_days" min="0" max="14" value="{{ $m['settings']['safety'] }}"></div>
<button class="btn primary">Save</button></form>
@else<p class="muted">Buying for {{ $m['settings']['horizon'] }} days, delivery {{ $m['settings']['lead'] }} days, {{ $m['settings']['safety'] }} safety days.</p>@endif</div>
@endif

<details class="card"><summary><b>How this forecast is worked out</b></summary>
<p>For each coming day, the forecast takes the same weekday over the last {{ $m['weeks'] }} weeks of trading, giving recent weeks more weight, then adjusts it by half of the recent trend (the last four weeks against the whole {{ $m['weeks'] }}-week average, never more than 15% either way). Days you were closed are left out. The likely range is one typical swing either side. Trust shows how many matching days it rests on and how steady they were.</p>
<p>Confirmed and seated reservations count as covers. When the bookings for a day imply it will be clearly busier than usual, the forecast moves halfway towards what they imply. Events are shown beside the day but not added, since they are billed as events.</p>
<p>Dish units and raw materials follow {{ $m['basis'] === 'covers' ? 'covers' : 'sales value' }}: how much of each sold per {{ $m['basis'] === 'covers' ? 'guest' : 'unit of sales' }} over the last 28 days, times what is expected. Raw materials come from the recipes of what sells, so a dish without a recipe adds nothing. Nothing here is a promise; check it against the day.</p></details>
@endsection
