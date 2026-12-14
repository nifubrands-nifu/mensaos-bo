<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>{{ $title }}</title>@if($desc !== '')<meta name="description" content="{{ $desc }}">@endif
@if($p['font_link'] !== '')<link rel="stylesheet" href="{{ $p['font_link'] }}">@endif
<style>
:root{--c:{{ $p['c'] }};--ci:{{ $p['c_ink'] }};--a:{{ $p['a'] }};--ai:{{ $p['a_ink'] }};--font:{!! $p['body'] !!};--head:{!! $p['head'] !!};--r:{{ ['sharp'=>4,'soft'=>14,'round'=>24][$p['radius']] ?? 14 }}px;
--ink:#1d1a17;--mut:#6b645c;--bg:#fff;--alt:#f6f2ec;--card:#fff;--line:#e8e2d8}
body.dk{--ink:#f1efe9;--mut:#a9a49b;--bg:#0f0f0f;--alt:#161616;--card:#1b1b1b;--line:#2a2a2a;color-scheme:dark}
*{box-sizing:border-box}html{scroll-behavior:smooth}body{margin:0;font:16px/1.55 var(--font);color:var(--ink);background:var(--bg)}
a{color:inherit}img{max-width:100%}h1,h2,h3{font-family:var(--head);line-height:1.15;margin:0}
.w{max-width:1120px;margin:0 auto;padding:0 18px}.sec{padding:56px 0}.alt{background:var(--alt)}
.btn{display:inline-block;padding:12px 22px;border-radius:99px;border:2px solid var(--a);background:var(--a);color:var(--ai);font-weight:700;text-decoration:none;cursor:pointer}
.btn.o{background:transparent;color:inherit;border-color:currentColor}.btn.sm{padding:8px 16px;font-size:14px}
.nav{background:var(--bg);border-bottom:1px solid var(--line);position:sticky;top:0;z-index:10}.nav .w{display:flex;align-items:center;gap:18px;min-height:64px;flex-wrap:wrap}
.brand{display:flex;align-items:center;gap:10px;font:700 1.2rem var(--head);text-decoration:none}.brand img{height:40px;width:auto;border-radius:6px}
.nav nav{display:flex;gap:18px;margin-left:auto;align-items:center;flex-wrap:wrap}.nav nav a{text-decoration:none;font-weight:600;opacity:.85}.nav nav a.on,.nav nav a:hover{opacity:1;color:var(--a)}
.hero{position:relative;background:var(--c) center/cover no-repeat;color:var(--ci);display:flex;align-items:center;min-height:420px}
.hero:before{content:"";position:absolute;inset:0;background:linear-gradient(0deg,rgba(0,0,0,.55),rgba(0,0,0,.25))}.hero.nopic:before{display:none}
.hero .w{position:relative;padding-top:60px;padding-bottom:60px}.hero h1{font-size:clamp(2rem,6vw,3.6rem);max-width:760px}.hero p{font-size:1.15rem;max-width:620px;opacity:.95}
.hero .btn{margin-top:14px}.hero .btn.o{color:#fff}.hero .btn+.btn{margin-left:8px}
.grid{display:grid;gap:18px;grid-template-columns:repeat(auto-fill,minmax(250px,1fr))}.card{background:var(--card);border:1px solid var(--line);border-radius:var(--r);overflow:hidden}
.card .b{padding:16px}.card h3{font-size:1.15rem}.mut{color:var(--mut)}.tag{display:inline-block;background:var(--a);color:var(--ai);border-radius:99px;font-size:12px;font-weight:700;padding:2px 10px;margin-bottom:6px}
.ttl{font-size:clamp(1.5rem,4vw,2.2rem);margin-bottom:8px}.sub{color:var(--mut);margin:0 0 24px}
.two{display:grid;gap:28px;grid-template-columns:1fr 1fr;align-items:center}@media(max-width:760px){.two{grid-template-columns:1fr}.nav nav{margin-left:0;width:100%}.hero{min-height:340px}}
.pic{width:100%;aspect-ratio:4/3;object-fit:cover;border-radius:var(--r);display:block;background:var(--alt)}.cvr{aspect-ratio:16/9;width:100%;object-fit:cover;display:block;background:linear-gradient(135deg,var(--c),var(--a))}
.price{font-weight:700;color:var(--a)}.row{display:flex;justify-content:space-between;gap:12px;align-items:baseline}.gal{display:flex;gap:10px;overflow-x:auto}.gal img{height:160px;border-radius:var(--r);flex:0 0 auto}
.date{font-weight:700;color:var(--a);font-size:.9rem;text-transform:uppercase;letter-spacing:.04em}.soldout{opacity:.6}
.bar{display:flex;gap:12px;flex-wrap:wrap;align-items:center;background:var(--card);color:var(--ink);border-radius:var(--r);padding:14px 18px;margin-top:22px;max-width:640px}.bar b{margin-right:auto}
footer{background:var(--c);color:var(--ci);padding:34px 0;margin-top:0}footer a{opacity:.9}footer .w{display:flex;gap:24px;flex-wrap:wrap;justify-content:space-between}
/* builder blocks */
.narrow{max-width:820px}.ctr{text-align:center}.sec.slim{padding:22px 0}.brandbg{background:var(--c);color:var(--ci)}.brandbg .sub,.brandbg .mut{color:inherit;opacity:.8}.band{padding:48px 0}.band p{margin:6px 0 16px;opacity:.9}
.hero.h-short{min-height:280px!important}.hero.h-tall{min-height:640px!important}.hero.ctr .w{text-align:center}.hero.ctr h1,.hero.ctr p{margin-left:auto;margin-right:auto}
.hero.split{background:var(--alt);color:var(--ink)}.hero.split:before,.hero.plainhero:before{display:none}.hero.plainhero{background:var(--alt);color:var(--ink)}.hero.split .btn.o,.hero.plainhero .btn.o{color:inherit}
.qt{margin:0;padding:6px 0 6px 18px;border-left:4px solid var(--a);font:italic 1.35rem/1.45 var(--head)}.qt footer{background:none;color:var(--mut);padding:8px 0 0;margin:0;font:600 .9rem var(--font)}
.faq{border-bottom:1px solid var(--line);padding:12px 0}.faq summary{cursor:pointer;font-weight:700}.faq p{margin:8px 0 0;color:var(--mut)}.dv{border:0;border-top:1px solid var(--line);margin:18px 0}
/* templates */
[data-t=lenox] .nav{background:var(--c);color:var(--ci);border:0}[data-t=lenox] .nav nav{margin:0 auto}[data-t=lenox] .hero{min-height:560px;text-align:center;justify-content:center}[data-t=lenox] .hero .w{display:flex;flex-direction:column;align-items:center}[data-t=lenox] h1,[data-t=lenox] h2{font-weight:500;letter-spacing:.02em}
[data-t=reserve] .nav{position:absolute;left:0;right:0;background:transparent;border:0;color:#fff}[data-t=reserve] .hero{min-height:640px;align-items:flex-end}[data-t=reserve] .hero .w{padding-bottom:70px}
[data-t=street] .nav{border-bottom:4px solid var(--c)}[data-t=street] h1,[data-t=street] h2{text-transform:uppercase;font-weight:800}[data-t=street] .hero{min-height:480px}[data-t=street] .sec.alt{background:var(--c);color:var(--ci)}[data-t=street] .alt .sub,[data-t=street] .alt .mut{color:inherit;opacity:.85}[data-t=street] .alt .card{color:var(--ink)}[data-t=street] .alt .card .mut{color:var(--mut)}
[data-t=fresh] .hero{background-color:var(--alt);color:var(--ink);text-align:center;justify-content:center;min-height:380px}[data-t=fresh] .hero:before{background:rgba(255,255,255,.62)}[data-t=fresh] .hero .w{display:flex;flex-direction:column;align-items:center}[data-t=fresh] .hero .btn.o{color:var(--ink)}
[data-t=harvest]{--alt:#f3ebdd}[data-t=harvest] h1,[data-t=harvest] h2{font-weight:700}[data-t=harvest] .nav{background:#fbf6ec}[data-t=harvest] .hero{min-height:460px}
[data-t=noir] .nav{background:#0b0b0f;color:#fff;border-bottom:1px solid #2a2a2a}[data-t=noir] h1,[data-t=noir] h2{letter-spacing:.06em;font-weight:500}[data-t=noir] .hero{min-height:560px;text-align:center;justify-content:center}[data-t=noir] .hero p{margin-left:auto;margin-right:auto}[data-t=noir] .btn{border-radius:2px;text-transform:uppercase;letter-spacing:.12em;font-size:13px}
[data-t=sunrise]{--alt:#fff3ea}[data-t=sunrise] .nav{background:#fff}[data-t=sunrise] h1,[data-t=sunrise] h2{font-weight:800}[data-t=sunrise] .hero{min-height:440px}[data-t=sunrise] .card{border-radius:calc(var(--r) + 6px)}
</style>
</head>
<body data-t="{{ $tpl }}" class="{{ $p['dark'] ? 'dk' : '' }}">
<header class="nav"><div class="w">
<a class="brand" href="{{ $nav[0][1] }}">@if($pics['logo'] ?? null)<img src="{{ $imgUrl($pics['logo']) }}" alt="" width="{{ $pics['logo']->width }}" height="{{ $pics['logo']->height }}">@endif<span>{{ $name }}</span></a>
<nav aria-label="Pages">@foreach($nav as [$label, $url, $key])<a href="{{ $url }}" @class(['on' => $page === $key]) @if($page === $key)aria-current="page"@endif>{{ $label }}</a>@endforeach
@if($links['reserve'])<a class="btn sm o" href="{{ $links['reserve'] }}">Reserve a table</a>@endif @if($links['order'])<a class="btn sm" href="{{ $links['order'] }}">Order online</a>@endif</nav>
</div></header>
@yield('content')
<footer><div class="w"><div><b style="font-family:var(--head);font-size:1.2rem">{{ $name }}</b>@if(($brand['address'] ?? '') !== '')<br>{{ $brand['address'] }}@endif @if(($brand['phone'] ?? '') !== '')<br><a href="tel:{{ $brand['phone'] }}">{{ $brand['phone'] }}</a>@endif</div>
<div>@if(($brand['hours'] ?? '') !== ''){{ $brand['hours'] }}<br>@endif @foreach($social as $k => $u)<a href="{{ $u }}" rel="noopener" target="_blank">{{ ucfirst($k) }}</a> @endforeach</div>
@if(($pages['footer'] ?? '') !== '')<div>{{ $pages['footer'] }}</div>@endif</div></footer>
</body></html>
