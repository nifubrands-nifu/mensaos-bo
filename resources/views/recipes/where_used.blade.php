@extends('layouts.app')
@section('title', 'Where used')
@section('content')
<h1>Where an ingredient is used</h1>
<p class="sub">Every menu item and semi-finished item whose recipe in force today contains the ingredient.</p>
<form method="get" class="card"><div class="row" style="gap:12px;align-items:end"><div><label>Stock item</label><select name="item"><option value="">Choose…</option>@foreach($stock as $s)<option value="{{ $s->id }}" {{ $item && $item->id === $s->id ? 'selected' : '' }}>{{ $s->name }} ({{ $s->code }})</option>@endforeach</select></div><div><button class="btn">Show</button></div></div></form>
@if($item)<div class="card"><h3 style="margin-top:0">{{ $item->name }}</h3>
@if($used)<table><thead><tr><th>Used in</th><th></th><th>Size</th><th class="n">Quantity</th></tr></thead><tbody>@foreach($used as $u)<tr><td>@if($u['kind'] === 'Menu item')<a href="{{ route('recipes.edit', $u['key']) }}">{{ $u['label'] }}</a>@else<a href="{{ route('recipes.stock', $u['key']) }}">{{ $u['label'] }}</a>@endif</td><td>{{ $u['kind'] }}</td><td>{{ $u['size'] ?? 'all' }}</td><td class="n">{{ $u['qty'] + 0 }} {{ $item->unit }}</td></tr>@endforeach</tbody></table>
@else<p class="muted">No recipe uses this item.</p>@endif</div>@endif
@endsection
