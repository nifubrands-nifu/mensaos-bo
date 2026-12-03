@extends('layouts.app')
@section('title', 'Cost and profit centres')
@section('content')
@php($m = fn ($c) => number_format($c / 100, 2))
@php($can = auth()->user()->allows('accounting.manage'))
<h1>Cost and profit centres</h1>
<p class="sub">Every journal line can carry a department, cost centre, revenue (profit) centre, outlet and project, and the centre reports (Finance Reports, Cost and profit centres) show each one's income statement. Overhead that is not charged to a centre when it is posted is shared out here by rules. Allocation is a management overlay: it does not post to the ledger, and the reports add back up to the ledger's profit. Manage the cost centres, outlets and projects themselves under Dimensions.</p>
@if(session('ok'))<p class="ok">{{ session('ok') }}</p>@endif
@if($errors->any())<div class="card err">{{ $errors->first() }}</div>@endif
@if($can)
<form method="post" action="{{ route('centres.save') }}" class="card">@csrf @if($edit)<input type="hidden" name="id" value="{{ $edit->id }}">@endif
<div class="row" style="gap:12px;flex-wrap:wrap;align-items:end">
<div style="flex:1;min-width:200px"><label>Rule</label><input name="name" maxlength="100" value="{{ old('name', $edit->name ?? '') }}" placeholder="Rent shared by revenue" required></div>
<div><label>Share between</label><select name="target_col" id="tc">@foreach($cols as $k => $l)<option value="{{ $k }}" {{ old('target_col', $edit->target_col ?? 'department_id') === $k ? 'selected' : '' }}>{{ $l }}s</option>@endforeach</select></div>
<div><label>Basis</label><select name="basis">@foreach($bases as $k => $l)<option value="{{ $k }}" {{ old('basis', $edit->basis ?? 'revenue') === $k ? 'selected' : '' }}>{{ $l }}</option>@endforeach</select></div>
<div><label>Only costs on branch</label><select name="site_id"><option value="">Every branch</option>@foreach($sites as $s)<option value="{{ $s->id }}" {{ (string) old('site_id', $edit->site_id ?? '') === (string) $s->id ? 'selected' : '' }}>{{ $s->name }}</option>@endforeach</select></div>
<div><label><input type="checkbox" name="is_active" value="1" {{ old('is_active', $edit->is_active ?? true) ? 'checked' : '' }}> Active</label></div></div>
<div class="mt"><label>Expense accounts to share out</label><select name="source_account_ids[]" multiple size="7" style="min-width:320px">@foreach($accounts as $a)<option value="{{ $a->id }}" {{ in_array($a->id, (array) old('source_account_ids', $edit->source_account_ids ?? [])) ? 'selected' : '' }}>{{ $a->code }} {{ $a->name }}</option>@endforeach</select></div>
<div class="mt"><label>Targets and weights</label> <span class="muted">Blank for none: only the targets with a number take part. Weights count for the fixed basis; for the other bases any number just includes the target. If you fill in none, every target with revenue or staff takes part.</span>
@foreach($targets as $col => $list)<div class="tg" data-col="{{ $col }}" style="display:none;margin-top:6px">@foreach($list as $id => $nm)<span style="display:inline-block;margin:2px 10px 2px 0">{{ $nm }} <input name="weights[{{ $id }}]" value="{{ $edit && $edit->target_col === $col ? ($edit->weights[$id] ?? '') : '' }}" style="width:70px"></span>@endforeach @if(! count($list))<span class="muted">None defined yet.</span>@endif</div>@endforeach</div>
<p class="mt"><button class="btn primary">{{ $edit ? 'Save rule' : 'Add rule' }}</button></p></form>
<script>(function () { var s = document.getElementById('tc'); function f() { document.querySelectorAll('.tg').forEach(function (d) { var on = d.getAttribute('data-col') === s.value; d.style.display = on ? 'block' : 'none'; d.querySelectorAll('input').forEach(function (i) { i.disabled = !on; }); }); } s.addEventListener('change', f); f(); })();</script>
@endif
<form method="get" class="row" style="gap:8px;align-items:end"><div><label>Month</label><input type="month" name="period" value="{{ $period }}"></div><button class="btn">Show</button></form>
<div class="card"><table><thead><tr><th>Rule</th><th>Shares out</th><th>Between</th><th>Basis</th><th class="r">Cost in {{ $period }}</th><th class="r">Shared out</th><th>Active</th><th></th></tr></thead><tbody>
@foreach($rules as $x)<tr><td>{{ $x->name }}</td><td>{{ collect($x->source_account_ids)->map(fn ($i) => $acctNames[$i] ?? '#'.$i)->implode(', ') }}</td><td>{{ $cols[$x->target_col] }}s</td><td>{{ $bases[$x->basis] }}</td><td class="r">{{ $m($pools[$x->id] ?? 0) }}</td><td class="r">{{ isset($done[$x->id]) ? $m($done[$x->id]) : 'Not run' }}</td><td>{{ $x->is_active ? 'Yes' : 'No' }}</td><td>@if($can)<a href="{{ route('centres.index', ['edit' => $x->id, 'period' => $period]) }}">Edit</a>@endif</td></tr>@endforeach</tbody></table>
@if($rules->isEmpty())<p class="muted">No rules yet.</p>@endif</div>
@if(auth()->user()->allows('accounting.post'))<form method="post" action="{{ route('centres.run') }}">@csrf<input type="hidden" name="period" value="{{ $period }}"><button class="btn primary">Share out {{ $period }}</button> <span class="muted">Running a month again replaces its results.</span></form>@endif
@endsection
