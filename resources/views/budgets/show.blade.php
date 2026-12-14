@extends('layouts.app')
@section('title', $budget->name)
@section('content')
@php
$u = auth()->user();
$m = fn ($c) => number_format($c / 100, 2);
$locked = $budget->status !== 'draft';
$tabs = ['grid' => 'Budget', 'variance' => 'Against actual'] + ($budget->kind === 'operating' ? ['forecast' => 'Forecast', 'whatif' => 'What-if'] : []);
@endphp
<h1>{{ $budget->name }}</h1>
<p class="sub">{{ $kinds[$budget->kind] }} {{ $budget->fiscal_year }} · {{ $budget->site_id ? \App\Models\Site::find($budget->site_id)?->name : 'Whole business' }} · {{ $locked ? 'Approved, version '.$budget->version : 'Draft, version '.$budget->version }}</p>
@if(session('ok'))<p class="ok">{{ session('ok') }}</p>@endif
@if($errors->any())<div class="card err">{{ $errors->first() }}</div>@endif
<p>@foreach($tabs as $k => $l)<a class="btn {{ $tab === $k ? 'primary' : '' }}" href="{{ route('budgets.show', ['budget' => $budget, 'tab' => $k]) }}">{{ $l }}</a> @endforeach
<a class="btn" href="{{ route('budgets.index') }}">All budgets</a></p>

@if($tab === 'grid')
@if($locked)
<div class="card"><p>This budget is approved and locked.</p>
@if($u->allows('accounting.manage'))<form method="post" action="{{ route('budgets.revise', $budget) }}" style="display:flex;gap:6px">@csrf<input name="reason" placeholder="Why revise it?" required><button class="btn">Revise</button></form>@endif</div>
@elseif($u->allows('accounting.post'))
<form method="post" action="{{ route('budgets.generate', $budget) }}" class="card">@csrf
<div class="row" style="gap:12px;align-items:end;flex-wrap:wrap"><div><label>Start from the actuals of</label><input type="number" name="base_year" value="{{ $budget->fiscal_year - 1 }}" style="width:90px"></div>
<div><label>Add / take off %</label><input type="number" step="0.1" name="uplift" value="0" style="width:90px"></div><div><button class="btn" onclick="return confirm('This replaces the figures below.')">Fill from actuals</button></div></div></form>
@endif
@php($rowsOut = old('rows') ?: $rows)
<form method="post" action="{{ route('budgets.grid', $budget) }}" class="card" style="overflow:auto">@csrf @method('PUT')
<table id="grid"><thead><tr><th>Account</th>@if($budget->kind === 'operating')<th>Department</th>@endif @foreach(range(1, 12) as $i)<th class="r">{{ date('M', mktime(0, 0, 0, $i, 1)) }}</th>@endforeach<th class="r">Year</th></tr></thead><tbody id="gb">
@foreach($rowsOut as $n => $r)
<tr><td><select name="rows[{{ $n }}][account]" @disabled($locked)><option value=""></option>@foreach($accounts as $a)<option value="{{ $a->id }}" {{ (int) $r['account'] === $a->id ? 'selected' : '' }}>{{ $a->code }} {{ $a->name }}</option>@endforeach</select></td>
@if($budget->kind === 'operating')<td><select name="rows[{{ $n }}][department]" @disabled($locked)><option value="">All</option>@foreach($departments as $d)<option value="{{ $d->id }}" {{ (string) ($r['department'] ?? '') === (string) $d->id ? 'selected' : '' }}>{{ $d->name }}</option>@endforeach</select></td>@endif
@foreach(range(1, 12) as $i)<td><input class="mv" style="width:78px;text-align:right" name="rows[{{ $n }}][months][{{ $i }}]" value="{{ $r['months'][$i] ?? '' }}" @readonly($locked)></td>@endforeach<td class="r rt"></td></tr>
@endforeach</tbody></table>
@if(! $locked && $u->allows('accounting.post'))<p class="mt"><button type="button" class="btn" id="add">Add a row</button> <button class="btn primary">Save budget</button></p>@endif</form>
@if(! $locked && $u->allows('accounting.manage'))<form method="post" action="{{ route('budgets.approve', $budget) }}">@csrf<button class="btn" onclick="return confirm('Approve and lock this budget?')">Approve (by someone other than the author)</button></form>@endif
@php($tpl = ['accounts' => $accounts->map(fn ($a) => ['id' => $a->id, 'l' => $a->code.' '.$a->name])->values()->all(), 'depts' => $departments->map(fn ($d) => ['id' => $d->id, 'l' => $d->name])->values()->all(), 'ops' => $budget->kind === 'operating'])
<script>
(function () {
  var t = @json($tpl), gb = document.getElementById('gb');
  function sum(tr) { var s = 0; tr.querySelectorAll('.mv').forEach(function (i) { var v = parseFloat(i.value); if (!isNaN(v)) s += v; }); tr.querySelector('.rt').textContent = s.toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 }); }
  gb.querySelectorAll('tr').forEach(sum);
  gb.addEventListener('input', function (e) { if (e.target.classList.contains('mv')) sum(e.target.closest('tr')); });
  var add = document.getElementById('add');
  if (add) add.addEventListener('click', function () {
    var n = gb.querySelectorAll('tr').length, h = '<td><select name="rows[' + n + '][account]"><option value=""></option>' + t.accounts.map(function (a) { return '<option value="' + a.id + '">' + a.l.replace(/</g, '&lt;') + '</option>'; }).join('') + '</select></td>';
    if (t.ops) h += '<td><select name="rows[' + n + '][department]"><option value="">All</option>' + t.depts.map(function (d) { return '<option value="' + d.id + '">' + d.l.replace(/</g, '&lt;') + '</option>'; }).join('') + '</select></td>';
    for (var i = 1; i <= 12; i++) h += '<td><input class="mv" style="width:78px;text-align:right" name="rows[' + n + '][months][' + i + ']"></td>';
    var tr = document.createElement('tr'); tr.innerHTML = h + '<td class="r rt"></td>'; gb.appendChild(tr);
  });
})();
</script>

@elseif($tab === 'variance')
@php
$rowsV = $v['rows'];
$tot = ['b' => 0, 'a' => 0];
foreach ($rowsV as $x) { if ($x['type'] === 'revenue') { $tot['b'] += $x['budget_ytd']; $tot['a'] += $x['actual_ytd']; } }
$top = collect($rowsV)->sortBy('variance')->take(5)->values();
@endphp
<form method="get" class="row" style="gap:8px;align-items:end"><input type="hidden" name="tab" value="variance"><div><label>Up to month</label><input type="month" name="upto" value="{{ $v['upto'] }}"></div><button class="btn">Show</button></form>
<p class="sub">Favourable variance is positive: revenue above budget, or costs below it. Actuals are posted journals only{{ $budget->kind === 'capex' ? ' (capital spent on asset accounts)' : '' }}.</p>
<div class="card" style="overflow:auto"><table><thead><tr><th>Account</th><th>Department</th><th class="r">Budget to date</th><th class="r">Actual to date</th><th class="r">Variance</th><th class="r">%</th><th class="r">Budget for year</th><th class="r">Year used</th></tr></thead><tbody>
@foreach($rowsV as $x)<tr><td>{{ $x['account'] }}</td><td>{{ $x['department'] }}</td><td class="r">{{ $m($x['budget_ytd']) }}</td><td class="r">{{ $m($x['actual_ytd']) }}</td><td class="r" style="color:{{ $x['variance'] < 0 ? '#c0334f' : 'inherit' }}">{{ $m($x['variance']) }}</td><td class="r">{{ $x['variance_pct'] === null ? '' : $x['variance_pct'].'%' }}</td><td class="r">{{ $m($x['budget_year']) }}</td><td class="r">{{ $x['used_pct'] === null ? '' : $x['used_pct'].'%' }}</td></tr>@endforeach</tbody></table>
@if(empty($rowsV))<p class="muted">Nothing budgeted or posted yet.</p>@endif</div>

@else
@php
$mons = array_map(fn ($k) => date('M', mktime(0, 0, 0, (int) substr($k, 5, 2), 1)), $f['months']);
$series = $tab === 'whatif'
  ? ['base' => array_map(fn ($k) => round($w['months'][$k]['base'] / 100, 2), $f['months']), 'scenario' => array_map(fn ($k) => round($w['months'][$k]['scenario'] / 100, 2), $f['months'])]
  : ['profit' => array_map(fn ($k) => round($f['profit'][$k] / 100, 2), $f['months']), 'cash' => array_map(fn ($k) => round($f['cash'][$k] / 100, 2), $f['months'])];
$chart = ['labels' => $mons, 'series' => $series, 'what' => $tab];
@endphp
<form method="get" class="row" style="gap:10px;align-items:end;flex-wrap:wrap"><input type="hidden" name="tab" value="{{ $tab }}">
<div><label>Method for the months to come</label><select name="method">@foreach($methods as $k => $l)<option value="{{ $k }}" {{ $f['method'] === $k ? 'selected' : '' }}>{{ $l }}</option>@endforeach</select></div>
<div><label>Growth % (last-year method)</label><input type="number" step="0.1" name="growth" value="{{ $growth }}" style="width:90px"></div>
@if($tab === 'whatif')@foreach($buckets as $k => $l)<div><label>{{ $l }} %</label><input type="number" step="0.1" name="adj[{{ $k }}]" value="{{ $adj[$k] ?? 0 }}" style="width:80px"></div>@endforeach @endif
<button class="btn">Show</button></form>
<div class="card" style="height:260px;margin-top:10px"><canvas id="fc"></canvas></div>
<p class="sub">Months up to {{ $f['actual_through'] ? $f['actual_through'] : 'none' }} are actuals; the rest is projected.{{ $tab === 'forecast' ? ' Cash is opening cash plus each month\'s projected profit, a rough guide that ignores timing of receipts, stock and tax.' : '' }}</p>
@if($tab === 'forecast')
<div class="card" style="overflow:auto"><table><thead><tr><th></th>@foreach($mons as $x)<th class="r">{{ $x }}</th>@endforeach<th class="r">Year</th></tr></thead><tbody>
@foreach($buckets as $k => $l)<tr><td>{{ $l }}</td>@foreach($f['months'] as $mo)<td class="r">{{ $m($f['buckets'][$k][$mo]) }}</td>@endforeach<td class="r">{{ $m(array_sum($f['buckets'][$k])) }}</td></tr>@endforeach
<tr><th>Profit</th>@foreach($f['months'] as $mo)<th class="r">{{ $m($f['profit'][$mo]) }}</th>@endforeach<th class="r">{{ $m(array_sum($f['profit'])) }}</th></tr>
<tr><td>Cash at month end (opening {{ $m($f['opening_cash']) }})</td>@foreach($f['months'] as $mo)<td class="r">{{ $m($f['cash'][$mo]) }}</td>@endforeach<td></td></tr></tbody></table></div>
@else
<div class="card"><table><thead><tr><th></th><th class="r">Forecast</th><th class="r">Scenario</th><th class="r">Change</th></tr></thead><tbody>
@foreach($buckets as $k => $l)<tr><td>{{ $l }}</td><td class="r">{{ $m($w['base'][$k]) }}</td><td class="r">{{ $m($w['scenario'][$k]) }}</td><td class="r">{{ $m($w['scenario'][$k] - $w['base'][$k]) }}</td></tr>@endforeach
<tr><th>Profit</th><th class="r">{{ $m($w['base']['profit']) }}</th><th class="r">{{ $m($w['scenario']['profit']) }}</th><th class="r">{{ $m($w['scenario']['profit'] - $w['base']['profit']) }}</th></tr></tbody></table>
<p class="muted">Percentages apply only to the months still to come.</p></div>
@if($u->allows('accounting.post'))<form method="post" action="{{ route('budgets.scenario', $budget) }}" class="card">@csrf
@foreach($buckets as $k => $l)<input type="hidden" name="adj[{{ $k }}]" value="{{ $adj[$k] ?? 0 }}">@endforeach
<div class="row" style="gap:8px;align-items:end"><div><label>Save these changes as a scenario</label><input name="name" maxlength="80" required></div><button class="btn">Save</button></div></form>@endif
@if($scenarios->isNotEmpty())<p>Saved scenarios: @foreach($scenarios as $sc)<a class="btn" href="{{ route('budgets.show', ['budget' => $budget, 'tab' => 'whatif', 'method' => $f['method'], 'growth' => $growth, 'scenario' => $sc->id]) }}">{{ $sc->name }}</a> @endforeach</p>@endif
@endif
<script src="https://cdnjs.cloudflare.com/ajax/libs/Chart.js/4.4.1/chart.umd.min.js"></script>
<script src="{{ asset('js/bo-chartjs-theme.js') }}"></script>
<script>
(function () {
  if (!window.Chart) return;
  var c = @json($chart), ds = c.what === 'whatif'
    ? [{ label: 'Forecast profit', data: c.series.base, borderColor: '#2A8FC4', tension: .25 }, { label: 'Scenario profit', data: c.series.scenario, borderColor: '#FD6E88', borderDash: [5, 4], tension: .25 }]
    : [{ label: 'Profit', data: c.series.profit, type: 'bar', backgroundColor: '#2A8FC4' }, { label: 'Cash at month end', data: c.series.cash, borderColor: '#FD6E88', tension: .25 }];
  new Chart(document.getElementById('fc'), { type: 'line', data: { labels: c.labels, datasets: ds }, options: { maintainAspectRatio: false, plugins: { legend: { position: 'bottom' } } } });
})();
</script>
@endif
@endsection
