@php($cover = $pics['cover'] ?? null)
@if($pages['about_text'] !== '')<section class="sec alt"><div class="w two"><div><h2 class="ttl">{{ $pages['about_title'] }}</h2><p style="white-space:pre-line">{{ $pages['about_text'] }}</p>@if($links['menu'])<a class="btn o" href="{{ $links['menu'] }}" style="color:inherit">See the menu</a>@endif</div>
@php($pic = ($pics['gallery'][0] ?? null) ?: $cover)@if($pic)<img class="pic" src="{{ $imgUrl($pic) }}" alt="" loading="lazy">@endif</div></section>@endif
