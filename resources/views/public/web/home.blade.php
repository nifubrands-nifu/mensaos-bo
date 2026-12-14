@extends('public.web.layout')
@section('content')
@foreach($blocks as $b)@include('public.web._block', ['b' => $b])@endforeach
@endsection
