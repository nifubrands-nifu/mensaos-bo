@extends('layouts.app')
@section('title', 'Credit limit requests')
@section('content')
@php($m = fn($c) => number_format($c/100, 2))
<h1>Credit limit requests</h1>
<p class="sub">A higher credit limit takes effect only when someone other than the person who asked approves it, within their authorisation limit (Audit and Controls). Lowering a limit is immediate. A temporary increase goes back to the old limit after its end date.</p>
@if(session('ok'))<p class="ok">{{ session('ok') }}</p>@endif
@if($errors->has('form'))<div class="card err">{{ $errors->first('form') }}</div>@endif
<div class="card">@if($reqs->count())@include('programs._limit_rows', ['reqs' => $reqs])@else<p class="muted">No requests yet.</p>@endif</div>
@endsection
