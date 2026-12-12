@extends('layouts.app')
@section('title', 'Taxes & levies')
@section('content')
<h1>Taxes &amp; levies</h1>
<p class="sub">VAT, tourism or catering levies and service charge are set up here. Each is worked out per sale line, printed as its own line on the bill and receipt, and kept on every sale so the reports below can be matched to your KRA returns.</p>
@if($errors->any())<div class="alert err">{{ $errors->first() }}</div>@endif
@if(session('ok'))<div class="alert ok">{{ session('ok') }}</div>@endif
<div class="card"><div class="row" style="align-items:center"><div><h2>Taxes and levies</h2><p class="muted" style="margin:0">Rate, inclusive or exclusive of the price, jurisdiction and the code you report under.</p></div>
@if(auth()->user()->allows('config.edit'))<div style="display:flex;gap:8px"><a class="btn primary" href="{{ route('config.create', 'tax') }}">New tax or levy</a>@if($taxes->where('code','VAT')->isEmpty())<form method="post" action="{{ route('taxes.preset') }}">@csrf<button class="btn">Add Kenya VAT 16%</button></form>@endif</div>@endif</div>
<table class="mt"><thead><tr><th>Code</th><th>Name</th><th>Kind</th><th class="right">Rate</th><th>Prices</th><th>Reporting code</th><th>Status</th><th></th></tr></thead><tbody>
@forelse($taxes as $t)<tr class="{{ $t->is_active ? '' : 'off' }}"><td>{{ $t->code }}</td><td>{{ $t->name }}</td><td>{{ ($t->data['kind'] ?? 'tax') === 'levy' ? 'Levy' : 'Tax' }}</td><td class="right">{{ rtrim(rtrim(number_format((float) ($t->data['rate'] ?? 0), 3), '0'), '.') }}%</td><td>{{ ! empty($t->data['inclusive']) ? 'Include it' : 'Added on top' }}</td><td>{{ $t->data['reporting_code'] ?? '' }}</td><td>{{ $t->is_active ? 'In force' : 'Retired' }}</td>
<td class="right">@if(auth()->user()->allows('config.edit'))<a class="btn sm" href="{{ route('config.edit', ['tax', $t]) }}">Edit</a>@endif</td></tr>
@empty<tr><td colspan="8" class="muted">No tax set up yet, so the bill carries no tax. Add VAT or a levy to start.</td></tr>@endforelse</tbody></table></div>
<div class="card"><div class="row" style="align-items:center"><div><h2>Service charge</h2><p class="muted" style="margin:0">A percentage or fixed fee added to chosen order types, printed as its own line.</p></div>
@if(auth()->user()->allows('config.edit'))<a class="btn primary" href="{{ route('config.create', 'service_fee') }}">New service charge</a>@endif</div>
<table class="mt"><thead><tr><th>Code</th><th>Name</th><th class="right">Value</th><th>Applies to</th><th>Taxable</th><th>Status</th><th></th></tr></thead><tbody>
@forelse($fees as $f)<tr class="{{ $f->is_active ? '' : 'off' }}"><td>{{ $f->code }}</td><td>{{ $f->name }}</td><td class="right">{{ ($f->data['mode'] ?? '') === 'percent' ? ($f->data['value'] ?? 0).'%' : number_format((float) ($f->data['value'] ?? 0), 2) }}</td><td>{{ $f->data['order_types'] ?? '' }}</td><td>{{ ! empty($f->data['taxable']) ? 'Yes' : 'No' }}</td><td>{{ $f->is_active ? 'In force' : 'Retired' }}</td>
<td class="right">@if(auth()->user()->allows('config.edit'))<a class="btn sm" href="{{ route('config.edit', ['service_fee', $f]) }}">Edit</a>@endif</td></tr>
@empty<tr><td colspan="7" class="muted">No service charge set up.</td></tr>@endforelse</tbody></table></div>
@if(auth()->user()->allows('accounting.view'))<div class="card"><h2>Reports for KRA reconciliation</h2>
<p class="muted">Pick the period, then download as CSV.</p>
<p><a class="btn" href="{{ route('finreports.show', 'sales_tax_summary') }}">Tax, levy and service charge summary</a> <a class="btn" href="{{ route('finreports.show', 'sales_tax_receipts') }}">Per receipt</a> <a class="btn" href="{{ route('finreports.show', 'vat_return') }}">VAT return</a> <a class="btn" href="{{ route('finreports.show', 'tax_reconciliation') }}">Reconcile to ledger</a> <a class="btn" href="{{ route('finreports.show', 'tax_exemptions') }}">Exemptions</a></p></div>@endif
<p class="muted">Changes reach the tills once published. Exempt a category or an item from a tax on the category or item itself.</p>
@endsection
