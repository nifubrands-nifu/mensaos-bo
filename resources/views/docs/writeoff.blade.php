@extends('layouts.app')
@section('title', $wo->number)
@section('content')
<h1>Write-off {{ $wo->number }} <span class="badge">{{ ucfirst($wo->status) }}</span></h1>
<p class="no-print" style="margin:0 0 8px">@include('documents._print', ['type' => 'write_off', 'id' => $wo->id])</p>
<p class="sub">{{ $siteNames[$wo->site_id] ?? '' }} · {{ $reasons[$wo->reason_code] ?? $wo->reason_code }}@if($wo->note) · {{ $wo->note }}@endif @if($wo->status_reason) · {{ $wo->status_reason }}@endif</p>
@if($errors->has('form'))<div class="card err">{{ $errors->first('form') }}</div>@endif
@if($wo->status === 'draft' && $can)
<form method="post" action="{{ route('docs.writeoffs.update', $wo) }}" class="card">@csrf<input type="hidden" name="site_id" value="{{ $wo->site_id }}">
<div class="row" style="gap:12px;flex-wrap:wrap;align-items:end"><div><label>Storage</label><select name="storage_id">@foreach($storages->where('site_id', $wo->site_id) as $st)<option value="{{ $st->id }}" {{ $st->id === $wo->storage_id ? 'selected' : '' }}>{{ $st->name }}</option>@endforeach</select></div>
<div><label>Reason</label><select name="reason_code">@foreach($reasons as $k => $l)<option value="{{ $k }}" {{ $k === $wo->reason_code ? 'selected' : '' }}>{{ $l }}</option>@endforeach</select></div>
<div style="flex:1;min-width:220px"><label>Note</label><input type="text" name="note" maxlength="255" value="{{ $wo->note }}"></div></div>
@include('docs._lines', ['existing' => $wo->lines, 'credit' => false])
<p class="mt"><button class="btn primary">Save draft</button></p></form>
<div class="card"><div class="row" style="gap:12px;flex-wrap:wrap"><form method="post" action="{{ route('docs.writeoffs.act', [$wo, 'post']) }}">@csrf<button class="btn primary">Post: take the stock out</button></form>
<form method="post" action="{{ route('docs.writeoffs.act', [$wo, 'cancel']) }}" class="row" style="gap:8px">@csrf<input type="text" name="reason" placeholder="Reason" maxlength="255" required><button class="btn">Cancel draft</button></form></div></div>
@else
<div class="card"><table><thead><tr><th>Item</th><th class="n">Quantity</th><th class="n">Cost each</th></tr></thead><tbody>
@foreach($wo->lines as $l)<tr><td>{{ $items[$l->stock_item_id] ?? '?' }}</td><td class="n">{{ $l->qty + 0 }}</td><td class="n">{{ $l->cost_unit_cents === null ? '–' : number_format($l->cost_unit_cents / 100, 2) }}</td></tr>@endforeach</tbody></table>
@if($wo->status !== 'cancelled')<p class="mt"><b>Value {{ number_format($wo->value_cents / 100, 2) }}</b></p>@endif</div>
@if($wo->status === 'posted' && $can)<form method="post" action="{{ route('docs.writeoffs.act', [$wo, 'void']) }}" class="card row" style="gap:8px">@csrf<input type="text" name="reason" placeholder="Reason" maxlength="255" required><button class="btn">Void and put the stock back</button></form>@endif
@endif
<p><a class="btn" href="{{ route('docs.writeoffs') }}">Back</a></p>
@endsection
