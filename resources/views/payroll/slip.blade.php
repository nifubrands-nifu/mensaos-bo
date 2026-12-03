@extends('layouts.app')
@section('title', $s->number)
@section('content')
<p class="no-print"><a href="{{ route('payroll.show', $run) }}">← {{ $run->number }}</a> · @include('documents._print', ['type' => 'payslip', 'id' => $s->id, 'label' => 'Print payslip'])</p>
@include('payroll._slip', ['s' => $s, 'run' => $run])
@endsection
