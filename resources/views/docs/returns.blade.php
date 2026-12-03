@extends('layouts.app')
@section('title', 'Returns to suppliers')
@section('content')
<h1>Returns to suppliers</h1>
<p class="sub">Goods sent back. Posting takes the stock out at its average cost and fixes the credit the supplier owes; it shows on the supplier's statement. A posted return can be voided with a reason, which puts the stock back.</p>
@if($errors->has('form'))<div class="card err">{{ $errors->first('form') }}</div>@endif
@if($can)<form method="post" action="{{ route('docs.returns.create') }}" class="card">@csrf<h3 style="margin-top:0">New return</h3>
<div class="row" style="gap:12px;flex-wrap:wrap;align-items:end"><div><label>Site</label><select name="site_id">@foreach($sites as $s)<option value="{{ $s->id }}">{{ $s->name }}</option>@endforeach</select></div>
<div><label>Storage</label><select name="storage_id"><option value="">Main</option>@foreach($storages as $st)<option value="{{ $st->id }}">{{ $siteNames[$st->site_id] ?? '' }} · {{ $st->name }}</option>@endforeach</select></div>
<div><label>Supplier</label><select name="supplier_id">@foreach($suppliers as $s)<option value="{{ $s->id }}">{{ $s->name }}</option>@endforeach</select></div>
<div style="flex:1;min-width:220px"><label>Reason</label><input type="text" name="reason" maxlength="255" required></div></div>
@include('docs._lines', ['existing' => collect(), 'credit' => true, 'n' => 5])
<p class="mt"><button class="btn primary">Save as draft</button></p></form>@endif
<div class="card"><table><thead><tr><th>No.</th><th>Supplier</th><th>Site</th><th>Status</th><th class="n">Credit</th></tr></thead><tbody>
@foreach($rows as $x)<tr><td><a href="{{ route('docs.returns.show', $x) }}">{{ $x->number }}</a></td><td>{{ $supplierNames[$x->supplier_id] ?? '' }}</td><td>{{ $siteNames[$x->site_id] ?? '' }}</td><td>{{ ucfirst($x->status) }}</td><td class="n">{{ number_format($x->credit_cents / 100, 2) }}</td></tr>@endforeach</tbody></table>
@if($rows->isEmpty())<p class="muted">No returns yet.</p>@endif</div>
@endsection
