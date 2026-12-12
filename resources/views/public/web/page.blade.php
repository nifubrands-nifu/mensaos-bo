@extends('public.web.layout')
@section('content')
<section class="sec"><div class="w" style="max-width:860px"><h1 class="ttl">{{ $pg['title'] }}</h1>
@foreach($pg['blocks'] as $b)
@if($b['type'] === 'text')<div style="margin:22px 0">@if($b['heading'] !== '')<h2 style="font-size:1.5rem;margin-bottom:8px">{{ $b['heading'] }}</h2>@endif @if($b['body'] !== '')<p style="white-space:pre-line">{{ $b['body'] }}</p>@endif</div>
@elseif($b['type'] === 'image_text')@php($img = collect(array_merge([$pics['cover'] ?? null, $pics['logo'] ?? null], ($pics['gallery'] ?? collect())->all()))->filter()->firstWhere('sha1', $b['image']))
<div class="two" style="margin:28px 0">@if($img && $b['side'] === 'left')<img class="pic" src="{{ $imgUrl($img) }}" alt="{{ $img->caption }}" loading="lazy">@endif<div>@if($b['heading'] !== '')<h2 style="font-size:1.5rem;margin-bottom:8px">{{ $b['heading'] }}</h2>@endif @if($b['body'] !== '')<p style="white-space:pre-line">{{ $b['body'] }}</p>@endif</div>@if($img && $b['side'] !== 'left')<img class="pic" src="{{ $imgUrl($img) }}" alt="{{ $img->caption }}" loading="lazy">@endif</div>
@elseif($b['type'] === 'button')@php($href = $b['target'] === 'url' ? $b['url'] : ($links[$b['target']] ?? null))@if($href)<p style="margin:22px 0"><a class="btn" href="{{ $href }}" @if($b['target'] === 'url')rel="noopener"@endif>{{ $b['label'] }}</a></p>@endif
@elseif($b['type'] === 'quote')<blockquote style="margin:28px 0;padding:6px 0 6px 18px;border-left:4px solid var(--a);font:italic 1.3rem/1.4 var(--head)">“{{ $b['body'] }}”@if($b['heading'] !== '')<footer style="background:none;color:var(--mut);padding:6px 0 0;font:600 .9rem var(--font)">{{ $b['heading'] }}</footer>@endif</blockquote>
@elseif($b['type'] === 'gallery' && $f['gallery'] && count($pics['gallery'] ?? []))<div style="margin:26px 0">@if($b['heading'] !== '')<h2 style="font-size:1.5rem;margin-bottom:10px">{{ $b['heading'] }}</h2>@endif<div class="gal">@foreach($pics['gallery'] as $g)<img src="{{ $imgUrl($g) }}" alt="{{ $g->caption ?: 'Photo of '.$name }}" loading="lazy" width="{{ $g->width }}" height="{{ $g->height }}">@endforeach</div></div>
@elseif($b['type'] === 'events' && count($events))<div style="margin:26px 0">@if($b['heading'] !== '')<h2 style="font-size:1.5rem;margin-bottom:10px">{{ $b['heading'] }}</h2>@endif @include('public.web._events', ['events' => $events, 'cover' => fn ($e) => route('ev.cover', [$site->code, $e['id'], $e['cover']])])</div>
@endif
@endforeach
@if(! count($pg['blocks']))<p class="mut">This page is being written.</p>@endif</div></section>
@endsection
