@extends('layouts.app')
@section('title', $t->number)
@section('content')
<h1>{{ $t->number }} <span class="badge">{{ ucfirst($t->status) }}</span></h1>
<p class="no-print" style="margin:0 0 8px">@include('documents._print', ['type' => 'stock_transfer', 'id' => $t->id])</p>
<p class="sub">{{ $siteNames[$t->from_site_id] ?? '' }} → {{ $siteNames[$t->to_site_id] ?? '' }}@if($t->notes) · {{ $t->notes }}@endif @if($t->status_reason) · {{ $t->status_reason }}@endif</p>
@php($canRecv = $t->status === 'sent' && $u->allows('stock.transfer') && $u->canSeeSite($t->to_site_id))
<form method="post" action="{{ route('stockctl.transfer.act', [$t, 'receive']) }}" class="card">@csrf
<table class="nodt"><thead><tr><th>Item</th><th class="n">Sent</th><th class="n">Received</th>@if($canRecv)<th style="width:160px">Arrived</th>@endif</tr></thead><tbody>
@foreach($t->lines as $l)<tr><td>{{ $l->item->name }} ({{ $l->item->unit }})</td><td class="n">{{ $l->qty + 0 }}</td><td class="n">{{ $l->received_qty === null ? '—' : $l->received_qty + 0 }}</td>@if($canRecv)<td><input type="number" step="0.001" min="0" max="{{ $l->qty + 0 }}" name="qty[{{ $l->id }}]" placeholder="{{ $l->qty + 0 }}"></td>@endif</tr>@endforeach</tbody></table>
@if($canRecv)<label>Reason (needed only if something arrived short)</label><input type="text" name="reason" maxlength="255"><p class="mt"><button class="btn primary">Confirm receipt</button> <span class="muted">Leave a box empty if all of it arrived.</span></p>@endif</form>
@if($t->status === 'draft' && $u->allows('stock.transfer'))<div class="card"><h3 style="margin-top:0">Actions</h3><a class="btn" href="{{ route('stockctl.transfer.edit', $t) }}">Edit draft</a>
<form method="post" action="{{ route('stockctl.transfer.act', [$t, 'send']) }}" class="inline" style="margin:0 8px">@csrf<button class="btn primary" onclick="return confirm('Send now? The stock leaves the sending site.')">Send</button></form>
<form method="post" action="{{ route('stockctl.transfer.act', [$t, 'cancel']) }}" class="inline">@csrf<input type="text" name="reason" placeholder="Reason" required style="width:200px;display:inline-block"> <button class="btn">Cancel</button></form></div>@endif
<div class="card"><h3 style="margin-top:0">History</h3><table class="nodt"><tr><th>When</th><th>Action</th><th>By</th><th>Reason</th></tr>@foreach($history as $h)<tr><td>{{ $h['when'] }}</td><td>{{ $h['action'] }}</td><td>{{ $h['by'] }}</td><td>{{ $h['reason'] }}</td></tr>@endforeach</table></div>
<p><a class="btn" href="{{ route('stockctl.transfers') }}">Back to transfers</a></p>
@endsection
