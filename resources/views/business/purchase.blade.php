@extends('layouts.app')
@section('title', 'Purchase process')
@section('content')
<div class="toolbar"><div><h1>Purchase process</h1><p class="sub" style="margin:0">What is waiting at each step. Click a step to open its list.</p></div>@include('business._bar')</div>
<div class="stats">
@foreach($stages as [$n, $title, $hint, $count, $url, $extra])
<div class="stat"><small>Step {{ $n }} · {{ $title }}</small><b>{{ $count }}</b><em>{{ $hint }}@if($extra) · {{ $extra }}@endif</em><br><a href="{{ $url }}">Open ›</a></div>
@endforeach
</div>
@if($overdue)<div class="flash bad"><b>{{ $overdue }}</b> approved invoice(s) are past their due date. <a href="{{ route('invoices.index') }}">Open invoices</a></div>@endif
@endsection
