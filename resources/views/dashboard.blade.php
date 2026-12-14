@extends('layouts.app')
@section('title','Overview')
@section('content')
<h1>Business overview</h1><p class="sub">Sales, stock, purchasing and finance across the sites you can see{{ $cur ? ', in '.$cur : '' }}. Configuration and site health are further down.</p>
@php($m2 = fn($n) => number_format($n, 2))
@if($charts)
<div class="grid" style="margin-bottom:14px">
 <a class="card stat kpi" href="{{ route('sales.register') }}"><span>Sales today ({{ $charts['currency'] ?? '—' }})</span><b>{{ number_format($charts['today'], 2) }}</b>
  <span>@if($charts['change_pct'] !== null)<span class="badge {{ $charts['change_pct'] >= 0 ? 'ok' : 'bad' }}">{{ $charts['change_pct'] >= 0 ? '▲' : '▼' }} {{ abs($charts['change_pct']) }}%</span> vs yesterday ({{ number_format($charts['yesterday'], 2) }})@else No sales yesterday to compare @endif</span><em class="tl-go">→</em></a>
 <a class="card stat kpi" href="{{ route('sales.reports') }}"><span>Last 7 days</span><b>{{ number_format($charts['week'], 2) }}</b>
  <span>@if($charts['week_change_pct'] !== null)<span class="badge {{ $charts['week_change_pct'] >= 0 ? 'ok' : 'bad' }}">{{ $charts['week_change_pct'] >= 0 ? '▲' : '▼' }} {{ abs($charts['week_change_pct']) }}%</span> vs the 7 days before @else Not enough history to compare @endif</span><em class="tl-go">→</em></a>
 <a class="card stat kpi" href="{{ route('sales.register') }}"><span>Paid orders today</span><b>{{ number_format($charts['today_orders']) }}</b><span>{{ number_format($charts['average'], 2) }} average bill</span><em class="tl-go">→</em></a>
 <a class="card stat kpi" href="{{ route('sites.index') }}"><span>Sites reporting</span><b>{{ $charts['sites_reporting'] }} / {{ $charts['sites_total'] }}</b><span>heard from recently</span><em class="tl-go">→</em></a>
</div>
@if($charts['other_currency_sales'])<p class="muted">Charts show {{ $charts['currency'] }} only; {{ $charts['other_currency_sales'] }} sale(s) in other currencies are in Sales reports.</p>@endif
@endif
<div class="secnav" id="secnav" hidden></div>
<div id="charts" data-json="{{ json_encode($specs) }}" data-cur="{{ $cur }}">
@if($charts)<h2 class="sec" data-label="Sales">Sales</h2>@include('partials.charts', ['list' => $salesSpecs])@endif
@if($biz['stock'])@php($st = $biz['stock'])
<h2 class="sec" data-label="Stock">Stock</h2>
<div class="grid" style="margin-bottom:14px">
 <a class="card stat kpi" href="{{ route('inventory.items') }}"><span>Stock items</span><b>{{ number_format($st['items']) }}</b><span>active, across your sites</span><em class="tl-go">→</em></a>
 <a class="card stat kpi" href="{{ route('inventory.dashboard') }}"><span>Low on stock</span><b>{{ $st['low'] }}</b><span>at or below the reorder level</span><em class="tl-go">→</em></a>
 <a class="card stat kpi" href="{{ route('stockctl.counts') }}"><span>Counts in progress</span><b>{{ $st['open_counts'] }}</b><span>open or awaiting approval</span><em class="tl-go">→</em></a>
 <a class="card stat kpi" href="{{ route('stockctl.transfers') }}"><span>Transfers on the way</span><b>{{ $st['transfers_in_transit'] }}</b><span>sent, not yet received</span><em class="tl-go">→</em></a>
</div>
@if($st['low_list'])<div class="card"><h3 style="margin-top:0">Needs reordering</h3><table class="nodt"><tr><th>Item</th><th class="n">On hand</th><th class="n">Reorder level</th></tr>@foreach($st['low_list'] as $l)<tr><td>{{ $l['name'] }}</td><td class="n">{{ $l['on_hand'] + 0 }} {{ $l['unit'] }}</td><td class="n">{{ $l['level'] + 0 }}</td></tr>@endforeach</table></div>@endif
@include('partials.charts', ['list' => $st['charts']])
@endif
@if($biz['purchasing'])@php($pu = $biz['purchasing'])
<h2 class="sec" data-label="Purchasing">Purchasing</h2>
<div class="grid" style="margin-bottom:14px">
 <a class="card stat kpi" href="{{ route('purchasing.orders') }}"><span>Open purchase orders</span><b>{{ $pu['open_orders'] }}</b><span>worth {{ $m2($pu['open_value']) }} {{ $cur }}</span><em class="tl-go">→</em></a>
 <a class="card stat kpi" href="{{ route('purchasing.orders') }}"><span>Orders awaiting approval</span><b>{{ $pu['awaiting_approval'] }}</b><span>submitted, not yet approved</span><em class="tl-go">→</em></a>
 <a class="card stat kpi" href="{{ route('invoices.index') }}"><span>Invoices to approve</span><b>{{ $pu['invoices_to_approve'] }}</b><span>{{ $pu['invoices_with_differences'] }} with differences</span><em class="tl-go">→</em></a>
 <a class="card stat kpi" href="{{ route('purchasing.orders') }}"><span>Received, last 30 days</span><b>{{ $m2($pu['received30']) }}</b><span>{{ $cur }}, at agreed cost</span><em class="tl-go">→</em></a>
</div>
@include('partials.charts', ['list' => $pu['charts']])
@endif
@if($biz['finance'])@php($fi = $biz['finance'])
<h2 class="sec" data-label="Finance">Finance</h2>
<div class="grid" style="margin-bottom:14px">
 <a class="card stat kpi" href="{{ route('finance.accounts') }}"><span>Cash and bank</span><b>{{ $m2($fi['cash_total']) }}</b><span>{{ $cur }}, {{ $fi['accounts'] }} account(s)</span><em class="tl-go">→</em></a>
 <a class="card stat kpi" href="{{ route('invoices.index') }}"><span>Owed to suppliers</span><b>{{ $m2($fi['owed']) }}</b><span>{{ $m2($fi['due_week']) }} due in 7 days</span><em class="tl-go">→</em></a>
 <a class="card stat kpi" href="{{ route('invoices.index') }}"><span>Overdue</span><b>{{ $m2($fi['overdue']) }}</b><span>past the due date</span><em class="tl-go">→</em></a>
 <a class="card stat kpi" href="{{ route('finance.payments') }}"><span>Paid, last 4 weeks</span><b>{{ $m2($fi['paid30']) }}</b><span>supplier payments</span><em class="tl-go">→</em></a>
</div>
@include('partials.charts', ['list' => $fi['charts']])
@endif
<style>
.sec{margin:22px 0 10px;font-size:1.15rem}.charts{display:grid;gap:14px;grid-template-columns:repeat(12,1fr);margin-bottom:6px}.cc{grid-column:span 4;margin-bottom:0;min-width:0}.cc.wide{grid-column:span 8}.cb{position:relative;height:240px}
.cc.empty .cb{display:none}.cc.empty::after{content:"No data yet";color:var(--muted);display:block;padding:70px 0;text-align:center}
@media(max-width:1000px){.cc,.cc.wide{grid-column:span 12}}
</style>
<h2 class="sec" data-label="Operations">Operations</h2>
<div class="grid" style="margin-bottom:14px">
 <a class="card stat kpi" href="{{ route('packages.index') }}"><span>Live configuration</span><b>{{ $live ? 'v'.$live->version : 'none yet' }}</b><span>{{ $live?->published_at?->diffForHumans() }}</span><em class="tl-go">→</em></a>
 @php($auto = \App\Services\AutoPublisher::enabled()) @php($as = \App\Models\Setting::get('auto_publish_status'))
 @if($auto)<a class="card stat kpi" href="{{ route('packages.index') }}"><span>Tills</span><b>{{ $live ? 'v'.$live->version : '—' }}</b><span>@if(($as['ok'] ?? true) === false)<span class="badge bad">Not sent: {{ \Illuminate\Support\Str::limit(implode(' ', $as['problems'] ?? []), 90) }}</span>@else Changes go to the tills automatically @endif</span><em class="tl-go">→</em></a>
 @else  <a class="card stat kpi" href="{{ route('packages.index') }}"><span>Waiting to publish</span><b>{{ $pending->count() }}</b><span>{{ $drafts }} configuration change(s) since the live version</span><em class="tl-go">→</em></a>
 @endif
</div>
<div class="card"><h2>Sites</h2>
<table><tr><th>Site</th><th>Last heard from</th><th>Config</th><th>Status</th></tr>
@forelse($sites as $s)
<tr><td><a href="{{ route('sites.index') }}">{{ $s->name }}</a> <span class="muted">{{ $s->code }}</span></td><td>{{ $s->last_seen_at?->diffForHumans() ?? 'never' }}</td>
<td>{{ $s->active_version ? 'v'.$s->active_version : '—' }}</td>
<td>@if($s->isStale())<span class="badge bad">Not reporting</span>@elseif($live && $s->active_version !== $live->version)<span class="badge warn">Behind v{{ $live->version }}</span>@else<span class="badge ok">In sync</span>@endif</td></tr>
@empty<tr><td colspan="4" class="muted">No sites yet.</td></tr>@endforelse</table></div>
@if($recent->isNotEmpty())<div class="card"><h2>Recent activity</h2><table>@foreach($recent as $a)<tr><td>{{ $a->created_at->diffForHumans() }}</td><td>{{ $a->actor?->name ?? 'system' }}</td><td>{{ $a->action }}</td><td class="muted">{{ $a->entity_type }} {{ $a->entity_id }}</td></tr>@endforeach</table></div>@endif
</div>
@endsection

@push('scripts')
@php($chartLocal = file_exists(public_path('vendor/chartjs/chart.umd.min.js')))
<script src="{{ $chartLocal ? asset('vendor/chartjs/chart.umd.min.js') : 'https://cdn.jsdelivr.net/npm/chart.js@4.4.4/dist/chart.umd.min.js' }}"></script>
<script src="{{ asset('js/bo-chartjs-theme.js') }}"></script>
<script>
(function () {
  var box = document.getElementById('charts');
  if (!box || !window.Chart) { document.querySelectorAll('.charts').forEach(function (x) { x.style.display = 'none'; }); return; }   // no Chart.js: the figures above still show
  var specs = JSON.parse(box.getAttribute('data-json')), cur = box.getAttribute('data-cur'); cur = cur ? cur + ' ' : '';
  var colors = ['#072D59', '#17634a', '#2A8FC4', '#FD6E88', '#B04A64', '#8CC8E8', '#5b6778', '#1A4B8C'];
  Chart.defaults.color = '#5b6778';
  var fmt = {
    money: function (n) { return cur + Number(n).toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 }); },
    num: function (n) { return Number(n).toLocaleString(); },
    pct: function (n) { return Number(n).toLocaleString() + '%'; }
  };
  var grid = { color: 'rgba(24,34,48,.07)' };
  var any = function (a) { return a.some(function (v) { return v > 0; }); };
  specs.forEach(function (s) {
    var el = document.getElementById(s.id); if (!el) return;
    var f = fmt[s.fmt] || fmt.num, sets = s.sets || [{ name: '', values: s.values || [], color: s.color }];
    if (!sets.some(function (x) { return any(x.values); })) { el.closest('.cc').classList.add('empty'); return; }
    var cfg, base = { responsive: true, maintainAspectRatio: false, plugins: { legend: { display: false } } };
    if (s.type === 'doughnut') {
      cfg = { type: 'doughnut', data: { labels: s.labels, datasets: [{ data: s.values, backgroundColor: colors, borderColor: '#fff', borderWidth: 2 }] },
        options: Object.assign(base, { cutout: '60%', plugins: { legend: { display: true, position: 'bottom', labels: { boxWidth: 10, usePointStyle: true } }, tooltip: { callbacks: { label: function (c) { return ' ' + c.label + ': ' + f(c.parsed); } } } } }) };
    } else if (s.type === 'hbar') {
      cfg = { type: 'bar', data: { labels: s.labels, datasets: [{ data: s.values, backgroundColor: s.color || colors[0], borderRadius: 5, maxBarThickness: 22 }] },
        options: Object.assign(base, { indexAxis: 'y', scales: { x: { beginAtZero: true, grid: grid }, y: { grid: { display: false } } }, plugins: { legend: { display: false }, tooltip: { callbacks: { label: function (c) { return ' ' + f(c.parsed.x); } } } } }) };
    } else {
      var multi = s.type === 'multiline';
      cfg = { type: 'line', data: { labels: s.labels, datasets: sets.map(function (x, i) { var c = x.color || colors[i % colors.length]; return { label: x.name, data: x.values, borderColor: c, backgroundColor: multi ? c : c + '1f', fill: !multi, tension: .3, pointRadius: 3 }; }) },
        options: Object.assign(base, { scales: { y: { beginAtZero: true, grid: grid }, x: { grid: { display: false } } }, plugins: { legend: { display: multi, position: 'bottom', labels: { boxWidth: 10, usePointStyle: true } },
          tooltip: { callbacks: { label: function (c) { return ' ' + (c.dataset.label ? c.dataset.label + ': ' : '') + f(c.parsed.y) + (s.tips ? ' · ' + s.tips[c.dataIndex] + ' orders' : ''); } } } } }) };
    }
    var ch = new Chart(el, cfg), card = el.closest('.cc'), ctl = document.createElement('div'); ctl.className = 'ctl';
    if (s.type === 'line' || s.type === 'multiline') { var tb = document.createElement('button'); tb.type = 'button'; tb.title = 'Switch between line and bars'; tb.textContent = '▥'; tb.onclick = function () { ch.config.type = ch.config.type === 'line' ? 'bar' : 'line'; ch.update(); }; ctl.appendChild(tb); }
    var xb = document.createElement('button'); xb.type = 'button'; xb.title = 'Make this chart larger or smaller'; xb.textContent = '⤢'; xb.onclick = function () { card.classList.toggle('full'); window.setTimeout(function () { ch.resize(); }, 50); }; ctl.appendChild(xb); card.appendChild(ctl);
  });
})();

(function () {
  var box = document.getElementById('charts'), nav = document.getElementById('secnav'); if (!box || !nav) return;
  var groups = [], cur = null;
  Array.prototype.slice.call(box.children).forEach(function (el) {
    if (el.tagName === 'H2' && el.classList.contains('sec')) { cur = { name: el.getAttribute('data-label') || el.textContent, els: [] }; groups.push(cur); }
    if (cur) cur.els.push(el);
  });
  if (groups.length < 2) return;
  var all = document.createElement('button'); all.type = 'button'; all.textContent = 'All'; all.className = 'on'; nav.appendChild(all);
  var btns = [all];
  function show(g) { btns.forEach(function (b) { b.classList.toggle('on', b.__g === g); }); groups.forEach(function (x) { x.els.forEach(function (e) { e.style.display = (!g || x === g) ? '' : 'none'; }); }); try { window.dispatchEvent(new Event('resize')); } catch (e) {} }
  all.__g = null; all.onclick = function () { show(null); };
  groups.forEach(function (g) { var b = document.createElement('button'); b.type = 'button'; b.textContent = g.name; b.__g = g; b.onclick = function () { show(g); }; nav.appendChild(b); btns.push(b); });
  nav.hidden = false;
})();
</script>
@endpush
