<div class="grid">@foreach($events as $e)
<article class="card {{ $e['sold_out'] ? 'soldout' : '' }}">@if($e['cover'])<img class="cvr" src="{{ $cover($e) }}" alt="" loading="lazy">@else<div class="cvr" aria-hidden="true"></div>@endif
<div class="b"><div class="date">{{ $e['starts']->format('D j M · g:i A') }}</div><h3>{{ $e['name'] }}</h3>
@if($e['venue'] !== '')<div class="mut">{{ $e['venue'] }}</div>@endif @if($e['summary'] !== '')<p style="margin:8px 0">{{ $e['summary'] }}</p>@endif
<div class="row" style="margin-top:10px"><span class="price">@if($e['sold_out']) Sold out @elseif($e['from_cents'] === null || $e['from_cents'] === 0) Free entry @else From {{ $currency }} {{ number_format($e['from_cents'] / 100, 2) }} @endif</span>
@unless($e['sold_out'])<a class="btn sm" href="{{ $e['url'] }}">Get tickets</a>@endunless</div></div></article>@endforeach</div>
