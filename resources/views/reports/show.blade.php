@extends('layouts.app')
@section('title', $report['title'])
@section('content')
@php
 $fmt = function ($v, $kind) {
    if ($v === null || $v === '') return '';
    return match ($kind) { 'money' => number_format((float) $v, 2), 'int' => number_format((float) $v), 'qty' => rtrim(rtrim(number_format((float) $v, 3), '0'), '.'), 'pct' => number_format((float) $v, 1).'%', default => $v };
 };
 $kfmt = fn ($k) => $k['kind'] === 'money' ? number_format($k['value'] / 100, 2) : ($k['kind'] === 'int' ? (is_numeric($k['value']) ? rtrim(rtrim(number_format((float) $k['value'], 3), '0'), '.') : $k['value']) : $k['value']);
 $q = $f->query();
@endphp
<style>
.rp{display:grid;grid-template-columns:230px 1fr;gap:18px;align-items:start}@media(max-width:900px){.rp{grid-template-columns:1fr}}
.rp-nav{position:sticky;top:10px}.rp-nav h4{margin:12px 0 4px;font-size:11px;text-transform:uppercase;letter-spacing:.06em;color:var(--muted)}.rp-nav a{display:block;padding:5px 8px;border-radius:6px;color:var(--ink);text-decoration:none;font-size:14px}.rp-nav a.on{background:#e7eefb;font-weight:700}.rp-nav a:hover{background:#f0f3f8}
.kp{border:1px solid var(--line);border-radius:10px;padding:12px 14px;background:var(--panel)}.kp span{display:block;color:var(--muted);font-size:12px}.kp b{display:block;font-size:22px;margin:2px 0}.kp small{color:var(--muted)}.kp.good b{color:var(--ok)}.kp.warn b{color:var(--warn)}
.dl{font-size:12px;font-weight:700;border-radius:99px;padding:1px 7px;margin-left:4px}.dl.up{background:#dcf3e8;color:var(--ok)}.dl.down{background:#fbe1dd;color:var(--bad)}
.chs{display:grid;grid-template-columns:repeat(auto-fit,minmax(340px,1fr));gap:14px}.ch{border:1px solid var(--line);border-radius:10px;padding:12px;background:var(--panel)}.ch h3{margin:0 0 8px;font-size:14px;display:flex;justify-content:space-between;align-items:center}.ch canvas{max-height:300px}
.presets a{font-size:12px;margin-right:8px}.rt{overflow:auto}.rt td.n,.rt th.n{text-align:right;white-space:nowrap}.rt tr.tot td{font-weight:700;border-top:2px solid var(--line)}
@media print{.rp-nav,.noprint,.side,.bar{display:none!important}.rp{display:block}.ch{break-inside:avoid}}
</style>
<div class="row noprint" style="align-items:center"><div><h1>{{ $report['title'] }}</h1><p class="sub">{{ $report['blurb'] }}</p></div>
 <div style="flex:0 0 auto;display:flex;gap:6px;flex-wrap:wrap">
  @if(auth()->user()->allows('sales.export'))<a class="btn" href="{{ route('reports.export', [$report['key'], 'csv']) . '?' . http_build_query($q) }}">CSV</a>@if($excel)<a class="btn" href="{{ route('reports.export', [$report['key'], 'xlsx']) . '?' . http_build_query($q) }}">Excel</a>@endif @endif
  <button class="btn" type="button" onclick="window.print()">Print / PDF</button>
 </div></div>
<div class="rp">
 <nav class="rp-nav card noprint">
  @foreach($groups as $gk => $gl)@php($items = collect($catalog)->filter(fn ($c) => $c[0] === $gk))@if($items->isNotEmpty())<h4>{{ $gl }}</h4>@foreach($items as $k => $c)<a class="{{ $report['key'] === $k ? 'on' : '' }}" href="{{ route('reports.show', $k) }}?{{ http_build_query(array_diff_key($q, ['by' => 1])) }}">{{ $c[1] }}</a>@endforeach @endif @endforeach
  @if($posOnly)<h4>Only on the till</h4><p style="font-size:12px;color:var(--muted);margin:0">@foreach($posOnly as $p){{ $p }}@if(! $loop->last), @endif @endforeach — not sent to the back office.</p>@endif
 </nav>
 <div>
  <form class="card noprint" method="get" action="{{ route('reports.show', $report['key']) }}">
   <div class="row">
    <div><label>From</label><input type="date" name="from" value="{{ $f->from }}"></div><div><label>To</label><input type="date" name="to" value="{{ $f->to }}"></div>
    <div><label>Site</label><select name="site_id"><option value="">All my sites</option>@foreach($sites as $s)<option value="{{ $s->id }}" {{ $f->siteId == $s->id ? 'selected' : '' }}>{{ $s->name }}</option>@endforeach</select></div>
    <div><label>Currency</label><select name="currency">@forelse($f->currencies as $c)<option {{ $c === $f->currency ? 'selected' : '' }}>{{ $c }}</option>@empty<option>{{ $f->currency }}</option>@endforelse</select></div>
    @foreach($report['options'] as $op)<div><label>{{ $op['label'] }}</label><select name="{{ $op['name'] }}">@foreach($op['choices'] as $v => $l)<option value="{{ $v }}" {{ ($report['chosen'][$op['name']] ?? '') === $v ? 'selected' : '' }}>{{ $l }}</option>@endforeach</select></div>@endforeach
    <div><label class="check"><input type="hidden" name="compare" value="0"><input type="checkbox" name="compare" value="1" {{ $f->compare ? 'checked' : '' }}>Compare with previous period</label></div>
    <button class="btn primary">Show</button>
   </div>
   <p class="presets" style="margin:8px 0 0">@foreach($presets as $l => [$a, $b])<a href="{{ route('reports.show', $report['key']) }}?{{ http_build_query(['from' => $a, 'to' => $b] + $q) }}">{{ $l }}</a>@endforeach</p>
  </form>
  <p class="sub" style="margin-top:0">{{ $report['scope']['label'] }}</p>
  @if($report['empty'])<div class="card">No sales or activity in this period for these sites and this currency. Try a wider range.</div>@else
  @if($report['kpis'])<div class="grid" style="margin-bottom:14px">@foreach($report['kpis'] as $k)<div class="kp {{ $k['tone'] }}"><span>{{ $k['label'] }}</span><b>{{ $kfmt($k) }}@if($k['delta'] !== null)<span class="dl {{ $k['delta'] >= 0 ? 'up' : 'down' }}" style="display:inline">{{ $k['delta'] >= 0 ? '▲' : '▼' }} {{ abs($k['delta']) }}%</span>@endif</b>@if($k['hint'])<small>{{ $k['hint'] }}</small>@endif</div>@endforeach</div>@endif
  @if($report['charts'])<div class="chs" style="margin-bottom:14px">@foreach($report['charts'] as $c)<div class="ch"><h3>{{ $c['title'] }}<button type="button" class="btn sm noprint" data-png="{{ $c['id'] }}">PNG</button></h3><canvas id="ch-{{ $c['id'] }}"></canvas></div>@endforeach</div>@endif
  @foreach($report['tables'] as $t)
  <div class="card rt"><h2 style="margin-top:0">{{ $t['title'] }}</h2>
   <table class="plain"><thead><tr>@foreach($t['columns'] as $c)<th class="{{ in_array($c['type'], ['money','int','qty','pct']) ? 'n' : '' }}">{{ $c['label'] }}</th>@endforeach</tr></thead><tbody>
   @forelse($t['rows'] as $row)<tr>@foreach($t['columns'] as $c)<td class="{{ in_array($c['type'], ['money','int','qty','pct']) ? 'n' : '' }}" @if(str_starts_with($c['key'], 'h') && $c['type'] === 'money' && ($row[$c['key']] ?? 0) > 0) data-heat="{{ $row[$c['key']] }}" @endif>{{ $fmt($row[$c['key']] ?? '', $c['type']) }}</td>@endforeach</tr>@empty<tr><td colspan="{{ count($t['columns']) }}" class="muted">Nothing in this period.</td></tr>@endforelse
   @if($t['totals'])<tr class="tot">@foreach($t['columns'] as $c)<td class="{{ in_array($c['type'], ['money','int','qty','pct']) ? 'n' : '' }}">{{ $fmt($t['totals'][$c['key']] ?? '', $c['type']) }}</td>@endforeach</tr>@endif
   </tbody></table>@if($t['note'])<p class="muted" style="font-size:12px">{{ $t['note'] }}</p>@endif</div>
  @endforeach
  @foreach($report['notes'] as $n)<p class="muted" style="font-size:12px">{{ $n }}</p>@endforeach
  @endif
 </div>
</div>
@endsection
@push('scripts')
@php($chartLocal = file_exists(public_path('vendor/chartjs/chart.umd.min.js')))
<script src="{{ $chartLocal ? asset('vendor/chartjs/chart.umd.min.js') : 'https://cdn.jsdelivr.net/npm/chart.js@4.4.4/dist/chart.umd.min.js' }}"></script>
<script src="{{ asset('js/bo-chartjs-theme.js') }}"></script>
<script>
(function () {
  var data = @json($report['charts']);
  var cur = @json($report['currency']);
  var pal = ['#072D59', '#1f9d6b', '#e0912b', '#c2410c', '#7c3aed', '#2A8FC4', '#be185d', '#64748b', '#65a30d', '#b45309'];
  var made = {};
  document.querySelectorAll('td[data-heat]').forEach(function (td, _, all) {
    if (!window._heatMax) { window._heatMax = Math.max.apply(null, Array.prototype.map.call(all, function (x) { return +x.dataset.heat; })) || 1; }
    td.style.background = 'rgba(47,111,219,' + (0.08 + 0.7 * (+td.dataset.heat / window._heatMax)).toFixed(2) + ')';
  });
  if (typeof Chart === 'undefined') { document.querySelectorAll('.ch canvas').forEach(function (c) { c.outerHTML = '<p class="muted">Charts need Chart.js (not reachable). The tables below hold the same figures.</p>'; }); return; }
  var fm = function (v) { return Number(v).toLocaleString(undefined, { maximumFractionDigits: 2 }); };
  data.forEach(function (c) {
    var el = document.getElementById('ch-' + c.id); if (!el) return;
    var round = c.type === 'doughnut';
    var ds = c.series.map(function (s, i) {
      var colour = pal[i % pal.length];
      return { label: s.name, data: s.data, borderColor: round ? '#fff' : colour, backgroundColor: round ? s.data.map(function (_, j) { return pal[j % pal.length]; }) : (c.type === 'line' ? colour + '33' : colour), borderDash: s.dashed ? [6, 4] : [], tension: .25, fill: false, pointRadius: c.labels.length > 40 ? 0 : 3 };
    });
    made[c.id] = new Chart(el, { type: round ? 'doughnut' : c.type, data: { labels: c.labels, datasets: ds }, options: {
      indexAxis: c.horizontal ? 'y' : 'x', responsive: true, maintainAspectRatio: true,
      plugins: { legend: { display: round || ds.length > 1, position: 'bottom' }, tooltip: { callbacks: { label: function (x) { var v = round ? x.raw : (c.horizontal ? x.parsed.x : x.parsed.y); return (x.dataset.label ? x.dataset.label + ': ' : (round ? x.label + ': ' : '')) + fm(v) + (c.money ? ' ' + cur : ''); } } } },
      scales: round ? {} : { x: { stacked: !!c.stacked, ticks: { maxRotation: 60, autoSkip: true } }, y: { stacked: !!c.stacked, beginAtZero: true } } } });
  });
  document.querySelectorAll('[data-png]').forEach(function (b) {
    b.addEventListener('click', function () {
      var ch = made[b.dataset.png]; if (!ch) return;
      var a = document.createElement('a'); a.href = ch.toBase64Image('image/png', 1); a.download = 'chart-' + b.dataset.png + '.png'; a.click();
    });
  });
})();
</script>
@endpush
