@extends('layouts.app')
@section('title', 'Storage requisitions')
@section('content')
<h1>Storage requisitions</h1>
<p class="sub">A revenue storage (a bar counter, the restaurant) asks a cost storage of the same site for stock. It is approved (possibly for less), then issued, which moves the stock at cost. Anyone with the right to issue directly can transfer without one.</p>
@if($errors->has('form'))<div class="card err">{{ $errors->first('form') }}</div>@endif
<form method="post" action="{{ route('srq.request') }}" class="card">@csrf<h3 style="margin-top:0">New requisition</h3>
<div class="row" style="gap:12px;flex-wrap:wrap;align-items:end"><div><label>Site</label><select name="site_id">@foreach($sites as $s)<option value="{{ $s->id }}">{{ $s->name }}</option>@endforeach</select></div>
<div><label>Asked from (cost storage)</label><select name="from_storage_id">@foreach($storages->where('purpose', 'cost') as $st)<option value="{{ $st->id }}">{{ $siteNames[$st->site_id] ?? '' }} · {{ $st->name }}</option>@endforeach</select></div>
<div><label>Needed by (revenue storage)</label><select name="to_storage_id">@foreach($storages->where('purpose', 'revenue') as $st)<option value="{{ $st->id }}">{{ $siteNames[$st->site_id] ?? '' }} · {{ $st->name }}</option>@endforeach</select></div>
<div style="flex:1;min-width:200px"><label>Note</label><input type="text" name="note" maxlength="255"></div></div>
@include('docs._lines', ['existing' => collect(), 'credit' => false, 'n' => 5])
<p class="mt"><button class="btn primary">Send requisition</button></p></form>
<div class="card"><table><thead><tr><th>No.</th><th>From</th><th>To</th><th>Items</th><th>Status</th><th></th></tr></thead><tbody>
@forelse($rows as $q)<tr><td>{{ $q->number }} @include('documents._print', ['type' => 'storage_requisition', 'id' => $q->id])</td><td>{{ $storageNames[$q->from_storage_id] ?? '' }}</td><td>{{ $storageNames[$q->to_storage_id] ?? '' }}</td>
<td>{{ $q->lines->map(fn ($l) => ($items[$l->stock_item_id] ?? '?').' '.($l->qty_requested + 0).($l->qty_approved !== null && $l->qty_approved != $l->qty_requested ? ' (approved '.($l->qty_approved + 0).')' : ''))->implode(', ') }}</td>
<td>{{ ucfirst($q->status) }}@if($q->status_reason)<br><small class="muted">{{ $q->status_reason }}</small>@endif</td>
<td>@if($q->status === 'requested')<form method="post" action="{{ route('srq.approve', $q->id) }}" style="margin-bottom:6px">@csrf @foreach($q->lines as $l)<div>{{ $items[$l->stock_item_id] ?? '?' }} <input type="number" step="0.001" min="0" name="approved[{{ $l->id }}]" value="{{ $l->qty_requested + 0 }}" size="7"></div>@endforeach<input name="reason" placeholder="Reason if less" size="14"> <button class="btn small">Approve</button></form>
<form method="post" action="{{ route('srq.close', [$q->id, 'reject']) }}">@csrf<input name="reason" placeholder="Reason" required size="14"> <button class="btn small">Reject</button></form>
@elseif($q->status === 'approved')<form method="post" action="{{ route('srq.issue', $q->id) }}" style="display:inline">@csrf<button class="btn primary small">Issue stock</button></form>
<form method="post" action="{{ route('srq.close', [$q->id, 'cancel']) }}" style="margin-top:6px">@csrf<input name="reason" placeholder="Reason" required size="14"> <button class="btn small">Cancel</button></form>@endif</td></tr>
@empty<tr><td colspan="6" class="muted">No requisitions yet.</td></tr>@endforelse</tbody></table></div>
@endsection
