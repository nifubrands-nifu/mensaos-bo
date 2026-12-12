@extends('public.web.layout')
@section('content')
<section class="sec"><div class="w"><div class="row"><h1 class="ttl">Our menu</h1>@if($links['order'])<a class="btn" href="{{ $links['order'] }}">Order online</a>@endif</div>
@if(! $menu['count'])<p class="mut">The menu is being updated. Please check again soon.</p>@endif
@foreach($menu['categories'] as $cat)<h2 style="margin:30px 0 14px;font-size:1.5rem">{{ $cat['name'] }}</h2><div class="grid">
@foreach($cat['items'] as $i)<article class="card {{ ! empty($i['sold_out']) ? 'soldout' : '' }}">@if(! empty($i['image']))<img class="cvr" src="{{ $i['image'] }}" alt="" loading="lazy">@endif
<div class="b"><div class="row"><h3>{{ $i['name'] }}</h3><span class="price">@if(count($i['sizes']) > 1)from @endif{{ $currency }} {{ number_format(min(array_column($i['sizes'], 'price')), 2) }}</span></div>
@if($i['description'] !== '')<p class="mut" style="margin:6px 0 0">{{ $i['description'] }}</p>@endif @if(! empty($i['sold_out']))<span class="tag" style="margin-top:8px;background:var(--mut)">Sold out today</span>@endif</div></article>@endforeach</div>@endforeach</div></section>
@endsection
