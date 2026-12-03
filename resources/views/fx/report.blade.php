@extends('layouts.app')
@section('title', 'Sales in the reporting currency')
@section('content')
<h1>Sales in the reporting currency</h1>
<p class="sub">Each sale was converted once, with the rate that held when it closed (or the rate the till used). Reporting currency now: <strong>{{ $rep['reporting'] ?? 'not set' }}</strong>.</p>
@if(session('ok'))<div class="card ok">{{ session('ok') }}</div>@endif
@if($errors->has('form'))<div class="card err">{{ $errors->first('form') }}</div>@endif
<form method="get" class="card"><div class="row" style="gap:12px;flex-wrap:wrap;align-items:end">
<div><label>From</label><input type="date" name="from" value="{{ $from }}"></div><div><label>To</label><input type="date" name="to" value="{{ $to }}"></div>
<div><label>Site</label><select name="site_id"><option value="">All</option>@foreach($sites as $id => $n)<option value="{{ $id }}" {{ (int) request('site_id') === $id ? 'selected' : '' }}>{{ $n }}</option>@endforeach</select></div>
<div><button class="btn">Show</button></div></div></form>
@if($rep['missing'] || $rep['unconverted'])<div class="card warn">{{ $rep['missing'] }} sale(s) have no rate and {{ $rep['unconverted'] }} were never converted in this period. They are left out of the converted totals below.</div>@endif
<div class="card"><table><thead><tr><th>Site</th><th>Currency</th><th class="n">Sales</th><th class="n">Original total</th><th class="n">In {{ $rep['reporting'] }}</th><th class="n">No rate</th><th class="n">Not converted</th><th class="n">Other basis</th></tr></thead><tbody>
@foreach($rep['rows'] as $x)<tr><td>{{ $sites[$x->site_id] ?? $x->site_id }}</td><td>{{ $x->currency }}</td><td class="n">{{ $x->n }}</td><td class="n">{{ number_format($x->total / 100, 2) }}</td><td class="n">{{ number_format($x->converted / 100, 2) }}</td><td class="n">{{ $x->n_missing }}</td><td class="n">{{ $x->n_none }}</td><td class="n">{{ $x->n_other }}</td></tr>@endforeach</tbody>
<tfoot><tr><th colspan="4">Converted total (minor units shown with two decimals)</th><th class="n">{{ number_format($rep['converted_total'] / 100, 2) }}</th><th colspan="3"></th></tr></tfoot></table>
@if($rep['rows']->isEmpty())<p class="muted">No sales in this period.</p>@endif</div>
@if($missing['missing'] || $missing['unconverted'])
<div class="card"><h3 style="margin-top:0">Sales without a rate</h3>
<table class="nodt"><tr><th>Currency</th><th class="n">Sales</th><th>First</th><th>Last</th></tr>@foreach($missing['missing'] as $m)<tr><td>{{ $m->currency }}</td><td class="n">{{ $m->n }}</td><td>{{ $m->first_at }}</td><td>{{ $m->last_at }}</td></tr>@endforeach</table>
<p class="muted">Approve a rate that covers those times, then convert them. {{ $missing['unconverted'] }} closed sales have never been converted.</p>
@if($can)<form method="post" action="{{ route('fx.resolve') }}">@csrf<div class="row" style="gap:12px;flex-wrap:wrap;align-items:end">
<div><label>From</label><input type="date" name="from" value="{{ $from }}" required></div><div><label>To</label><input type="date" name="to" value="{{ $to }}" required></div>
<div style="min-width:260px"><label>Why</label><input type="text" name="reason" maxlength="255" required></div><div><button class="btn primary">Convert now</button></div></div></form>@endif</div>
@endif
@endsection
