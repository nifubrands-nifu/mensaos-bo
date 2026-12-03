@extends('layouts.app')
@section('title', 'Supplier price lists')
@section('content')
<h1>Supplier price lists</h1>
<p class="sub">Agreed prices per supplier with a start date. An approved list is never edited, only ended; the latest one with the item sets the price purchase orders are checked against.</p>
@if(session('ok'))<div class="card ok">{{ session('ok') }}</div>@endif
<form method="get" class="card"><div class="row" style="gap:12px;flex-wrap:wrap;align-items:end">
<div><label>Supplier</label><select name="supplier_id"><option value="">All</option>@foreach($suppliers as $s)<option value="{{ $s->id }}" {{ (int) request('supplier_id') === $s->id ? 'selected' : '' }}>{{ $s->name }}</option>@endforeach</select></div>
<div><label>Status</label><select name="status"><option value="">All</option>@foreach($statuses as $k => $v)<option value="{{ $k }}" {{ request('status') === $k ? 'selected' : '' }}>{{ $v }}</option>@endforeach</select></div>
<div><button class="btn">Filter</button> <a class="btn" href="{{ route('spl.compare') }}">Compare suppliers</a> @if($can)<a class="btn primary" href="{{ route('spl.new') }}">New list</a> <a class="btn" href="{{ route('spl.import.form') }}">Import CSV</a>@endif</div></div></form>
@php($names = $suppliers->pluck('name', 'id'))
<div class="card"><table><thead><tr><th>Number</th><th>Supplier</th><th>Name</th><th>From</th><th>To</th><th class="n">Prices</th><th>Status</th></tr></thead><tbody>
@foreach($rows as $l)<tr><td><a href="{{ route('spl.show', $l) }}">{{ $l->number }}</a></td><td>{{ $names[$l->supplier_id] ?? '' }}</td><td>{{ $l->name }}</td><td>{{ $l->effective_from->toDateString() }}</td><td>{{ $l->effective_to?->toDateString() }}</td><td class="n">{{ $counts[$l->id] ?? 0 }}</td>
<td><span class="badge {{ $l->status === 'approved' ? 'ok' : ($l->status === 'submitted' ? 'warn' : 'off') }}">{{ $statuses[$l->status] }}</span></td></tr>@endforeach</tbody></table>
@if($rows->isEmpty())<p class="muted">No price lists yet.</p>@endif</div>
@endsection
