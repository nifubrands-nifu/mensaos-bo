@extends('layouts.app')
@section('title', 'List of orders')
@section('content')
@php($all = array_keys(\App\Services\OrderListFilter::COLUMNS))
@php($show = fn ($c) => in_array($c, $f['cols'], true))
@php($without = function ($key, $val) use ($f) { $x = $f; if (is_array($x[$key])) { $x[$key] = array_values(array_diff($x[$key], [$val])); } else { $x[$key] = null; } if ($x['cols'] == array_keys(\App\Services\OrderListFilter::COLUMNS)) { unset($x['cols']); } return route('purchasing.orders', array_filter($x, fn ($v) => $v !== null && $v !== [] && $v !== '')); })
<h1>List of orders</h1>
<p class="sub">Draft → submitted → approved → received. Goods can only be received against an approved order. Only purchase orders exist today; distribution-centre orders and internal transfers are not part of this system yet.</p>
<div class="card"><form method="get" id="of">
<div class="row" style="gap:12px;align-items:start;flex-wrap:wrap">
<div><label>Stores</label><select name="sites[]" multiple size="4">@foreach($sites as $s)<option value="{{ $s->id }}" {{ in_array($s->id, $f['sites']) ? 'selected' : '' }}>{{ $s->name }}</option>@endforeach</select></div>
<div><label>Suppliers</label><select name="suppliers[]" multiple size="4">@foreach($suppliers as $s)<option value="{{ $s->id }}" {{ in_array($s->id, $f['suppliers']) ? 'selected' : '' }}>{{ $s->name }}</option>@endforeach</select></div>
<div><label>State</label>@foreach(\App\Services\OrderListFilter::GROUPS as $k => $g)<div><label style="font-weight:normal"><input type="checkbox" name="groups[]" value="{{ $k }}" {{ in_array($k, $f['groups']) ? 'checked' : '' }}> {{ $g[0] }}</label></div>@endforeach</div>
<div><label>Exact status</label><select name="statuses[]" multiple size="4">@foreach(\App\Services\OrderListFilter::STATUSES as $s)<option value="{{ $s }}" {{ in_array($s, $f['statuses']) ? 'selected' : '' }}>{{ str_replace('_',' ',ucfirst($s)) }}</option>@endforeach</select></div>
<div><label>Problems</label>@foreach(\App\Services\OrderListFilter::PROBLEMS as $k => $l)<div><label style="font-weight:normal"><input type="checkbox" name="problems[]" value="{{ $k }}" {{ in_array($k, $f['problems']) ? 'checked' : '' }}> {{ $l }}</label></div>@endforeach</div>
<div><label>Created from</label><input type="date" name="from" value="{{ $f['from'] }}"><label>to</label><input type="date" name="to" value="{{ $f['to'] }}"></div>
<div><label>Number</label><input name="q" value="{{ $f['q'] }}" maxlength="40" placeholder="PO-…"></div>
<div><label>Columns</label>@foreach(\App\Services\OrderListFilter::COLUMNS as $k => $l)<div><label style="font-weight:normal"><input type="checkbox" name="cols[]" value="{{ $k }}" {{ $show($k) ? 'checked' : '' }}> {{ $l }}</label></div>@endforeach</div>
</div>
<div style="margin-top:10px"><button class="btn primary">Apply filters</button> <a class="btn" href="{{ route('purchasing.orders') }}">Clear all</a> @if($canEdit)<a class="btn primary" href="{{ route('purchasing.new') }}">New purchase order</a>@endif</div>
</form></div>
@if($chips)<div class="card" aria-label="Active filters"><strong>Active filters:</strong> @foreach($chips as $c)<a class="chip" href="{{ $without($c[1], $c[2]) }}" title="Remove this filter">{{ $c[0] }} ✕</a> @endforeach</div>@endif
@php($bySup = $rows->groupBy(fn ($p) => $p->supplier->name)->map(fn ($g) => $g->sum(fn ($p) => $p->totalCents()) / 100)->sortDesc()->take(8))
@php($byStat = $rows->countBy(fn ($p) => str_replace('_', ' ', ucfirst($p->status))))
@if($rows->isNotEmpty())<div class="chart-row">@include('partials.chart', ['title' => 'Spend by supplier', 'type' => 'hbar', 'labels' => $bySup->keys()->all(), 'values' => $bySup->values()->all(), 'fmt' => 'money'])
@include('partials.chart', ['title' => 'Orders by status', 'type' => 'donut', 'labels' => $byStat->keys()->all(), 'values' => $byStat->values()->all()])</div>@endif
<div class="card"><table><thead><tr>@if($show('number'))<th>Number</th>@endif @if($show('site'))<th>Site</th>@endif @if($show('supplier'))<th>Supplier</th>@endif @if($show('status'))<th>Status</th>@endif @if($show('expected'))<th>Expected</th>@endif @if($show('lines'))<th class="n">Lines</th>@endif @if($show('total'))<th class="n">Total</th>@endif<th></th></tr></thead><tbody>
@foreach($rows as $p)<tr>@if($show('number'))<td><a href="{{ route('purchasing.show', $p) }}">{{ $p->number ?? 'Draft #'.$p->id }}</a></td>@endif @if($show('site'))<td>{{ $p->site->name }}</td>@endif @if($show('supplier'))<td>{{ $p->supplier->name }}</td>@endif @if($show('status'))<td>{{ str_replace('_',' ',ucfirst($p->status)) }}</td>@endif @if($show('expected'))<td>{{ optional($p->expected_date)->toDateString() }}</td>@endif @if($show('lines'))<td class="n">{{ $p->lines->count() }}</td>@endif @if($show('total'))<td class="n">{{ number_format($p->totalCents()/100, 2) }}</td>@endif<td style="white-space:nowrap">@if($canEdit && $p->status === 'draft')<a class="btn" href="{{ route('purchasing.edit', $p) }}">Edit</a> @endif @include('partials.txn-delete', ['type' => 'purchase_order', 'm' => $p])</td></tr>@endforeach</tbody></table>
@if($rows->isEmpty())<p class="muted">{{ $chips ? 'No orders match these filters. Remove a filter above to widen the list.' : 'No purchase orders yet.' }}</p>@endif
@if($total > $rows->count())<p class="muted">Showing the latest {{ $rows->count() }} of {{ $total }}. Narrow the filters to see the rest.</p>@endif</div>
<style>.chip{display:inline-block;padding:2px 10px;margin:2px;border:1px solid var(--line,#ccc);border-radius:12px;text-decoration:none}</style>
@endsection
