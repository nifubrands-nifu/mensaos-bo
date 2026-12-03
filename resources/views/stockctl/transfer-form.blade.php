@extends('layouts.app')
@section('title', $t ? 'Edit '.$t->number : 'New transfer')
@section('content')
<h1>{{ $t ? 'Edit '.$t->number : 'New transfer' }}</h1>
@php($rows = old('lines', $t ? $t->lines->map(fn($l) => ['stock_item_id' => $l->stock_item_id, 'qty' => $l->qty + 0])->all() : []))
@php($rows = array_pad(array_values($rows), max(5, count($rows) + 2), ['stock_item_id' => '', 'qty' => '']))
<form method="post" action="{{ $t ? route('stockctl.transfer.update', $t) : route('stockctl.transfer.create') }}" class="card" style="max-width:820px">@csrf
<div class="row" style="gap:12px;flex-wrap:wrap"><div style="flex:1;min-width:200px"><label>From</label><select name="from_site_id">@foreach($from as $s)<option value="{{ $s->id }}" {{ (int) old('from_site_id', $t->from_site_id ?? 0) === $s->id ? 'selected' : '' }}>{{ $s->name }}</option>@endforeach</select></div>
<div style="flex:1;min-width:200px"><label>To</label><select name="to_site_id">@foreach($to as $s)<option value="{{ $s->id }}" {{ (int) old('to_site_id', $t->to_site_id ?? 0) === $s->id ? 'selected' : '' }}>{{ $s->name }}</option>@endforeach</select></div></div>
<label>Notes</label><input type="text" name="notes" maxlength="255" value="{{ old('notes', $t->notes ?? '') }}">
<table class="nodt mt"><thead><tr><th>Stock item</th><th style="width:150px">Quantity</th></tr></thead><tbody>
@foreach($rows as $n => $l)<tr><td><select name="lines[{{ $n }}][stock_item_id]"><option value="">—</option>@foreach($items as $i)<option value="{{ $i->id }}" {{ (int) ($l['stock_item_id'] ?? 0) === $i->id ? 'selected' : '' }}>{{ $i->name }} ({{ $i->unit }})</option>@endforeach</select></td><td><input type="number" step="0.001" min="0" name="lines[{{ $n }}][qty]" value="{{ $l['qty'] ?? '' }}"></td></tr>@endforeach</tbody></table>
<p class="mt"><button class="btn primary">Save draft</button> <a class="btn" href="{{ route('stockctl.transfers') }}">Cancel</a></p></form>
@endsection
