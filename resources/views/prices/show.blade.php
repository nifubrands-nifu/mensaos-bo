@extends('layouts.app')
@section('title', $list->number)
@section('content')
<h1>{{ $list->number }} · {{ $list->name }} <span class="badge {{ $list->status === 'approved' ? 'ok' : ($list->status === 'submitted' ? 'warn' : 'off') }}">{{ $statuses[$list->status] }}</span></h1>
<p class="sub">{{ $supplier->name ?? '' }} · from {{ $list->effective_from->toDateString() }}@if($list->effective_to) to {{ $list->effective_to->toDateString() }}@endif @if($list->note) · {{ $list->note }}@endif @if($list->status_reason) · {{ $list->status_reason }}@endif</p>
@if(session('ok'))<div class="card ok">{{ session('ok') }}</div>@endif
@if($errors->has('form'))<div class="card err">{{ $errors->first('form') }}</div>@endif
@if($list->status === 'draft' && $can)
<form method="post" action="{{ route('spl.update', $list) }}" class="card">@csrf
<div class="row" style="gap:12px;flex-wrap:wrap"><div><label>Supplier</label><select name="supplier_id">@foreach($suppliers as $s)<option value="{{ $s->id }}" {{ $s->id === $list->supplier_id ? 'selected' : '' }}>{{ $s->name }}</option>@endforeach</select></div>
<div style="width:240px"><label>Name</label><input type="text" name="name" maxlength="100" value="{{ $list->name }}"></div><div><label>Starts on</label><input type="date" name="effective_from" value="{{ $list->effective_from->toDateString() }}"></div>
<div style="flex:1;min-width:220px"><label>Note</label><input type="text" name="note" maxlength="255" value="{{ $list->note }}"></div></div>
@include('prices._lines', ['existing' => $list->lines])
<p class="mt"><button class="btn primary">Save draft</button></p></form>
<div class="card row" style="gap:12px;flex-wrap:wrap"><form method="post" action="{{ route('spl.act', [$list, 'submit']) }}">@csrf<button class="btn primary">Submit for approval</button></form>
<form method="post" action="{{ route('spl.act', [$list, 'cancel']) }}" class="row" style="gap:8px">@csrf<input type="text" name="reason" placeholder="Reason" maxlength="255" required><button class="btn">Cancel draft</button></form></div>
@else
<div class="card"><table><thead><tr><th>Item</th><th class="n">Price per unit</th><th class="n">Minimum quantity</th><th>Supplier's code</th></tr></thead><tbody>
@foreach($list->lines as $l)@php($i = $items[$l->stock_item_id] ?? null)<tr><td>@if($i)<a href="{{ route('spl.history', $i->id) }}">{{ $i->name }}</a> <span class="muted">({{ $i->code }}, {{ $i->unit }})</span>@endif</td><td class="n">{{ number_format($l->price_cents / 100, 2) }}</td><td class="n">{{ $l->min_qty > 0 ? $l->min_qty + 0 : '' }}</td><td>{{ $l->supplier_code }}</td></tr>@endforeach</tbody></table>
<p class="mt"><a class="btn" href="{{ route('spl.export', $list) }}">CSV</a></p></div>
@if($list->status === 'submitted' && $canApprove)
<div class="card row" style="gap:12px;flex-wrap:wrap"><form method="post" action="{{ route('spl.act', [$list, 'approve']) }}">@csrf<button class="btn primary">Approve</button></form>
<form method="post" action="{{ route('spl.act', [$list, 'reject']) }}" class="row" style="gap:8px">@csrf<input type="text" name="reason" placeholder="Reason" maxlength="255" required><button class="btn">Reject</button></form></div>
@endif
@if($list->status === 'submitted' && $can)<form method="post" action="{{ route('spl.act', [$list, 'cancel']) }}" class="card row" style="gap:8px">@csrf<input type="text" name="reason" placeholder="Reason" maxlength="255" required><button class="btn">Withdraw</button></form>@endif
@if($list->status === 'approved' && $canApprove)
<form method="post" action="{{ route('spl.act', [$list, 'end']) }}" class="card row" style="gap:8px;flex-wrap:wrap;align-items:end">@csrf<div><label>Last day in force</label><input type="date" name="effective_to" value="{{ now()->toDateString() }}"></div><div><label>Reason</label><input type="text" name="reason" maxlength="255" required></div><button class="btn">End this list</button></form>
@endif
@endif
@if($can && $list->status !== 'draft')
<form method="post" action="{{ route('spl.copy', $list) }}" class="card row" style="gap:8px;flex-wrap:wrap;align-items:end">@csrf<h3 style="margin:0;width:100%">New draft from this list</h3>
<div><label>Change prices by %</label><input type="text" name="percent" size="6" placeholder="0"></div><div><label>Starts on</label><input type="date" name="effective_from" value="{{ now()->addDay()->toDateString() }}"></div><div><label>Name</label><input type="text" name="name" maxlength="100" value="{{ \Illuminate\Support\Str::limit($list->name, 80, '') }} (new)"></div><button class="btn">Make draft</button></form>
@endif
<p><a class="btn" href="{{ route('spl.index') }}">Back</a></p>
@endsection
