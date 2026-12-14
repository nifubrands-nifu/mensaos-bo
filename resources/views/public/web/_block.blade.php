@php
    $t = $b['type'];
    $bg = $b['bg'] ?? 'none';
    $bgc = $bg === 'alt' ? 'alt' : ($bg === 'brand' ? 'brandbg' : '');
    $al = ($b['align'] ?? 'left') === 'center' ? 'ctr' : '';
    $pool = collect(array_merge([$pics['cover'] ?? null, $pics['logo'] ?? null], ($pics['gallery'] ?? collect())->all()))->filter();
    $pick = fn ($sha) => $sha ? $pool->firstWhere('sha1', $sha) : null;
    $href = function ($target, $url = '') use ($links) { return $target === 'url' ? ($url ?: null) : ($links[$target] ?? null); };
    $head = fn ($h, $cls = 'ttl') => ($h ?? '') !== '' ? '<h2 class="'.$cls.'">'.e($h).'</h2>' : '';
@endphp
@if($t === 'hero')
@php
    $img = $pick($b['image'] ?? '') ?: ($pics['cover'] ?? null);
    $style = $b['style'] ?? 'full';
    $k1 = $href($b['cta'] ?? '') ? $b['cta'] : null;
    $k2 = $href($b['cta2'] ?? '') && ($b['cta2'] ?? '') !== $k1 ? $b['cta2'] : null;
    $title = ($b['heading'] ?? '') !== '' ? $b['heading'] : $name;
@endphp
@if($style === 'split')
<section class="hero split h-{{ $b['height'] ?? 'medium' }} {{ $al }}" data-bid="{{ $b['id'] }}"><div class="w two"><div><h1>{{ $title }}</h1>@if(($b['sub'] ?? '') !== '')<p>{{ $b['sub'] }}</p>@endif
@if($k1)<a class="btn" href="{{ $links[$k1] }}">{{ \App\Services\SiteTemplates::CTA[$k1] }}</a>@endif @if($k2)<a class="btn o" href="{{ $links[$k2] }}">{{ \App\Services\SiteTemplates::CTA[$k2] }}</a>@endif</div>
@if($img)<img class="pic" src="{{ $imgUrl($img) }}" alt="" loading="eager">@endif</div></section>
@else
@php($usePic = $style === 'full' && $img)
<section class="hero h-{{ $b['height'] ?? 'medium' }} {{ $usePic ? '' : 'nopic' }} {{ $style === 'plain' ? 'plainhero' : '' }} {{ $al }}" data-bid="{{ $b['id'] }}" @if($usePic)style="background-image:url('{{ $imgUrl($img) }}')"@endif><div class="w">
<h1>{{ $title }}</h1>@if(($b['sub'] ?? '') !== '')<p>{{ $b['sub'] }}</p>@endif
@if($k1)<a class="btn" href="{{ $links[$k1] }}">{{ \App\Services\SiteTemplates::CTA[$k1] }}</a>@endif @if($k2)<a class="btn o" href="{{ $links[$k2] }}">{{ \App\Services\SiteTemplates::CTA[$k2] }}</a>@endif
@if($tpl === 'reserve' && $links['reserve'])<div class="bar"><b>Plan your visit</b><span class="mut">Pick the day, time and number of guests on the next page.</span><a class="btn" href="{{ $links['reserve'] }}">Reserve my table</a></div>@endif
</div></section>
@endif
@elseif($t === 'text')
@if(($b['heading'] ?? '') !== '' || ($b['body'] ?? '') !== '')<section class="sec {{ $bgc }}" data-bid="{{ $b['id'] }}"><div class="w narrow {{ $al }}">{!! $head($b['heading'] ?? '') !!}@if(($b['body'] ?? '') !== '')<p style="white-space:pre-line">{{ $b['body'] }}</p>@endif</div></section>@endif
@elseif($t === 'image_text')
@php($img = $pick($b['image'] ?? '') ?: (($pics['gallery'][0] ?? null) ?: ($pics['cover'] ?? null)))
<section class="sec {{ $bgc }}" data-bid="{{ $b['id'] }}"><div class="w two">@if($img && ($b['side'] ?? 'right') === 'left')<img class="pic" src="{{ $imgUrl($img) }}" alt="" loading="lazy">@endif
<div>{!! $head($b['heading'] ?? '') !!}@if(($b['body'] ?? '') !== '')<p style="white-space:pre-line">{{ $b['body'] }}</p>@endif</div>
@if($img && ($b['side'] ?? 'right') !== 'left')<img class="pic" src="{{ $imgUrl($img) }}" alt="" loading="lazy">@endif</div></section>
@elseif($t === 'highlights')
@if(count($b['items'] ?? []))<section class="sec {{ $bgc }}" data-bid="{{ $b['id'] }}"><div class="w">{!! $head($b['heading'] ?? '') !!}<div class="grid">@foreach($b['items'] as $h)<div class="card"><div class="b"><h3>{{ $h['title'] }}</h3><p class="mut" style="margin:6px 0 0">{{ $h['text'] }}</p></div></div>@endforeach</div></div></section>@endif
@elseif($t === 'offers')
@if(count($b['items'] ?? []))<section class="sec {{ $bgc }}" data-bid="{{ $b['id'] }}"><div class="w">{!! $head($b['heading'] ?? '') !!}@if(($b['sub'] ?? '') !== '')<p class="sub">{{ $b['sub'] }}</p>@endif<div class="grid">@foreach($b['items'] as $o)<div class="card"><div class="b">@if($o['tag'] !== '')<span class="tag">{{ $o['tag'] }}</span>@endif<h3>{{ $o['title'] }}</h3><p class="mut" style="margin:6px 0 12px">{{ $o['text'] }}</p>@if($links['order'])<a class="btn sm" href="{{ $links['order'] }}">Order now</a>@endif</div></div>@endforeach</div></div></section>@endif
@elseif($t === 'gallery')
@if($f['gallery'] && count($pics['gallery'] ?? []))<section class="sec {{ $bgc }}" data-bid="{{ $b['id'] }}"><div class="w">{!! $head($b['heading'] ?? '') !!}<div class="gal">@foreach($pics['gallery'] as $g)<img src="{{ $imgUrl($g) }}" alt="{{ $g->caption ?: 'Photo of '.$name }}" loading="lazy" width="{{ $g->width }}" height="{{ $g->height }}">@endforeach</div></div></section>@endif
@elseif($t === 'events')
@if($f['events'] && count($events))<section class="sec {{ $bgc }}" data-bid="{{ $b['id'] }}"><div class="w"><div class="row">{!! $head($b['heading'] ?? '') !!}@if($links['events'])<a href="{{ $links['events'] }}">All events</a>@endif</div>@include('public.web._events', ['events' => array_slice($events, 0, (int) ($b['count'] ?? 3)), 'cover' => fn ($e) => route('ev.cover', [$site->code, $e['id'], $e['cover']])])</div></section>@endif
@elseif($t === 'button')
@php($h = $href($b['target'] ?? '', $b['url'] ?? ''))
@if($h && ($b['label'] ?? '') !== '')<section class="sec slim {{ $bgc }}" data-bid="{{ $b['id'] }}"><div class="w {{ $al }}"><a class="btn" href="{{ $h }}" @if(($b['target'] ?? '') === 'url')rel="noopener"@endif>{{ $b['label'] }}</a></div></section>@endif
@elseif($t === 'quote')
@if(($b['body'] ?? '') !== '')<section class="sec {{ $bgc }}" data-bid="{{ $b['id'] }}"><div class="w narrow"><blockquote class="qt">“{{ $b['body'] }}”@if(($b['author'] ?? '') !== '')<footer>{{ $b['author'] }}</footer>@endif</blockquote></div></section>@endif
@elseif($t === 'cta_banner')
@php($h = $href($b['target'] ?? '', $b['url'] ?? ''))
<section class="sec band {{ $bgc ?: 'brandbg' }}" data-bid="{{ $b['id'] }}"><div class="w ctr">{!! $head($b['heading'] ?? '') !!}@if(($b['body'] ?? '') !== '')<p>{{ $b['body'] }}</p>@endif @if($h && ($b['label'] ?? '') !== '')<a class="btn" href="{{ $h }}" @if(($b['target'] ?? '') === 'url')rel="noopener"@endif>{{ $b['label'] }}</a>@endif</div></section>
@elseif($t === 'testimonials')
@if(count($b['items'] ?? []))<section class="sec {{ $bgc }}" data-bid="{{ $b['id'] }}"><div class="w">{!! $head($b['heading'] ?? '') !!}<div class="grid">@foreach($b['items'] as $q)<div class="card"><div class="b"><p style="font-style:italic;margin:0 0 8px">“{{ $q['quote'] }}”</p><b>{{ $q['name'] }}</b></div></div>@endforeach</div></div></section>@endif
@elseif($t === 'faq')
@if(count($b['items'] ?? []))<section class="sec {{ $bgc }}" data-bid="{{ $b['id'] }}"><div class="w narrow">{!! $head($b['heading'] ?? '') !!}@foreach($b['items'] as $q)<details class="faq"><summary>{{ $q['q'] }}</summary><p style="white-space:pre-line">{{ $q['a'] }}</p></details>@endforeach</div></section>@endif
@elseif($t === 'contact_info')
<section class="sec {{ $bgc }}" data-bid="{{ $b['id'] }}"><div class="w">{!! $head($b['heading'] ?? '') !!}<div class="grid">
@if($brand['address'] !== '')<div class="card"><div class="b"><h3>Address</h3><p>{{ $brand['address'] }}</p><a class="btn sm o" style="color:inherit" target="_blank" rel="noopener" href="https://www.google.com/maps/search/?api=1&query={{ urlencode($brand['address'].' '.$name) }}">Open in maps</a></div></div>@endif
@if($brand['hours'] !== '')<div class="card"><div class="b"><h3>Opening hours</h3><p style="white-space:pre-line">{{ $brand['hours'] }}</p></div></div>@endif
@if($brand['phone'] !== '' || $pages['email'] !== '')<div class="card"><div class="b"><h3>Get in touch</h3>@if($brand['phone'] !== '')<p><a href="tel:{{ $brand['phone'] }}">{{ $brand['phone'] }}</a></p>@endif @if($pages['email'] !== '')<p><a href="mailto:{{ $pages['email'] }}">{{ $pages['email'] }}</a></p>@endif</div></div>@endif
</div></div></section>
@elseif($t === 'divider')
<div class="w" data-bid="{{ $b['id'] }}">@if(($b['style'] ?? 'space') === 'line')<hr class="dv">@else<div style="height:36px"></div>@endif</div>
@endif
