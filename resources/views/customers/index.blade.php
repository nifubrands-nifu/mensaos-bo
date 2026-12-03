@extends('layouts.app')
@section('title', 'Customers')
@section('content')
<h1>Customers</h1>
@if(count($growth))<div class="chart-row">@include('partials.chart', ['title' => 'New customers by month', 'type' => 'bar', 'labels' => array_keys($growth), 'values' => array_values($growth)])
@include('partials.chart', ['title' => 'By status', 'type' => 'donut', 'labels' => array_keys($byStatus), 'values' => array_values($byStatus)])</div>@endif
<p class="sub">Service profiles: who the customer is and how to reach them. Search by name, number, card, phone or email.</p>
<p>@if($canManage)<a class="btn primary" href="{{ route('customers.new') }}">New customer</a> @endif<a class="btn" href="{{ route('customers.export') }}">Export CSV</a> <a class="btn" href="{{ route('customers.duplicates') }}">Possible duplicates{{ $dupes ? " ($dupes)" : '' }}</a></p>
<div class="card"><form method="get" class="row" style="gap:12px;align-items:end;flex-wrap:wrap"><div style="flex:1;min-width:220px"><label>Search</label><input type="search" name="q" value="{{ $q }}"></div>
<div><label>Status</label><select name="status"><option value="">Live</option>@foreach(['active','inactive','merged','erased'] as $s)<option value="{{ $s }}" {{ $status === $s ? 'selected' : '' }}>{{ ucfirst($s) }}</option>@endforeach</select></div><div><button class="btn">Search</button></div></form></div>
<div class="card"><table><thead><tr><th>Number</th><th>Name</th><th>Type</th><th>Contact</th><th>Status</th></tr></thead><tbody>
@foreach($rows as $c)<tr><td><a href="{{ route('customers.show', $c) }}">{{ $c->number }}</a></td><td>{{ $c->display_name }}</td><td>{{ ucfirst($c->type) }}</td><td>{{ ($contacts[$c->id] ?? collect())->pluck('value')->implode(' · ') }}</td><td>{{ ucfirst($c->status) }}</td></tr>@endforeach</tbody></table>
@if($rows->isEmpty())<p class="muted">No customers found.</p>@endif @if($rows->count() >= 300)<p class="muted">Showing the first 300. Narrow the search.</p>@endif</div>
@endsection
