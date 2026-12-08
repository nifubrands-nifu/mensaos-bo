@extends('layouts.app')
@section('title', $rec ? 'Edit '.$rec->number : 'New sale')
@section('content')
<h1>{{ $rec ? 'Edit '.$rec->number : 'New sale' }}</h1>
<p class="sub">Use this for a sale that is not on the till and not on a customer credit account. Posting it puts the sale in the books; you then receive money against it and print a payment receipt for each payment.</p>
@if($errors->any())<div class="card err">{{ $errors->first() }}</div>@endif
<form method="post" action="{{ $rec ? route('sales.update', $rec) : route('sales.store') }}" class="card">@csrf
<div class="row" style="gap:12px;flex-wrap:wrap;align-items:end">
<div><label>Site</label><select name="site_id" required>@foreach($sites as $s)<option value="{{ $s->id }}" {{ (int) old('site_id', $rec->site_id ?? 0) === $s->id ? 'selected' : '' }}>{{ $s->name }}</option>@endforeach</select></div>
<div style="min-width:220px"><label>Customer on file (optional)</label><select name="customer_id"><option value=""></option>@foreach($customers as $c)<option value="{{ $c->id }}" {{ (int) old('customer_id', $rec->customer_id ?? 0) === $c->id ? 'selected' : '' }}>{{ $c->display_name }}</option>@endforeach</select></div>
<div style="min-width:200px"><label>Sold to (name)</label><input name="customer_name" maxlength="120" value="{{ old('customer_name', $rec->customer_name ?? '') }}"></div>
<div><label>Customer tax PIN</label><input name="customer_pin" maxlength="11" value="{{ old('customer_pin', $rec->customer_pin ?? '') }}" style="width:130px"></div>
<div><label>Sale date</label><input type="date" name="record_date" value="{{ old('record_date', isset($rec) ? $rec->record_date->toDateString() : now()->toDateString()) }}"></div>
<div><label>How it is reported to eTIMS</label><select name="mode"><option value="cash" {{ old('mode', $rec->mode ?? 'cash') === 'cash' ? 'selected' : '' }}>Cash sale: when fully paid</option><option value="credit" {{ old('mode', $rec->mode ?? '') === 'credit' ? 'selected' : '' }}>On credit: when posted</option></select></div>
<div><label>Due date (credit)</label><input type="date" name="due_date" value="{{ old('due_date', isset($rec) && $rec->due_date ? $rec->due_date->toDateString() : '') }}"></div></div>
<div class="mt">@include('ar._lines', ['revenue' => $revenue, 'old' => old('lines', collect($rec->lines ?? [])->map(fn ($l) => ['description' => $l['description'], 'qty' => $l['qty'], 'unit' => number_format($l['unit_cents'] / 100, 2, '.', ''), 'tax_pct' => $l['tax_pct'], 'account' => $l['gl_account_id']])->all()), 'idp' => 'sr'])</div>
<label>Notes</label><input name="notes" maxlength="500" value="{{ old('notes', $rec->notes ?? '') }}" style="width:100%">
<p class="mt"><button class="btn" name="then" value="draft">Save draft</button> <button class="btn primary" name="then" value="post">Post sale</button> <a class="btn" href="{{ route('sales.index') }}">Cancel</a></p></form>
@endsection
