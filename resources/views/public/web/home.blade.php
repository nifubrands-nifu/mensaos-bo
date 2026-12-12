@extends('public.web.layout')
@section('content')
@php($cover = $pics['cover'] ?? null)
@php($key = ($links[$pages['hero_cta']] ?? null) ? $pages['hero_cta'] : (array_key_first(array_filter(array_intersect_key($links, \App\Services\SiteTemplates::CTA))) ?: null))
<section class="hero {{ $cover ? '' : 'nopic' }}" @if($cover)style="background-image:url('{{ $imgUrl($cover) }}')"@endif><div class="w">
<h1>{{ $pages['hero_title'] }}</h1>@if($pages['hero_sub'] !== '')<p>{{ $pages['hero_sub'] }}</p>@endif
@if($key)<a class="btn" href="{{ $links[$key] }}">{{ \App\Services\SiteTemplates::CTA[$key] }}</a>@endif
@if($links['order'] && $key !== 'order')<a class="btn o" href="{{ $links['order'] }}">Order online</a>@endif
@if($tpl === 'reserve' && $links['reserve'])<div class="bar"><b>Plan your visit</b><span class="mut">Pick the day, time and number of guests on the next page.</span><a class="btn" href="{{ $links['reserve'] }}">Reserve my table</a></div>@endif
</div></section>
@foreach($sections as $sec)@include('public.web._home_'.$sec)@endforeach
@endsection
