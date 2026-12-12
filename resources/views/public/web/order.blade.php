@extends('public.web.layout')
@section('content')
<section style="background:var(--alt)"><div class="w" style="padding-top:14px;padding-bottom:14px">
<iframe src="{{ $frame }}" title="Order from {{ $name }}" style="width:100%;height:calc(100vh - 100px);min-height:560px;border:0;border-radius:var(--r);background:var(--bg)" allow="geolocation"></iframe>
<noscript><p><a class="btn" href="{{ $direct }}">Open the ordering page</a></p></noscript>
<p class="mut" style="font-size:13px;margin:8px 0 0">Not loading? <a href="{{ $direct }}">Open the ordering page on its own</a>.</p></div></section>
@endsection
