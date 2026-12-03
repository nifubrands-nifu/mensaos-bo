@extends('layouts.app')
@section('title', $item->name.' prices')
@section('content')
<h1>{{ $item->name }}: agreed prices over time</h1>
<p class="sub">From approved supplier price lists, per {{ $item->unit }}.</p>
<div class="card"><table><thead><tr><th>Supplier</th><th>List</th><th>From</th><th>To</th><th class="n">Price</th></tr></thead><tbody>
@foreach($rows as $r)<tr><td>{{ $suppliers[$r['supplier_id']] ?? '' }}</td><td>{{ $r['number'] }}</td><td>{{ $r['from'] }}</td><td>{{ $r['to'] }}</td><td class="n">{{ number_format($r['price_cents'] / 100, 2) }}</td></tr>@endforeach</tbody></table>
@if(! count($rows))<p class="muted">No approved price lists have this item.</p>@endif</div>
<p><a class="btn" href="{{ route('spl.compare') }}">Back</a></p>
@endsection
