@extends('public.web.layout')
@section('content')
<section class="sec"><div class="w"><h1 class="ttl">Find us</h1><div class="grid">
@if($brand['address'] !== '')<div class="card"><div class="b"><h3>Address</h3><p>{{ $brand['address'] }}</p><a class="btn sm o" style="color:inherit" target="_blank" rel="noopener" href="https://www.google.com/maps/search/?api=1&query={{ urlencode($brand['address'].' '.$name) }}">Open in maps</a></div></div>@endif
@if($brand['hours'] !== '')<div class="card"><div class="b"><h3>Opening hours</h3><p>{{ $brand['hours'] }}</p></div></div>@endif
@if($brand['phone'] !== '' || $pages['email'] !== '')<div class="card"><div class="b"><h3>Get in touch</h3>@if($brand['phone'] !== '')<p><a href="tel:{{ $brand['phone'] }}">{{ $brand['phone'] }}</a></p>@endif @if($pages['email'] !== '')<p><a href="mailto:{{ $pages['email'] }}">{{ $pages['email'] }}</a></p>@endif</div></div>@endif
</div>@if($links['reserve'] || $links['order'])<p style="margin-top:26px">@if($links['reserve'])<a class="btn" href="{{ $links['reserve'] }}">Reserve a table</a> @endif @if($links['order'])<a class="btn o" style="color:inherit" href="{{ $links['order'] }}">Order online</a>@endif</p>@endif</div></section>
@endsection
