@extends('layouts.app')
@section('title', 'Supplier price comparison')
@section('content')
<h1>Supplier price comparison</h1>
<p class="sub">The agreed price per unit in force on the date, supplier by supplier. The cheapest is marked when two or more suppliers have a price.</p>
<form method="get" class="card"><div class="row" style="gap:12px;flex-wrap:wrap;align-items:end"><div><label>On</label><input type="date" name="date" value="{{ $date }}"></div>
<div><label>Only suppliers' items</label><select name="supplier_id"><option value="">All</option>@foreach($allSuppliers as $s)<option value="{{ $s->id }}" {{ (int) $filterSupplier === $s->id ? 'selected' : '' }}>{{ $s->name }}</option>@endforeach</select></div>
<div><button class="btn">Show</button> <a class="btn" href="{{ request()->fullUrlWithQuery(['csv' => 1]) }}">CSV</a> <a class="btn" href="{{ route('spl.index') }}">Price lists</a></div></div></form>
<div class="card" style="overflow:auto"><table><thead><tr><th>Item</th>@foreach($suppliers as $id => $n)<th class="n">{{ $n }}</th>@endforeach</tr></thead><tbody>
@foreach($rows as $row)<tr><td><a href="{{ route('spl.history', $row['item']->id) }}">{{ $row['item']->name }}</a> <span class="muted">per {{ $row['item']->unit }}</span></td>
@foreach($suppliers as $id => $n)<td class="n">@if(isset($row['prices'][$id]))<span @if($row['cheapest'] === $id) class="badge ok" @endif>{{ number_format($row['prices'][$id]['price_cents'] / 100, 2) }}</span>@endif</td>@endforeach</tr>@endforeach</tbody></table>
@if(! count($rows))<p class="muted">No approved prices are in force on that date.</p>@endif</div>
@endsection
