@extends('layouts.app')
@section('title', $meta[0])
@section('content')
@php($m = fn($c) => number_format($c/100, 2))
<h1>{{ $meta[0] }}</h1>
<p class="sub">{{ $meta[1] }}</p>
@if($errors->has('form'))<div class="card err">{{ $errors->first('form') }}</div>@endif
@if($type !== 'checks')
<form method="get" class="card"><div class="row" style="gap:12px;flex-wrap:wrap;align-items:end">
@if($type === 'ledger')<div><label>Account</label><select name="account"><option value="">Choose…</option>@foreach($accounts as $a)<option value="{{ $a->id }}" {{ (string) $account === (string) $a->id ? 'selected' : '' }}>{{ $a->code }} {{ $a->name }}</option>@endforeach</select></div>@endif
@if(in_array($type, ['ledger', 'profit_loss', 'cash_flow']))<div><label>From</label><input type="date" name="from" value="{{ $from }}"></div>@endif
<div><label>{{ in_array($type, ['trial_balance', 'balance_sheet']) ? 'As at' : 'To' }}</label><input type="date" name="to" value="{{ $to }}"></div>
<div><label>Site</label><select name="site"><option value="">All</option>@foreach($sites as $s)<option value="{{ $s->id }}" {{ (int) $site === $s->id ? 'selected' : '' }}>{{ $s->name }}</option>@endforeach</select></div>
<div><button class="btn">Show</button> @if($res)<a class="btn" href="{{ request()->fullUrlWithQuery(['csv' => 1]) }}">CSV</a>@endif</div></div></form>
@endif
@if($res && $type === 'profit_loss')@php($t = $res['totals'])<div class="chart-row">
@include('partials.chart', ['title' => 'Where the money went', 'type' => 'bar', 'labels' => ['Revenue', 'Cost of sales', 'Gross profit', 'Staff', 'Operating', 'Net profit'], 'values' => [$t['revenue'] / 100, $t['cogs'] / 100, $t['gross'] / 100, $t['staff'] / 100, $t['opex'] / 100, $t['net'] / 100], 'fmt' => 'money'])
@include('partials.chart', ['title' => 'Costs by kind', 'type' => 'donut', 'labels' => ['Cost of sales', 'Staff', 'Operating', 'Depreciation', 'Finance', 'Tax'], 'values' => [$t['cogs'] / 100, $t['staff'] / 100, $t['opex'] / 100, $t['depr'] / 100, $t['finance'] / 100, $t['tax'] / 100], 'fmt' => 'money'])
</div>@endif
@if($res === null)<div class="card"><p class="muted">Choose an account to see its postings.</p></div>
@elseif($type === 'trial_balance')
<div class="card"><table><thead><tr><th>Code</th><th>Account</th><th class="n">Debit</th><th class="n">Credit</th></tr></thead><tbody>
@foreach($res['rows'] as $r)<tr><td>{{ $r['code'] }}</td><td><a href="{{ route('accounting.report', ['type' => 'ledger', 'account' => $r['id'], 'to' => $res['as_of'], 'from' => '2000-01-01']) }}">{{ $r['name'] }}</a></td><td class="n">{{ $r['debit'] ? $m($r['debit']) : '' }}</td><td class="n">{{ $r['credit'] ? $m($r['credit']) : '' }}</td></tr>@endforeach
<tr><th colspan="2">Total</th><th class="n">{{ $m($res['debit']) }}</th><th class="n">{{ $m($res['credit']) }}</th></tr></tbody></table>
<p class="{{ $res['balanced'] ? 'muted' : 'err' }} mt">@if($res['balanced'])Debits equal credits.@elseif($res['filtered'])For one site the two sides need not match: an entry can span sites.@else Debits and credits differ by {{ $m(abs($res['debit'] - $res['credit'])) }}. Please report this.@endif</p></div>
@elseif($type === 'ledger')
<div class="card"><h3 style="margin-top:0">{{ $res['account']->code }} {{ $res['account']->name }}</h3><table><thead><tr><th>Date</th><th>Entry</th><th>Description</th><th class="n">Debit</th><th class="n">Credit</th><th class="n">Balance</th></tr></thead><tbody>
<tr><td>{{ $res['from'] }}</td><td></td><td>Opening balance</td><td></td><td></td><td class="n">{{ $m($res['opening']) }}</td></tr>
@foreach($res['rows'] as $r)<tr><td>{{ $r['date'] }}</td><td><a href="{{ route('accounting.show', $r['entry']) }}">{{ $r['number'] }}</a></td><td>{{ $r['description'] }}</td><td class="n">{{ $r['debit'] ? $m($r['debit']) : '' }}</td><td class="n">{{ $r['credit'] ? $m($r['credit']) : '' }}</td><td class="n">{{ $m($r['balance']) }}</td></tr>@endforeach</tbody></table></div>
@elseif($type === 'profit_loss')
<div class="card"><table class="nodt">
@foreach($res['sections'] as $k => [$label, $rows])<tr><th colspan="2">{{ $label }}</th></tr>@foreach($rows as $r)<tr><td>{{ $r['code'] }} {{ $r['name'] }}</td><td class="n">{{ $m($r['amount']) }}</td></tr>@endforeach
<tr><td><strong>Total {{ strtolower($label) }}</strong></td><td class="n"><strong>{{ $m($res['totals'][$k]) }}</strong></td></tr>
@if($k === 'cogs')<tr><td><strong>Gross profit</strong></td><td class="n"><strong>{{ $m($res['totals']['gross']) }}</strong></td></tr>@endif @endforeach
<tr><th>Net profit</th><th class="n">{{ $m($res['totals']['net']) }}</th></tr></table></div>
@elseif($type === 'balance_sheet')
<div class="card"><table class="nodt">
@foreach($res['sections'] as $k => [$label, $rows])<tr><th colspan="2">{{ $label }}</th></tr>@foreach($rows as $r)<tr><td>{{ trim($r['code'].' '.$r['name']) }}</td><td class="n">{{ $m($r['amount']) }}</td></tr>@endforeach
<tr><td><strong>Total {{ strtolower($label) }}</strong></td><td class="n"><strong>{{ $m(array_sum(array_column($rows, 'amount'))) }}</strong></td></tr>@endforeach</table>
<p class="{{ $res['balanced'] ? 'muted' : 'err' }} mt">{{ $res['balanced'] ? 'Assets equal liabilities plus equity.' : 'Assets and liabilities plus equity differ. For one site this can happen when entries span sites.' }}</p></div>
@elseif($type === 'cash_flow')
<div class="card"><table class="nodt"><tr><td>Opening cash</td><td class="n">{{ $m($res['opening']) }}</td></tr>
@foreach($res['sections'] as [$label, $rows])<tr><th colspan="2">{{ $label }}</th></tr>@foreach($rows as $r)<tr><td>{{ $r['name'] }}</td><td class="n">{{ $m($r['amount']) }}</td></tr>@endforeach
<tr><td><strong>Net cash from {{ strtolower($label) }}</strong></td><td class="n"><strong>{{ $m(array_sum(array_column($rows, 'amount'))) }}</strong></td></tr>@endforeach
<tr><td>Net change in cash</td><td class="n">{{ $m($res['net']) }}</td></tr><tr><th>Closing cash</th><th class="n">{{ $m($res['closing']) }}</th></tr></table>
<p class="{{ $res['reconciles'] ? 'muted' : 'err' }} mt">{{ $res['reconciles'] ? 'Opening cash plus the change equals closing cash.' : 'The statement does not add up to the cash balance. Please report this.' }}</p></div>
@else
<div class="card"><table><thead><tr><th>Check</th><th class="n">Ledger</th><th class="n">Other books</th><th class="n">Difference</th><th>Note</th></tr></thead><tbody>
@foreach($res['checks'] as $c)<tr><td>{{ $c['label'] }}</td><td class="n">{{ $m($c['ledger']) }}</td><td class="n">{{ $m($c['other']) }}</td><td class="n {{ $c['diff'] ? 'err' : '' }}">{{ $m($c['diff']) }}</td><td class="muted">{{ $c['diff'] ? $c['note'] : 'Agrees.' }}</td></tr>@endforeach</tbody></table>
<p class="mt">Suspense (money in or out with no classification yet): <strong>{{ $m($res['suspense']) }}</strong>. Stock movements with no cost, skipped: <strong>{{ $res['unvalued'] }}</strong>. Journals waiting for approval: <strong>{{ $res['pending'] }}</strong>.
Not posted yet: {{ $res['backlog']['stock'] }} stock movements, {{ $res['backlog']['bank'] }} cash and bank entries, {{ $res['backlog']['corrections'] }} cost corrections, {{ $res['backlog']['invoices'] }} invoices.</p></div>
@endif
@endsection
