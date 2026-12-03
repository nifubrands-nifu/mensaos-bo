@extends('layouts.app')
@section('title', 'Edit invoice')
@section('content')
<h1>Edit invoice {{ $inv->invoice_no }}</h1>
<p class="sub">{{ $inv->supplier->name }} · order {{ $inv->order->number }}. You can correct the number and date until it is approved. The due date follows the supplier's terms. To change the lines or the total, delete the invoice and enter it again.</p>
@if($errors->any())<div class="card err">{{ $errors->first() }}</div>@endif
<form method="post" action="{{ route('invoices.update', $inv) }}" class="card" style="max-width:520px">@csrf
<label>Invoice number</label><input type="text" name="invoice_no" maxlength="60" value="{{ old('invoice_no', $inv->invoice_no) }}" required>
<label>Invoice date</label><input type="date" name="invoice_date" value="{{ old('invoice_date', $inv->invoice_date->toDateString()) }}" required>
<p><button class="btn primary">Save</button> <a class="btn" href="{{ route('invoices.show', $inv) }}">Back</a></p></form>
@endsection
