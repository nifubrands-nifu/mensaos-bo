@extends('layouts.app')
@section('title', 'Front of house')
@push('head')<style>.stat small{display:block;color:var(--muted);font-size:13px}.stat em{display:block;font-style:normal;color:var(--muted);font-size:12px;margin-top:2px}.stat em.down{color:var(--bad)}.grid2{display:grid;grid-template-columns:1fr 1fr;gap:14px}@media(max-width:900px){.grid2{grid-template-columns:1fr}}</style>@endpush
@section('content')
@php($k = $f['kpis'])
@php($money = fn ($c) => $c === null ? '—' : number_format($c / 100, 0))
@php($pct = fn ($v, $max) => $max > 0 ? max(2, round($v / $max * 100)) : 0)
<div class="toolbar"><div><h1>Front of house</h1><p class="sub" style="margin:0">Covers, spend, dishes, waiters, chefs and payments in one view.</p></div>
<form method="get"><select name="site" onchange="this.form.submit()" aria-label="Site"><option value="">All sites</option>@foreach($sites as $s)<option value="{{ $s->id }}" @selected($siteId === $s->id)>{{ $s->name }}</option>@endforeach</select>
<input type="date" name="from" value="{{ $f['from'] }}" aria-label="From"> <input type="date" name="to" value="{{ $f['to'] }}" aria-label="To"> <button class="btn sm">Show</button>
@foreach([['Today', now()->toDateString(), now()->toDateString()], ['Yesterday', now()->subDay()->toDateString(), now()->subDay()->toDateString()], ['Last 7 days', now()->subDays(6)->toDateString(), now()->toDateString()]] as [$l, $a, $b])<a class="btn sm" href="{{ route('foh.index', ['site' => $siteId, 'from' => $a, 'to' => $b]) }}">{{ $l }}</a>@endforeach</form></div>
@if($f['empty'])
<p class="card muted">No closed sales between {{ \Carbon\Carbon::parse($f['from'])->format('j M Y') }} and {{ \Carbon\Carbon::parse($f['to'])->format('j M Y') }}. Sales appear here after the tills sync, about every 30 seconds.</p>
@else
<div class="stats">
<div class="stat"><small>Guests</small><b>{{ number_format($k['guests']) }}</b>@if($k['coverage'] < 100)<em class="{{ $k['coverage'] < 70 ? 'down' : '' }}">entered on {{ $k['coverage'] }}% of orders</em>@endif</div>
<div class="stat"><small>Spend per guest</small><b>{{ $cur }} {{ $money($k['per_guest']) }}</b><em>orders with guests entered</em></div>
<div class="stat"><small>Sales</small><b>{{ $cur }} {{ $money($k['sales']) }}</b><em>{{ number_format($k['orders']) }} orders, avg {{ $money($k['avg_order']) }}</em></div>
<div class="stat"><small>Dishes sold</small><b>{{ rtrim(rtrim(number_format($k['dishes'], 1), '0'), '.') }}</b>@if($k['top'])<em>Top: {{ $k['top']['name'] }}</em>@endif</div>
</div>
<p><a href="{{ route('foh.csv', ['site' => $siteId, 'from' => $f['from'], 'to' => $f['to']]) }}">Download as a spreadsheet</a></p>

<div class="grid2">
<div class="card"><h3>Top dishes</h3>
@php($mx = $f['top'][0]['qty'] ?? 0)
@forelse($f['top'] as $i => $d)<div style="display:flex;gap:8px;align-items:center;margin:5px 0"><span style="width:22px;color:var(--muted)">{{ $i + 1 }}</span><span style="flex:1;min-width:0"><b>{{ $d['name'] }}</b><div style="height:6px;border-radius:3px;background:var(--accent);width:{{ $pct($d['qty'], $mx) }}%;margin-top:3px"></div></span><span class="n">{{ rtrim(rtrim(number_format($d['qty'], 1), '0'), '.') }}</span><span class="n muted" style="width:70px;text-align:right">{{ $money($d['sales']) }}</span></div>@empty<p class="muted">No dishes sold.</p>@endforelse</div>
<div class="card"><h3>Sales by hour</h3>
@php($mh = collect($f['hours'])->max('sales') ?: 0)
@forelse($f['hours'] as $h)<div style="display:flex;gap:8px;align-items:center;margin:4px 0"><span style="width:50px;color:var(--muted)">{{ $h['hour'] }}</span><span style="flex:1"><div style="height:10px;border-radius:3px;background:var(--accent);width:{{ $pct($h['sales'], $mh) }}%"></div></span><span class="n" style="width:90px;text-align:right">{{ $money($h['sales']) }}</span><span class="n muted" style="width:60px;text-align:right">{{ $h['guests'] ?: '' }} {{ $h['guests'] ? 'guests' : '' }}</span></div>@empty<p class="muted">Nothing yet.</p>@endforelse</div>
</div>

@foreach(['types' => 'By order type', 'waiters' => 'Waiters'] as $key => $title)
<div class="card"><h3>{{ $title }}</h3><table class="nodt"><thead><tr><th>{{ $key === 'types' ? 'Type' : 'Waiter' }}</th><th class="n">Orders</th><th class="n">Guests</th><th class="n">Sales</th><th class="n">Average order</th><th class="n">Spend per guest</th></tr></thead><tbody>
@foreach($f[$key] as $r)<tr><td><b>{{ $r['name'] }}</b></td><td class="n">{{ $r['orders'] }}</td><td class="n">{{ $r['guests'] ?: '—' }}</td><td class="n">{{ $money($r['sales']) }}</td><td class="n">{{ $money($r['avg']) }}</td><td class="n">{{ $money($r['per_guest']) }}</td></tr>@endforeach</tbody></table></div>
@endforeach

<div class="card"><h3>Chefs</h3>
@if(count($f['chefs']))<table class="nodt"><thead><tr><th>Chef</th><th class="n">Items prepared</th><th class="n">Quantity</th><th class="n">Average time to ready</th></tr></thead><tbody>
@foreach($f['chefs'] as $c)<tr><td><b>{{ $c['name'] }}</b></td><td class="n">{{ $c['lines'] }}</td><td class="n">{{ rtrim(rtrim(number_format($c['qty'], 1), '0'), '.') }}</td><td class="n">{{ $c['avg_s'] !== null ? floor($c['avg_s'] / 60).'m '.($c['avg_s'] % 60).'s' : '—' }}</td></tr>@endforeach</tbody></table>
@else<p class="muted">No chef names yet. They appear for sales closed after the till is updated, when kitchen screens mark items ready with a chef.</p>@endif
@if(count($f['places']))<h3 style="margin-top:14px">By kitchen station</h3><table class="nodt"><thead><tr><th>Station</th><th class="n">Items sold</th><th class="n">Sales</th></tr></thead><tbody>@foreach($f['places'] as $p)<tr><td>{{ $p['name'] }}</td><td class="n">{{ rtrim(rtrim(number_format($p['qty'], 1), '0'), '.') }}</td><td class="n">{{ $money($p['sales']) }}</td></tr>@endforeach</tbody></table>@endif</div>

<div class="card"><h3>Payments</h3><table class="nodt"><thead><tr><th>Payment type</th><th class="n">Orders</th><th class="n">Taken</th><th class="n">Refunded</th><th class="n">Net</th><th class="n">Share</th></tr></thead><tbody>
@foreach($f['payments'] as $p)<tr><td><b>{{ $p['name'] }}</b></td><td class="n">{{ $p['orders'] }}</td><td class="n">{{ $money($p['taken']) }}</td><td class="n">{{ $p['refunded'] ? $money($p['refunded']) : '—' }}</td><td class="n"><b>{{ $money($p['net']) }}</b></td><td class="n">{{ $p['share'] }}%</td></tr>@endforeach</tbody></table></div>

<div class="grid2">
<div class="card"><h3>Sales by category</h3><table class="nodt"><tbody>@foreach($f['categories'] as $c)<tr><td>{{ $c['name'] }}</td><td class="n">{{ rtrim(rtrim(number_format($c['qty'], 1), '0'), '.') }}</td><td class="n">{{ $money($c['sales']) }}</td></tr>@endforeach</tbody></table></div>
<div class="card" style="max-height:420px;overflow:auto"><h3>All dishes sold</h3><table class="nodt"><tbody>@foreach($f['dishes'] as $d)<tr><td>{{ $d['name'] }}</td><td class="n">{{ rtrim(rtrim(number_format($d['qty'], 1), '0'), '.') }}</td><td class="n">{{ $money($d['sales']) }}</td><td class="n muted">{{ $d['share'] }}%</td></tr>@endforeach</tbody></table></div>
</div>
<p class="muted">Sales and payments are tax included. Spend per guest counts only orders where a guest number was entered. Chefs show for sales closed after the till update.</p>
@endif
@endsection
