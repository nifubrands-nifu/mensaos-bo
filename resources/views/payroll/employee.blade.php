@extends('layouts.app')
@section('title', $e->display_name.' pay')
@section('content')
<h1>{{ $e->display_name }} <span class="muted">{{ $e->number }}</span></h1>
<p><a href="{{ route('payroll.people') }}">← Pay profiles</a></p>
@if(session('ok'))<p class="ok">{{ session('ok') }}</p>@endif
@if($errors->has('form'))<p class="err">{{ $errors->first('form') }}</p>@endif
<div class="card"><h3 style="margin-top:0">Pay history</h3><table><thead><tr><th>From</th><th>Pay</th><th class="n">Rate</th><th>Statutory</th></tr></thead><tbody>
@foreach($profiles as $p)<tr><td>{{ $p->effective_from->format('Y-m-d') }}</td><td>{{ $types[$p->pay_type] }}</td><td class="n">{{ $p->currency }} {{ number_format($p->base_cents/100, 2) }}</td><td>{{ collect(['PAYE' => $p->pays_paye, 'NSSF' => $p->pays_nssf, 'SHIF' => $p->pays_shif, 'Housing' => $p->pays_housing])->filter()->keys()->implode(', ') ?: 'none' }}</td></tr>@endforeach</tbody></table>
@if($profiles->isEmpty())<p class="muted">No profile yet.</p>@endif</div>
@if($canManage)
@php $last = $profiles->first(); @endphp
<form method="post" action="{{ route('payroll.profile', $e) }}" class="card" style="max-width:760px">@csrf<h3 style="margin-top:0">New pay profile from a date</h3>
<div class="row" style="gap:12px;align-items:end;flex-wrap:wrap"><div><label>Effective from</label><input type="date" name="effective_from" value="{{ old('effective_from', now()->startOfMonth()->toDateString()) }}" required></div>
<div><label>Paid</label><select name="pay_type">@foreach($types as $k => $l)<option value="{{ $k }}" {{ old('pay_type', $last->pay_type ?? 'monthly') === $k ? 'selected' : '' }}>{{ $l }}</option>@endforeach</select></div>
<div><label>Salary or hourly rate</label><input type="number" step="0.01" min="0" name="base" value="{{ old('base', $last ? $last->base_cents/100 : '') }}"></div><div><label>Currency</label><input type="text" name="currency" maxlength="3" size="4" value="{{ old('currency', $last->currency ?? $currency) }}"></div>
<div><label>Overtime ×</label><input type="number" step="0.01" min="1" max="4" name="overtime_multiplier" size="4" value="{{ old('overtime_multiplier', $last->overtime_multiplier ?? '') }}"></div></div>
<p>@foreach(['pays_paye' => 'PAYE', 'pays_nssf' => 'NSSF', 'pays_shif' => 'SHIF', 'pays_housing' => 'Housing levy', 'personal_relief' => 'Personal relief'] as $k => $l)<input type="hidden" name="{{ $k }}" value="0"><label style="display:inline;margin-right:12px"><input type="checkbox" name="{{ $k }}" value="1" {{ ($last->$k ?? true) ? 'checked' : '' }}> {{ $l }}</label>@endforeach</p>
<div><label>Insurance premium paid per month (for insurance relief)</label><input type="number" step="0.01" min="0" name="insurance_premium" value="{{ old('insurance_premium', $last ? $last->insurance_premium_cents/100 : '') }}"></div>
<p><button class="btn primary">Save profile</button></p></form>
<form method="post" action="{{ route('payroll.ids', $e) }}" class="card" style="max-width:760px">@csrf<h3 style="margin-top:0">Tax and fund numbers</h3>
<div class="row" style="gap:12px;flex-wrap:wrap"><div><label>KRA PIN</label><input type="text" name="kra_pin" maxlength="20" value="{{ old('kra_pin', $ids->kra_pin ?? '') }}"></div><div><label>NSSF number</label><input type="text" name="nssf_number" maxlength="30" value="{{ old('nssf_number', $ids->nssf_number ?? '') }}"></div><div><label>SHIF number</label><input type="text" name="shif_number" maxlength="30" value="{{ old('shif_number', $ids->shif_number ?? '') }}"></div><div style="align-self:end"><button class="btn">Save</button></div></div></form>
@endif
<div class="card"><h3 style="margin-top:0">Recurring allowances and deductions</h3><table><thead><tr><th>Component</th><th>Type</th><th class="n">Amount per month</th><th>From</th><th>To</th><th>Note</th><th></th></tr></thead><tbody>
@foreach($items as $i)@php $c = $components->firstWhere('id', $i->pay_component_id); @endphp<tr><td>{{ $c->name ?? '' }}</td><td>{{ ucfirst($c->kind ?? '') }}{{ ($c->is_taxable ?? false) ? ' (taxable)' : '' }}</td><td class="n">{{ number_format($i->amount_cents/100, 2) }}</td><td>{{ $i->starts_on->format('Y-m-d') }}</td><td>{{ $i->ends_on?->format('Y-m-d') }}</td><td>{{ $i->note }}</td>
<td>@if($canManage && ! $i->ends_on)<form method="post" action="{{ route('payroll.item.end', $i) }}">@csrf<input type="date" name="ends_on" required><button class="btn small">End</button></form>@endif</td></tr>@endforeach</tbody></table>
@if($canManage)<form method="post" action="{{ route('payroll.item.add', $e) }}" class="row" style="gap:12px;align-items:end;flex-wrap:wrap;margin-top:12px">@csrf
<div><label>Component</label><select name="pay_component_id" required>@foreach($components->where('is_active', true) as $c)<option value="{{ $c->id }}">{{ $c->name }} ({{ $c->kind }})</option>@endforeach</select></div>
<div><label>Amount</label><input type="number" step="0.01" min="0.01" name="amount" required></div><div><label>From</label><input type="date" name="starts_on" value="{{ now()->startOfMonth()->toDateString() }}" required></div><div><label>To (optional)</label><input type="date" name="ends_on"></div>
<div><label>Note</label><input type="text" name="note" maxlength="255"></div><div><button class="btn">Add</button></div></form>@endif</div>
@endsection
