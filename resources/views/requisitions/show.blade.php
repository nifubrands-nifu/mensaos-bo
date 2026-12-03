@extends('layouts.app')
@section('title', $req->number)
@section('content')
<h1>{{ $req->number }} <span class="badge {{ in_array($req->status, ['approved', 'fulfilled']) ? 'ok' : ($req->status === 'submitted' ? 'warn' : 'off') }}">{{ \App\Services\RequisitionService::STATUSES[$req->status] }}</span></h1>
<p class="no-print" style="margin:0 0 8px">@include('documents._print', ['type' => 'requisition', 'id' => $req->id])</p>
<p class="sub">{{ $siteNames[$req->requesting_site_id] ?? '' }} asks {{ $siteNames[$req->supplying_site_id] ?? '' }}@if($req->needed_by) · needed by {{ $req->needed_by->toDateString() }}@endif @if($req->notes) · {{ $req->notes }}@endif @if($req->status_reason) · {{ $req->status_reason }}@endif
@if($transfer) · <a href="{{ route('stockctl.transfer', $transfer) }}">transfer {{ $transfer->number }} ({{ $transfer->status }})</a>@endif</p>
@if(session('ok'))<div class="card ok">{{ session('ok') }}</div>@endif
@if($errors->has('form'))<div class="card err">{{ $errors->first('form') }}</div>@endif
@if($req->status === 'draft' && $canRequest)
<form method="post" action="{{ route('req.update', $req) }}" class="card">@csrf
<div class="row" style="gap:12px;flex-wrap:wrap"><div><label>Asking site</label><select name="requesting_site_id">@foreach($mine as $s)<option value="{{ $s->id }}" {{ $s->id === $req->requesting_site_id ? 'selected' : '' }}>{{ $s->code }}</option>@endforeach</select></div>
<div><label>Supplying site</label><select name="supplying_site_id">@foreach($sites as $s)<option value="{{ $s->id }}" {{ $s->id === $req->supplying_site_id ? 'selected' : '' }}>{{ $s->code }}</option>@endforeach</select></div>
<div><label>Needed by</label><input type="date" name="needed_by" value="{{ $req->needed_by?->toDateString() }}"></div><div style="flex:1;min-width:220px"><label>Notes</label><input type="text" name="notes" maxlength="255" value="{{ $req->notes }}"></div></div>
@include('requisitions._lines', ['existing' => $req->lines])
<p class="mt"><button class="btn primary">Save draft</button></p></form>
<div class="card row" style="gap:12px;flex-wrap:wrap"><form method="post" action="{{ route('req.act', [$req, 'submit']) }}">@csrf<button class="btn primary">Submit</button></form>
<form method="post" action="{{ route('req.act', [$req, 'cancel']) }}" class="row" style="gap:8px">@csrf<input type="text" name="reason" placeholder="Reason" maxlength="255" required><button class="btn">Cancel draft</button></form></div>
@else
@if($req->status === 'submitted' && $canDecide)<form method="post" action="{{ route('req.act', [$req, 'approve']) }}" id="approve">@csrf</form>@endif
<div class="card"><table><thead><tr><th>Item</th><th class="n">Asked for</th><th class="n">Approved</th></tr></thead><tbody>
@if($req->status === 'submitted' && $canDecide)
@foreach($req->lines as $l)<tr><td>{{ $items[$l->stock_item_id] ?? '?' }}</td><td class="n">{{ $l->qty_requested + 0 }} {{ $units[$l->stock_item_id] ?? '' }}</td><td class="n"><input form="approve" type="number" step="0.001" min="0" max="{{ $l->qty_requested + 0 }}" name="approved[{{ $l->id }}]" size="8" placeholder="{{ $l->qty_requested + 0 }}"></td></tr>@endforeach
@else
@foreach($req->lines as $l)<tr><td>{{ $items[$l->stock_item_id] ?? '?' }}</td><td class="n">{{ $l->qty_requested + 0 }} {{ $units[$l->stock_item_id] ?? '' }}</td><td class="n">{{ $l->qty_approved === null ? '' : $l->qty_approved + 0 }}</td></tr>@endforeach
@endif</tbody></table>
@if($req->status === 'submitted' && $canDecide)<p class="mt row" style="gap:8px;flex-wrap:wrap"><input form="approve" type="text" name="reason" placeholder="Reason (needed if you give less)" maxlength="255" style="width:280px"><button form="approve" class="btn primary">Approve</button></p>@endif</div>
@if($req->status === 'submitted' && $canDecide)
<form method="post" action="{{ route('req.act', [$req, 'reject']) }}" class="card row" style="gap:8px">@csrf<input type="text" name="reason" placeholder="Reason" maxlength="255" required><button class="btn">Reject</button></form>
@endif
@if($req->status === 'submitted' && $canRequest)
<form method="post" action="{{ route('req.act', [$req, 'cancel']) }}" class="card row" style="gap:8px">@csrf<input type="text" name="reason" placeholder="Reason" maxlength="255" required><button class="btn">Withdraw</button></form>
@endif
@if($req->status === 'approved' && $canDecide)
<div class="card row" style="gap:12px;flex-wrap:wrap">@if($canMove)<form method="post" action="{{ route('req.act', [$req, 'fulfil']) }}">@csrf<button class="btn primary">Send the stock (creates a transfer)</button></form>@endif
<form method="post" action="{{ route('req.act', [$req, 'cancel']) }}" class="row" style="gap:8px">@csrf<input type="text" name="reason" placeholder="Reason" maxlength="255" required><button class="btn">Call off</button></form></div>
@endif
@endif
<p><a class="btn" href="{{ route('req.index') }}">Back</a></p>
@endsection
