@extends('layouts.app')
@section('title', 'Statutory rates')
@section('content')
@php $m = fn($c) => $c === null ? '' : number_format($c/100, 2); @endphp
<h1>Statutory rates</h1>
<p class="sub">PAYE bands, NSSF, SHIF and the housing levy as dated tables. Nothing is built in: enter the figures from the official notice, say where they came from, and have a second person approve them. A payroll run uses the approved version in force on the last day of its month, and keeps a copy on every payslip.</p>
@if(session('ok'))<p class="ok">{{ session('ok') }}</p>@endif
@if($errors->has('form'))<p class="err">{{ $errors->first('form') }}</p>@endif
<div class="card"><table><thead><tr><th>Table</th><th>Effective from</th><th>Status</th><th>Figures</th><th>Source</th><th></th></tr></thead><tbody>
@foreach($rows as $r)@php $p = $r->params; @endphp<tr><td>{{ $kinds[$r->kind] }}</td><td>{{ $r->effective_from->format('Y-m-d') }}</td><td>{{ ucfirst($r->status) }}@if($r->approved_by)<br><span class="muted">by {{ $names[$r->approved_by] ?? '' }}</span>@endif</td>
<td style="white-space:pre-line;font-size:12px">@if($r->kind === 'paye'){{ $svc->bandsText($p['bands']) }}
Personal relief {{ $m($p['personal_relief_cents']) }} · insurance relief {{ $p['insurance_relief_rate_pct'] }}% up to {{ $m($p['insurance_relief_cap_cents']) }}
Deductible before tax: @foreach(['deduct_nssf' => 'NSSF', 'deduct_shif' => 'SHIF', 'deduct_housing_levy' => 'housing levy'] as $k => $l){{ ($p[$k] ?? false) ? $l.' ' : '' }}@endforeach
@elseif($r->kind === 'nssf')Employee {{ $p['employee_rate_pct'] }}% · employer {{ $p['employer_rate_pct'] }}% · pay ceiling {{ $p['upper_limit_cents'] === null ? 'none' : $m($p['upper_limit_cents']) }}
@elseif($r->kind === 'shif'){{ $p['rate_pct'] }}% · minimum {{ $m($p['min_cents']) }} · maximum {{ ($p['max_cents'] ?? null) === null ? 'none' : $m($p['max_cents']) }}
@else Employee {{ $p['employee_rate_pct'] }}% · employer {{ $p['employer_rate_pct'] }}% · ceiling {{ ($p['cap_cents'] ?? null) === null ? 'none' : $m($p['cap_cents']) }}
@endif</td><td>{{ $r->source }}</td>
<td>@if($r->status === 'draft')@if($canManage)<a href="{{ route('payroll.rates', ['edit' => $r->id]) }}">Edit</a>
<form method="post" action="{{ route('payroll.rate.delete', $r) }}" style="display:inline">@csrf<button class="btn small">Delete</button></form>@endif
@if($canApprove)<form method="post" action="{{ route('payroll.rate.approve', $r) }}" style="display:inline">@csrf<button class="btn small primary">Approve</button></form>@endif @endif</td></tr>@endforeach</tbody></table>
@if($rows->isEmpty())<p class="muted">No rate tables yet. Add all four before calculating a run.</p>@endif</div>
@if($canManage)
@php $k = $edit->kind ?? old('kind', $newKind); $p = $edit->params ?? []; $v = fn($key, $d = '') => old($key, $d); @endphp
<div class="card" style="max-width:760px"><h3 style="margin-top:0">{{ $edit ? 'Edit draft' : 'New version' }}</h3>
@if(! $edit)<form method="get" class="row" style="gap:12px;align-items:end"><div><label>Table</label><select name="kind" onchange="this.form.submit()"><option value="">Choose…</option>@foreach($kinds as $key => $label)<option value="{{ $key }}" {{ $k === $key ? 'selected' : '' }}>{{ $label }}</option>@endforeach</select></div></form>@endif
@if($k && isset($kinds[$k]))
<form method="post" action="{{ route('payroll.rate.save') }}">@csrf
@if($edit)<input type="hidden" name="id" value="{{ $edit->id }}">@else<input type="hidden" name="kind" value="{{ $k }}">@endif
<div class="row" style="gap:12px;flex-wrap:wrap"><div><label>Effective from</label><input type="date" name="effective_from" value="{{ $v('effective_from', $edit?->effective_from->format('Y-m-d')) }}" required></div>
<div style="flex:1;min-width:260px"><label>Source (act, notice or circular)</label><input type="text" name="source" maxlength="255" value="{{ $v('source', $edit->source ?? '') }}" required></div></div>
@if($k === 'paye')
<label>Monthly bands, one per line: <code>cumulative limit,rate %</code>. The last line has no limit: <code>,rate</code></label><textarea name="bands" rows="6" required>{{ $v('bands', $edit ? $svc->bandsText($p['bands']) : '') }}</textarea>
<div class="row" style="gap:12px;flex-wrap:wrap"><div><label>Personal relief (per month)</label><input type="number" step="0.01" min="0" name="personal_relief" value="{{ $v('personal_relief', $edit ? $p['personal_relief_cents']/100 : 0) }}"></div>
<div><label>Insurance relief %</label><input type="number" step="0.01" min="0" max="100" name="insurance_relief_rate_pct" value="{{ $v('insurance_relief_rate_pct', $p['insurance_relief_rate_pct'] ?? 0) }}"></div>
<div><label>Insurance relief cap (per month)</label><input type="number" step="0.01" min="0" name="insurance_relief_cap" value="{{ $v('insurance_relief_cap', $edit ? $p['insurance_relief_cap_cents']/100 : 0) }}"></div></div>
<p>Deducted from pay before tax is worked out:
@foreach(['deduct_nssf' => 'NSSF', 'deduct_shif' => 'SHIF', 'deduct_housing_levy' => 'Housing levy'] as $key => $l)<label style="display:inline;margin-right:12px"><input type="checkbox" name="{{ $key }}" value="1" {{ old($key, $p[$key] ?? false) ? 'checked' : '' }}> {{ $l }}</label>@endforeach</p>
@elseif($k === 'nssf')
<div class="row" style="gap:12px;flex-wrap:wrap"><div><label>Employee %</label><input type="number" step="0.0001" min="0" max="100" name="employee_rate_pct" value="{{ $v('employee_rate_pct', $p['employee_rate_pct'] ?? '') }}" required></div><div><label>Employer %</label><input type="number" step="0.0001" min="0" max="100" name="employer_rate_pct" value="{{ $v('employer_rate_pct', $p['employer_rate_pct'] ?? '') }}" required></div>
<div><label>Pay ceiling (blank = none)</label><input type="number" step="0.01" min="0" name="upper_limit" value="{{ $v('upper_limit', isset($p['upper_limit_cents']) ? $p['upper_limit_cents']/100 : '') }}"></div></div>
@elseif($k === 'shif')
<div class="row" style="gap:12px;flex-wrap:wrap"><div><label>Rate %</label><input type="number" step="0.0001" min="0" max="100" name="rate_pct" value="{{ $v('rate_pct', $p['rate_pct'] ?? '') }}" required></div><div><label>Minimum</label><input type="number" step="0.01" min="0" name="min_amount" value="{{ $v('min_amount', isset($p['min_cents']) ? $p['min_cents']/100 : 0) }}"></div>
<div><label>Maximum (blank = none)</label><input type="number" step="0.01" min="0" name="max_amount" value="{{ $v('max_amount', isset($p['max_cents']) ? $p['max_cents']/100 : '') }}"></div></div>
@else
<div class="row" style="gap:12px;flex-wrap:wrap"><div><label>Employee %</label><input type="number" step="0.0001" min="0" max="100" name="employee_rate_pct" value="{{ $v('employee_rate_pct', $p['employee_rate_pct'] ?? '') }}" required></div><div><label>Employer %</label><input type="number" step="0.0001" min="0" max="100" name="employer_rate_pct" value="{{ $v('employer_rate_pct', $p['employer_rate_pct'] ?? '') }}" required></div>
<div><label>Pay ceiling (blank = none)</label><input type="number" step="0.01" min="0" name="cap_amount" value="{{ $v('cap_amount', isset($p['cap_cents']) ? $p['cap_cents']/100 : '') }}"></div></div>
@endif
<p><button class="btn primary">Save draft</button> @if($edit)<a href="{{ route('payroll.rates') }}">Cancel</a>@endif</p></form>@endif</div>
@endif
@endsection
