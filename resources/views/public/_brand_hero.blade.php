{{-- In <body>: cover picture, logo, name, tagline and the gallery. Needs $brand, $pics (GuestBrandService::images), $title, $imgUrl (fn(BrandImage): string). --}}
<header class="bhero {{ ($pics['cover'] ?? null) ? '' : 'nocover' }}">
@if($pics['cover'] ?? null)<img class="cv" src="{{ $imgUrl($pics['cover']) }}" alt="" width="{{ $pics['cover']->width }}" height="{{ $pics['cover']->height }}">@endif
<div class="ov">
@if($pics['logo'] ?? null)<img class="blogo" src="{{ $imgUrl($pics['logo']) }}" alt="{{ $title }}">@endif
<h1>{{ $title }}</h1>@if($brand['headline'] !== '')<p>{{ $brand['headline'] }}</p>@endif
@if(! empty($hero_extra)){!! $hero_extra !!}@endif
</div></header>
@if($brand['about'] !== '' || $brand['hours'] !== '' || $brand['address'] !== '' || $brand['phone'] !== '')
<p class="muted" style="margin:10px 2px 0;font-size:14px">@if($brand['about'] !== ''){{ $brand['about'] }}<br>@endif
@if($brand['hours'] !== '')🕒 {{ $brand['hours'] }} @endif @if($brand['address'] !== '')· 📍 {{ $brand['address'] }} @endif @if($brand['phone'] !== '')· ☎ <a href="tel:{{ $brand['phone'] }}" style="color:inherit">{{ $brand['phone'] }}</a>@endif</p>
@endif
@if($brand['show_gallery'] && count($pics['gallery'] ?? []) > 0)
<div class="gal" id="gal" aria-label="Photos of {{ $title }}">@foreach($pics['gallery'] as $g)<a href="{{ $imgUrl($g) }}" data-cap="{{ $g->caption }}"><img src="{{ $imgUrl($g) }}" alt="{{ $g->caption ?: 'Photo of '.$title }}" loading="lazy" width="{{ $g->width }}" height="{{ $g->height }}"></a>@endforeach</div>
<div class="lb" id="lb" role="dialog" aria-modal="true" aria-label="Photo"><button type="button" id="lbx">Close</button><img id="lbi" alt=""><span id="lbc"></span></div>
<script>(function(){const g=document.getElementById('gal'),lb=document.getElementById('lb'),i=document.getElementById('lbi'),c=document.getElementById('lbc');
g.addEventListener('click',e=>{const a=e.target.closest('a');if(!a)return;e.preventDefault();i.src=a.href;c.textContent=a.dataset.cap||'';lb.classList.add('on');});
const x=()=>lb.classList.remove('on');document.getElementById('lbx').onclick=x;lb.addEventListener('click',e=>{if(e.target===lb)x();});document.addEventListener('keydown',e=>{if(e.key==='Escape')x();});})();</script>
@endif
