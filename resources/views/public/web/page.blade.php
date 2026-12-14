@extends('public.web.layout')
@section('content')
@php($first = $pg['blocks'][0]['type'] ?? '')
@if($first !== 'hero')<section class="sec slim"><div class="w narrow"><h1 class="ttl">{{ $pg['title'] }}</h1></div></section>@endif
@foreach($pg['blocks'] as $b)@include('public.web._block', ['b' => $b])@endforeach
@if(! count($pg['blocks']))<section class="sec"><div class="w narrow"><p class="mut">This page is being written.</p></div></section>@endif
@endsection
