@extends('layouts.app')
@section('title', 'Menu engineering')
@section('content')
@php
  $mn = fn ($c) => $c === null ? '—' : number_format($c / 100, 2);
  $meta = ['star' => ['Stars', 'Popular and profitable', 'c4'], 'plowhorse' => ['Plowhorses', 'Popular, low margin', 'c3'], 'puzzle' => ['Puzzles', 'Profitable, not popular', 'c1'], 'dog' => ['Dogs', 'Neither popular nor profitable', 'c0']];
@endphp
<div class="hr">
<div class="hr-head"><div><h1>Menu engineering</h1><p class="sub">Every dish sold in the period, sorted by how popular it is and how much each sale contributes. Popular means at least 70% of an even share of units sold; profitable means a margin per unit at or above the menu's average. Margin uses what each dish really sold for and today's recipe cost.</p></div>
<div class="hr-tools"><form method="get"><input type="date" name="from" value="{{ $from }}"><input type="date" name="to" value="{{ $to }}"><select name="site"><option value="">All sites</option>@foreach($sites as $s)<option value="{{ $s->id }}" {{ $site === $s->id ? 'selected' : '' }}>{{ $s->name }}</option>@endforeach</select><button class="btn">Show</button></form></div></div>
@include('costing._nav')
<div class="tiles">
@foreach($meta as $k => [$t, $d, $c])<a class="tile" href="#grp-{{ $k }}" data-cls="{{ $k }}"><span class="tl-l">{{ $d }}</span><span class="tl-v">{{ $m['counts'][$k] }} {{ strtolower($t) }}</span><span class="tl-s">{{ \App\Services\RecipeCostingService::ADVICE[$k] }}</span></a>@endforeach
</div>
@if(! $m['items'])<div class="card muted">No costed dishes were sold in this period. A dish needs a complete recipe and closed sales.</div>@else
<div class="stats">
<div class="stat"><small>Dishes placed</small><b>{{ $m['totals']['items'] }}</b></div><div class="stat"><small>Units sold</small><b>{{ number_format($m['totals']['units']) }}</b></div>
<div class="stat"><small>Average margin per unit</small><b>{{ $mn($m['totals']['avg_cm_cents']) }}</b><em>the profitability line</em></div>
<div class="stat"><small>Popularity line</small><b>{{ $m['totals']['pop_bar_pct'] }}%</b><em>share of units</em></div>
<div class="stat"><small>Total contribution</small><b>{{ $mn($m['totals']['cm_total_cents']) }}</b></div></div>
<div class="card"><h3 style="margin-top:0">Popularity and profitability</h3><div style="height:380px"><canvas id="me"></canvas></div><p class="muted">Each dot is a dish; the dashed lines are the two thresholds. Hover for the name; click a quadrant tile above to filter the list.</p></div>
<div class="legend" style="gap:8px"><div class="seg2" id="flt"><button type="button" class="on" data-c="">All</button>@foreach($meta as $k => [$t])<button type="button" data-c="{{ $k }}">{{ $t }}</button>@endforeach</div></div>
<div class="rows" id="list">
<div class="rowcard head" style="grid-template-columns:2fr .8fr .8fr .8fr .8fr .9fr 2.2fr"><span>Dish</span><span>Sold</span><span>Mix</span><span>Price (net)</span><span>Cost</span><span>Margin</span><span>Class</span></div>
@foreach($m['items'] as $i)<div class="rowcard" data-cls="{{ $i['class'] }}" style="grid-template-columns:2fr .8fr .8fr .8fr .8fr .9fr 2.2fr">
<div class="t"><b>{{ $i['name'] }}{{ $i['size'] ? ' · '.$i['size'] : '' }}</b><small>food cost {{ $i['food_cost_pct'] }}%</small></div>
<div>{{ $i['qty'] + 0 }}</div><div>{{ $i['mix_pct'] }}%</div><div>{{ $mn($i['price_cents']) }}</div><div>{{ $mn($i['cost_cents']) }}</div><div><b>{{ $mn($i['cm_cents']) }}</b></div>
<div><span class="st {{ ['star' => 'ok', 'plowhorse' => 'warn', 'puzzle' => 'info', 'dog' => 'bad'][$i['class']] }}">{{ ucfirst($i['class']) }}</span><small class="muted" style="display:block;margin-top:4px">{{ $i['advice'] }}</small></div></div>@endforeach
</div>
@php
$pts = collect($m['items'])->map(function ($i) {
    $label = $i['name'] . ($i['size'] ? ' [' . $i['size'] . ']' : '');
    return ['x' => $i['mix_pct'], 'y' => round($i['cm_cents'] / 100, 2), 'n' => $label, 'c' => $i['class']];
})->values()->all();
@endphp
<script src="https://cdnjs.cloudflare.com/ajax/libs/Chart.js/4.4.1/chart.umd.min.js"></script>
<script src="{{ asset('js/bo-chartjs-theme.js') }}"></script>
<script>
(function () {
  var pts = @json($pts);
  var col = { star: '#3FB37F', plowhorse: '#F2A25C', puzzle: '#4FB3E8', dog: '#FD6E88' };
  var bar = {{ $m['totals']['pop_bar_pct'] }}, avg = {{ round($m['totals']['avg_cm_cents'] / 100, 2) }};
  var lines = { id: 'lines', afterDraw: function (c) { var x = c.scales.x, y = c.scales.y, g = c.ctx; g.save(); g.setLineDash([6, 5]); g.strokeStyle = '#9CB4C6';
    g.beginPath(); g.moveTo(x.getPixelForValue(bar), y.top); g.lineTo(x.getPixelForValue(bar), y.bottom); g.moveTo(x.left, y.getPixelForValue(avg)); g.lineTo(x.right, y.getPixelForValue(avg)); g.stroke(); g.restore(); } };
  if (window.Chart) new Chart(document.getElementById('me'), { type: 'scatter', plugins: [lines], data: { datasets: [{ data: pts, pointRadius: 7, pointHoverRadius: 9, backgroundColor: pts.map(function (p) { return col[p.c]; }) }] },
    options: { maintainAspectRatio: false, plugins: { legend: { display: false }, tooltip: { callbacks: { label: function (c) { var p = c.raw; return p.n + ': ' + p.x + '% of units, margin ' + p.y; } } } }, scales: { x: { title: { display: true, text: 'Popularity (share of units sold, %)' } }, y: { title: { display: true, text: 'Margin per unit' } } } } });
  function show(c) { document.querySelectorAll('#flt button').forEach(function (b) { b.classList.toggle('on', b.dataset.c === c); }); document.querySelectorAll('#list .rowcard[data-cls]').forEach(function (r) { r.style.display = !c || r.dataset.cls === c ? '' : 'none'; }); }
  document.querySelectorAll('#flt button').forEach(function (b) { b.onclick = function () { show(b.dataset.c); }; });
  document.querySelectorAll('.tile[data-cls]').forEach(function (t) { t.onclick = function (e) { e.preventDefault(); show(t.dataset.cls); document.getElementById('list').scrollIntoView({ behavior: 'smooth' }); }; });
})();
</script>
@endif
</div>
@endsection
