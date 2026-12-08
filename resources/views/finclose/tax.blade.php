@extends('layouts.app')
@section('title', 'Tax and eTIMS')
@section('content')
@php($can = auth()->user()->allows('accounting.manage'))
<h1>Tax and eTIMS</h1>
<p class="sub">Tax codes set the rates used on supplier invoices and the corporate tax estimate. Each supplier invoice is stamped with its VAT (taken as included in the invoice total, unless the supplier is VAT exempt) and the withholding set on the supplier. Reports are under Finance Reports, Tax and compliance.</p>
@if(session('ok'))<p class="ok">{{ session('ok') }}</p>@endif
@if($errors->any())<div class="card err">{{ $errors->first() }}</div>@endif
@if($can)
<form method="post" action="{{ route('finclose.tax.save') }}" class="card">@csrf @if($edit)<input type="hidden" name="id" value="{{ $edit->id }}">@endif
<div class="row" style="gap:12px;flex-wrap:wrap;align-items:end">
<div><label>Code</label><input type="text" name="code" maxlength="20" value="{{ old('code', $edit->code ?? '') }}" required style="width:110px" @readonly($edit)></div>
<div style="flex:1;min-width:200px"><label>Name</label><input type="text" name="name" maxlength="100" value="{{ old('name', $edit->name ?? '') }}" required></div>
<div><label>Kind</label><select name="kind">@foreach($kinds as $k => $l)<option value="{{ $k }}" {{ old('kind', $edit->kind ?? '') === $k ? 'selected' : '' }}>{{ $l }}</option>@endforeach</select></div>
<div><label>Rate %</label><input type="number" step="0.001" min="0" max="100" name="rate_pct" value="{{ old('rate_pct', $edit->rate_pct ?? 0) }}" style="width:90px"></div>
<div><label>Applies to</label><select name="applies_to">@foreach(['both' => 'Sales and purchases', 'sales' => 'Sales', 'purchases' => 'Purchases'] as $k => $l)<option value="{{ $k }}" {{ old('applies_to', $edit->applies_to ?? 'both') === $k ? 'selected' : '' }}>{{ $l }}</option>@endforeach</select></div>
<div><label><input type="checkbox" name="exempt" value="1" {{ old('exempt', $edit->exempt ?? false) ? 'checked' : '' }}> Exempt</label> <label><input type="checkbox" name="is_active" value="1" {{ old('is_active', $edit->is_active ?? true) ? 'checked' : '' }}> Active</label></div>
<div><button class="btn primary">{{ $edit ? 'Save' : 'Add' }}</button></div></div></form>
@endif
<div class="card"><table><thead><tr><th>Code</th><th>Name</th><th>Kind</th><th>Rate</th><th>Applies to</th><th>Active</th><th></th></tr></thead><tbody>
@foreach($codes as $c)<tr><td>{{ $c->code }}</td><td>{{ $c->name }}</td><td>{{ $kinds[$c->kind] ?? $c->kind }}</td><td>{{ $c->exempt ? 'Exempt' : rtrim(rtrim(number_format($c->rate_pct, 3), '0'), '.').'%' }}</td><td>{{ $c->applies_to }}</td><td>{{ $c->is_active ? 'Yes' : 'No' }}</td><td>@if($can)<a href="{{ route('finclose.tax', ['edit' => $c->id]) }}">Edit</a>@endif</td></tr>@endforeach</tbody></table></div>

<h2>eTIMS</h2>
<p class="sub">Approved supplier invoices are reported to KRA's eTIMS through the gateway (your OSCU/VSCU or a certified integrator). Status: <strong>{{ $etims['ready'] ? 'ready' : 'not set up' }}</strong>. The field mapping follows KRA's purchase message; test it against your KRA sandbox before relying on it.</p>
@if($can)
<form method="post" action="{{ route('finclose.etims.save') }}" class="card">@csrf
<div class="row" style="gap:12px;flex-wrap:wrap;align-items:end">
<div style="flex:2;min-width:240px"><label>Gateway address</label><input type="text" name="etims_url" value="{{ old('etims_url', $etims['url']) }}" placeholder="https://..."></div>
<div><label>Your tax PIN</label><input type="text" name="etims_tin" value="{{ old('etims_tin', $etims['tin']) }}" style="width:140px"></div>
<div><label>Branch id</label><input type="text" name="etims_branch" value="{{ old('etims_branch', $etims['branch']) }}" style="width:70px"></div>
<div><label>Item class code</label><input type="text" name="etims_item_class" value="{{ old('etims_item_class', $etims['item_class']) }}" style="width:130px"></div>
<div><label>Communication key {{ $etims['key_set'] ? '(set)' : '' }}</label><input type="password" name="etims_cmc_key" autocomplete="off" placeholder="{{ $etims['key_set'] ? 'Leave blank to keep' : '' }}"></div>
<div><label><input type="checkbox" name="etims_enabled" value="1" {{ $etims['enabled'] ? 'checked' : '' }}> On</label></div>
<div><label><input type="checkbox" name="etims_auto" value="1" {{ $etims['auto'] ? 'checked' : '' }}> Send as it happens</label></div>
<div><button class="btn primary">Save</button></div></div></form>
@endif
<div class="card"><table><thead><tr><th>Date</th><th>Supplier</th><th>Invoice</th><th class="r">Total</th><th>eTIMS</th><th></th></tr></thead><tbody>
@foreach($invoices as $i)@php($s = $subs[$i->id] ?? null)<tr><td>{{ $i->invoice_date->format('Y-m-d') }}</td><td>{{ $suppliers[$i->supplier_id]->name ?? '' }}</td><td>{{ $i->invoice_no }}</td><td class="r">{{ number_format($i->stated_total_cents / 100, 2) }}</td>
<td>{{ $s ? $s->status : 'not sent' }}@if($s && $s->error) <span class="muted">{{ $s->error }}</span>@endif</td>
<td>@if($etims['ready'] && (! $s || $s->status !== 'accepted'))<form method="post" action="{{ route('finclose.etims.send', $i) }}">@csrf<button class="btn">{{ $s ? 'Send again' : 'Send' }}</button></form>@endif</td></tr>@endforeach</tbody></table>
@if($invoices->isEmpty())<p class="muted">No approved supplier invoices yet.</p>@endif</div>
<h2>Sales and refunds sent to eTIMS</h2>
<p class="sub">Customer invoices, event invoices and Sales Record sales are reported once each; credit notes and voids are reported as refunds. Payments are logged against the sale (KRA has no separate payment message). Deposits are not reported until the sale is fully paid.
@if($can && $etims['ready'])<form method="post" action="{{ route('finclose.etims.events.send') }}" style="display:inline">@csrf <button class="btn">Send everything waiting</button></form>@endif</p>
<div class="card"><table><thead><tr><th>When</th><th>Event</th><th>Document</th><th class="r">Amount</th><th>Status</th><th>KRA invoice</th></tr></thead><tbody>
@foreach($events as $e)<tr><td>{{ $e->created_at->format('Y-m-d H:i') }}</td><td>{{ ['sale' => 'Sale', 'payment' => 'Payment', 'credit_note' => 'Refund'][$e->kind] ?? $e->kind }}</td><td>{{ str_replace('_', ' ', $e->doc_type) }} #{{ $e->doc_id }}</td><td class="r">{{ number_format($e->amount_cents / 100, 2) }}</td>
<td>{{ $e->status }}@if($e->error) <span class="muted">{{ $e->error }}</span>@endif</td><td>{{ $e->cu_invoice_no }}</td></tr>@endforeach</tbody></table>
@if($events->isEmpty())<p class="muted">Nothing yet.</p>@endif</div>
@endsection
