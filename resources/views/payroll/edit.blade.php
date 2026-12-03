@extends('layouts.app')
@section('title', 'Edit pay run')
@section('content')
<h1>Edit pay run {{ $run->number }}</h1>
<p class="sub">Change the month or currency. The run goes back to draft and must be calculated again.</p>
@if($errors->any())<div class="card err">{{ $errors->first() }}</div>@endif
<form method="post" action="{{ route('payroll.update', $run) }}" class="card" style="max-width:520px">@csrf
<label>Month starting</label><input type="date" name="period_start" value="{{ old('period_start', $run->period_start->toDateString()) }}" required>
<label>Currency</label><input type="text" name="currency" maxlength="3" size="4" value="{{ old('currency', $run->currency) }}">
<p><button class="btn primary">Save</button> <a class="btn" href="{{ route('payroll.show', $run) }}">Back</a></p></form>
@endsection
