@extends('layouts.app')
@section('title', $ret->number)
@section('content')
<h1>Return {{ $ret->number }} <span class="badge">{{ ucfirst($ret->status) }}</span></h1>
<p class="no-print" style="margin:0 0 8px">@include('documents._print', ['type' => 'supplier_return', 'id' => $ret->id])</p>
<p class="sub">{{ $supplierName }} · {{ $siteNames[$ret->site_id] ?? '' }} · {{ $ret->reason }}@if($ret->credit_note_no) · credit note {{ $ret->credit_note_no }}@endif @if($ret->status_reason) · {{ $ret->status_reason }}@endif</p>
@if($errors->has('form'))<div class="card err">{{ $errors->first('form') }}</div>@endif
@if($ret->status === 'draft' && $can)
<form method="post" action="{{ route('docs.returns.update', $ret) }}" class="card">@csrf<input type="hidden" name="site_id" value="{{ $ret->site_id }}">
<div class="row" style="gap:12px;flex-wrap:wrap;align-items:end"><div><label>Storage</label><select name="storage_id">@foreach($storages->where('site_id', $ret->site_id) as $st)<option value="{{ $st->id }}" {{ $st->id === $ret->storage_id ? 'selected' : '' }}>{{ $st->name }}</option>@endforeach</select></div>
<div><label>Supplier</label><select name="supplier_id">@foreach($suppliers as $s)<option value="{{ $s->id }}" {{ $s->id === $ret->supplier_id ? 'selected' : '' }}>{{ $s->name }}</option>@endforeach</select></div>
<div style="flex:1;min-width:220px"><label>Reason</label><input type="text" name="reason" maxlength="255" value="{{ $ret->reason }}" required></div></div>
@include('docs._lines', ['existing' => $ret->lines, 'credit' => true])
<p class="mt"><button class="btn primary">Save draft</button></p></form>
<div class="card"><div class="row" style="gap:12px;flex-wrap:wrap">
@if($canPost)<form method="post" action="{{ route('docs.returns.act', [$ret, 'post']) }}" class="row" style="gap:8px">@csrf<input type="text" name="credit_note_no" placeholder="Credit note no. (optional)" maxlength="60"><button class="btn primary">Post: take the stock out</button></form>@endif
<form method="post" action="{{ route('docs.returns.act', [$ret, 'cancel']) }}" class="row" style="gap:8px">@csrf<input type="text" name="reason" placeholder="Reason" maxlength="255" required><button class="btn">Cancel draft</button></form></div></div>
@else
<div class="card"><table><thead><tr><th>Item</th><th class="n">Quantity</th><th class="n">Credit each</th><th class="n">Credit</th></tr></thead><tbody>
@foreach($ret->lines as $l)<tr><td>{{ $items[$l->stock_item_id] ?? '?' }}</td><td class="n">{{ $l->qty + 0 }}</td><td class="n">{{ number_format($l->credit_unit_cents / 100, 2) }}</td><td class="n">{{ number_format($l->qty * $l->credit_unit_cents / 100, 2) }}</td></tr>@endforeach</tbody></table>
<p class="mt"><b>Credit {{ number_format($ret->credit_cents / 100, 2) }}</b></p></div>
@if($ret->status === 'posted' && $canPost && $can)<form method="post" action="{{ route('docs.returns.act', [$ret, 'void']) }}" class="card row" style="gap:8px">@csrf<input type="text" name="reason" placeholder="Reason" maxlength="255" required><button class="btn">Void and put the stock back</button></form>@endif
@endif
<p><a class="btn" href="{{ route('docs.returns') }}">Back</a></p>
@endsection
