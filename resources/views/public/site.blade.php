@php($d = $w->design ?? [])
@php($brand = \App\Services\GuestBrandService::clean($d))
@php($pics = \App\Services\GuestBrandService::images('website', $w->id))
@php($imgUrl = fn ($i) => route('web.brandimg', [$w->slug, $i->sha1]))
@php($m = $w->marketing ?? [])
@php($color = $d['color'] ?? '#072D59')
@php($cur = $w->site->currency ?: 'KES')
<!doctype html>
<html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<meta name="csrf-token" content="{{ csrf_token() }}">
<title>{{ ($m['title'] ?? '') ?: $w->name }}</title>
<meta name="description" content="{{ ($m['description'] ?? '') ?: ($d['headline'] ?? $w->name) }}">
<meta property="og:title" content="{{ ($m['title'] ?? '') ?: $w->name }}"><meta property="og:description" content="{{ ($m['description'] ?? '') ?: ($d['headline'] ?? '') }}"><meta name="theme-color" content="{{ $color }}">
<link rel="manifest" href="{{ route('web.manifest', $w->slug) }}"><meta name="mobile-web-app-capable" content="yes"><meta name="apple-mobile-web-app-capable" content="yes"><meta name="apple-mobile-web-app-title" content="{{ \Illuminate\Support\Str::limit($w->name, 24, '') }}"><meta name="apple-mobile-web-app-status-bar-style" content="black-translucent">
<link rel="apple-touch-icon" href="{{ route('web.icon', [$w->slug, 180]) }}">
@include('public._style')@include('public._brand_head')
<link rel="stylesheet" href="https://unpkg.com/leaflet@1.9.4/dist/leaflet.css">
<style>
main{max-width:760px;padding-bottom:120px}
.hero{background:var(--brand);color:#fff;border-radius:16px;padding:20px;margin-top:8px}.hero h1{color:#fff;margin:0}.hero p{margin:6px 0 0;opacity:.92}.hero a{color:#fff}
.status{display:flex;flex-wrap:wrap;align-items:center;gap:8px;margin:12px 0 0}
.pill{display:inline-flex;align-items:center;gap:6px;padding:5px 12px;border-radius:99px;font-size:13px;font-weight:600;background:color-mix(in srgb,var(--ok) 14%,var(--card));color:var(--ok);border:1px solid color-mix(in srgb,var(--ok) 35%,transparent)}
.pill.off{background:color-mix(in srgb,var(--bad) 12%,var(--card));color:var(--bad);border-color:color-mix(in srgb,var(--bad) 35%,transparent)}.pill::before{content:"";width:8px;height:8px;border-radius:50%;background:currentColor}
.pill.tbl{background:var(--card);color:var(--ink);border-color:var(--line)}.pill.tbl::before{display:none}
#install{display:none;border:1.5px solid var(--brand);background:var(--card);color:var(--brand);border-radius:99px;padding:6px 14px;font:600 13px inherit;cursor:pointer}
.chips{position:sticky;top:0;z-index:5;display:flex;gap:8px;overflow-x:auto;padding:10px 0;background:color-mix(in srgb,var(--bg) 94%,transparent);backdrop-filter:blur(8px);scrollbar-width:none;margin:0 -16px;padding-left:16px;padding-right:16px}.chips::-webkit-scrollbar{display:none}
.chip{white-space:nowrap;padding:9px 16px;border:1.5px solid var(--line);border-radius:99px;background:var(--card);color:var(--ink);text-decoration:none;font-size:14px;font-weight:600;transition:all .15s}
.chip.on{background:var(--brand);border-color:var(--brand);color:#fff;box-shadow:0 6px 14px -6px var(--brand)}
h2.cat{font-family:var(--head,"Space Grotesk",Inter,sans-serif);margin:26px 0 2px;font-size:1.35rem;scroll-margin-top:64px;display:flex;align-items:center;gap:10px}
h2.cat::after{content:"";flex:1;height:2px;border-radius:2px;background:linear-gradient(90deg,var(--brand),transparent);opacity:.35}
.item{display:grid;grid-template-columns:1fr 104px;gap:14px;padding:16px 0;border-bottom:1px solid var(--line);align-items:start}
.item .pic{grid-column:2;grid-row:1;width:104px;height:104px;border-radius:16px;overflow:hidden;background:linear-gradient(135deg,var(--brand),color-mix(in srgb,var(--brand) 55%,#000));display:grid;place-items:center;color:rgba(255,255,255,.85);font:700 2rem var(--head,inherit);box-shadow:0 8px 18px -10px rgba(7,13,34,.55)}
.item .pic img{width:100%;height:100%;object-fit:cover;display:block;transition:transform .35s}.item:hover .pic img{transform:scale(1.05)}
.item .t{grid-column:1;grid-row:1;min-width:0}.item b{display:block;font-size:1.02rem;line-height:1.25}.item .d{display:block;margin-top:3px;color:var(--muted);font-size:14px;line-height:1.4;display:-webkit-box;-webkit-line-clamp:3;-webkit-box-orient:vertical;overflow:hidden}
.item .al{margin-top:4px;color:var(--muted);font-size:12px}.price{font-weight:700;white-space:nowrap}
.sizes{display:flex;gap:8px;flex-wrap:wrap;margin-top:10px}.sizes .price{padding:5px 12px;border-radius:99px;background:color-mix(in srgb,var(--brand) 10%,var(--card))}
.add{border:1.5px solid var(--brand);background:transparent;color:var(--ink);border-radius:var(--rb,99px);padding:7px 14px;font:600 14px inherit;cursor:pointer;transition:all .12s}.add:hover,.add:active{background:var(--brand);color:#fff}.add:active{transform:scale(.96)}
.bar{position:fixed;left:0;right:0;bottom:0;padding:10px 16px calc(12px + env(safe-area-inset-bottom));background:linear-gradient(0deg,var(--bg) 60%,transparent);z-index:9}
.bar button{max-width:728px;margin:0 auto;display:flex;justify-content:space-between;align-items:center;background:var(--brand);color:#fff;border-radius:99px;padding:15px 24px;box-shadow:0 14px 30px -10px var(--brand);font-weight:700}
.sheet{position:fixed;inset:0;background:rgba(0,0,0,.5);z-index:20;display:none}.sheet.on{display:block}.panel{position:absolute;right:0;top:0;bottom:0;width:min(520px,100%);background:var(--bg);overflow:auto;padding:16px 16px 40px}
.q{display:inline-flex;align-items:center;gap:8px}.q button{width:30px;height:30px;border-radius:99px;border:1px solid var(--line);background:var(--card);color:var(--ink);font-size:18px;cursor:pointer}
.tot{display:flex;justify-content:space-between;margin:4px 0}.seg{display:flex;gap:8px}.seg label{flex:1;margin:0;border:1px solid var(--line);border-radius:10px;padding:10px;text-align:center;cursor:pointer;background:var(--card)}.seg input{display:none}.seg input:checked+span{font-weight:700}.seg label:has(input:checked){border-color:var(--brand);outline:2px solid var(--brand)}
#map{height:240px;border-radius:12px;border:1px solid var(--line);margin-top:8px}.warn{color:var(--bad);font-size:14px}.small{font-size:13px}
.btn{background:var(--brand);color:#fff}
#offline{display:none;position:fixed;left:50%;top:10px;transform:translateX(-50%);z-index:30;background:var(--ink);color:var(--bg);padding:8px 16px;border-radius:99px;font-size:13px}
#menu.lay-grid{display:grid;grid-template-columns:1fr 1fr;gap:0 14px}#menu.lay-grid h2.cat,#menu.lay-cards h2.cat{grid-column:1/-1}
#menu.lay-grid .item,#menu.lay-cards .item{display:flex;flex-direction:column;border:1px solid var(--line);border-radius:var(--r,16px);background:var(--card);margin-top:12px;overflow:hidden;box-shadow:0 1px 2px rgba(7,13,34,.04),0 10px 24px -14px rgba(7,13,34,.25)}
#menu.lay-grid .item .pic,#menu.lay-cards .item .pic{order:-1;width:100%;border-radius:0;box-shadow:none}#menu.lay-grid .item .pic{height:128px}#menu.lay-cards .item .pic{height:200px}
#menu.lay-grid .item .t,#menu.lay-cards .item .t{padding:12px 14px 14px;flex:1}
@media(max-width:340px){#menu.lay-grid{grid-template-columns:1fr}}

.search{position:relative;margin:14px 0 0}.search input{padding:13px 16px 13px 44px;border-radius:99px;background:var(--card);border:1.5px solid var(--line);box-shadow:0 6px 18px -12px rgba(7,13,34,.35)}
.search::before{content:"";position:absolute;left:17px;top:50%;width:13px;height:13px;margin-top:-9px;border:2px solid var(--muted);border-radius:50%}.search::after{content:"";position:absolute;left:31px;top:50%;width:7px;height:2px;margin-top:6px;background:var(--muted);transform:rotate(45deg)}
.item.gone{opacity:.62}.item.gone .pic img{filter:grayscale(1)}.badge-so{display:inline-block;margin-left:6px;padding:2px 9px;border-radius:99px;background:color-mix(in srgb,var(--bad) 14%,var(--card));color:var(--bad);font-size:11px;font-weight:700;letter-spacing:.03em;text-transform:uppercase;vertical-align:middle}
.pitch{display:inline-block;margin-top:5px;padding:2px 10px;border-radius:99px;background:color-mix(in srgb,var(--brand) 12%,var(--card));color:var(--brand);font-size:12px;font-weight:700}
.add[disabled]{opacity:.5;cursor:not-allowed;border-style:dashed}.inb{display:none;margin-top:8px;font-size:12px;font-weight:700;color:var(--ok)}.inb.on{display:block}
.empty{text-align:center;padding:36px 12px;color:var(--muted)}
.ln{display:grid;grid-template-columns:1fr auto;gap:6px 12px;padding:14px 0;border-bottom:1px solid var(--line)}.ln .nm{min-width:0}.ln .rm{border:0;background:none;color:var(--bad);font:600 13px inherit;cursor:pointer;padding:4px 0}.ln.bad{background:color-mix(in srgb,var(--bad) 8%,transparent)}
.ln .ctl{display:flex;align-items:center;gap:14px;grid-column:1/-1;justify-content:space-between}
.q button{width:34px;height:34px}.q span{min-width:22px;text-align:center;font-weight:700}
.ups{margin:16px 0 0;padding:14px;border-radius:14px;background:color-mix(in srgb,var(--brand) 8%,var(--card));border:1px dashed color-mix(in srgb,var(--brand) 45%,transparent)}.ups h3{margin:0 0 8px;font-size:1rem}
.ups .row2{display:flex;gap:10px;overflow-x:auto;padding-bottom:4px}.ups .u{flex:0 0 150px;background:var(--card);border:1px solid var(--line);border-radius:12px;padding:10px;display:flex;flex-direction:column;gap:6px;font-size:14px}.ups .u b{line-height:1.2}
.pays{display:grid;gap:8px}.pays label.po{display:flex;align-items:center;gap:10px;margin:0;padding:12px 14px;border:1.5px solid var(--line);border-radius:12px;background:var(--card);cursor:pointer;font-weight:600}.pays label.po:has(input:checked){border-color:var(--brand);box-shadow:0 0 0 3px color-mix(in srgb,var(--brand) 16%,transparent)}.pays input{width:auto;margin:0}
.sec-h{font-family:var(--head,inherit);font-size:1.05rem;margin:20px 0 8px}
#toast{position:fixed;left:50%;bottom:92px;transform:translate(-50%,20px);opacity:0;pointer-events:none;z-index:25;max-width:min(560px,92%);background:var(--ink);color:var(--bg);padding:12px 16px;border-radius:16px;font-size:14px;transition:all .25s;box-shadow:0 14px 30px -10px rgba(0,0,0,.5)}#toast.on{opacity:1;transform:translate(-50%,0);pointer-events:auto}
#toast .tc{display:flex;gap:8px;flex-wrap:wrap;margin-top:8px}#toast button{border:1px solid color-mix(in srgb,var(--bg) 60%,transparent);background:transparent;color:var(--bg);border-radius:99px;padding:5px 12px;font:600 13px inherit;cursor:pointer}
@media (prefers-reduced-motion:reduce){*{transition:none!important}}
</style></head>
<body><main>
@php($social = collect(['facebook' => 'Facebook', 'instagram' => 'Instagram', 'x' => 'X', 'tiktok' => 'TikTok'])->filter(fn ($l, $k) => ! empty($m[$k]))->map(fn ($l, $k) => '<a href="'.e($m[$k]).'" rel="noopener" target="_blank">'.$l.'</a>')->implode(' '))
@unless($embed ?? false)@include('public._brand_hero', ['title' => $w->name, 'hero_extra' => $social !== '' ? '<p class="small">'.$social.'</p>' : ''])@endunless
<div class="status"><span class="pill {{ ($open['open'] ?? true) && ($rules['accepting'] ?? true) || $w->mode === 'qr_menu' ? '' : 'off' }}">{{ $w->mode === 'qr_menu' ? 'Menu' : (($open['open'] && $rules['accepting']) ? 'Open for orders' : 'Closed for orders') }}</span>@if($w->mode === 'dine_in' && $table)<span class="pill tbl">Table {{ $table }}</span>@endif<button type="button" id="install">⬇ Install app</button></div>
@if($w->mode === 'qr_menu')<p class="muted">Browse the menu, then tell your server what you would like.</p>
@elseif(! $rules['accepting'])<p class="warn" role="alert">We are not taking online orders right now. You can still look at the menu.</p>
@elseif(! $open['open'])<p class="warn" role="alert">{{ $open['message'] }} You can still look at the menu.</p>@endif
@if($w->mode === 'dine_in')<p id="tableLine" class="muted"></p>@endif
@if($menu['count'] === 0)<p class="muted" style="margin-top:20px">The menu is being updated. Please check back soon.</p>@endif
<div id="toast" role="status" aria-live="polite"></div>
<div id="offline" role="status">You are offline — showing the saved menu</div>
@if($menu['count'] > 0)<div class="search"><input id="q" type="search" placeholder="Search the menu" aria-label="Search the menu" autocomplete="off"></div>@endif
<nav class="chips" aria-label="Menu sections">@foreach($menu['categories'] as $i => $c)<a class="chip" href="#c{{ $i }}">{{ $c['name'] }}</a>@endforeach</nav>
<div id="menu" class="lay-{{ $brand['layout'] }}"></div>
@if($w->mode !== 'qr_menu')
<div class="bar" id="bar" hidden><button class="btn" id="open" type="button"><span id="cnt">0 items</span><span id="sum">0</span></button></div>
<dialog id="choose" style="max-width:420px;width:92%;border-radius:14px;border:1px solid #ccc;padding:18px"></dialog>
<div class="sheet" id="sheet" role="dialog" aria-modal="true" aria-label="Your order"><div class="panel">
<div style="display:flex;justify-content:space-between;align-items:center"><h1 style="margin:0">Your order</h1><button type="button" class="add" id="close">Close</button></div>
<div id="lines"></div><div id="ups" class="ups" hidden></div>
<div class="card" id="checkout">
@if($w->mode === 'delivery')
<div class="seg" role="radiogroup" aria-label="Delivery or collection">@if($rules['delivery'])<label><input type="radio" name="mode" value="delivery" checked><span>Delivery</span></label>@endif @if($rules['pickup'])<label><input type="radio" name="mode" value="pickup" @checked(! $rules['delivery'])><span>Collection</span></label>@endif</div>
<div id="addr"><label for="street">Delivery address</label><input id="street" autocomplete="street-address" maxlength="120" placeholder="Street, building, house number"><label for="landmark">Landmark (optional)</label><input id="landmark" maxlength="80">
@if($zones->isNotEmpty() && $zones->contains(fn ($z) => ($z->data['shape'] ?? 'district') === 'district'))<label for="district">Area</label><select id="district"><option value="">Choose your area</option>@foreach($zones->flatMap(fn ($z) => array_map('trim', explode(',', (string) ($z->data['areas'] ?? ''))))->filter()->unique()->sort() as $a)<option>{{ $a }}</option>@endforeach</select>@endif
@if($zones->contains(fn ($z) => in_array($z->data['shape'] ?? 'district', ['radius', 'polygon'])))<p class="small muted" style="margin:8px 0 0">Pin your delivery point so we can check we deliver there.</p><button type="button" class="add" id="loc">Use my location</button><div id="map"></div>@endif
<p id="zoneMsg" class="small" aria-live="polite"></p></div>
@elseif($w->mode === 'dine_in')
<div id="tablePick" @if($table) hidden @endif><label for="tableSel">Your table number</label><input id="tableSel" list="tableList" maxlength="20" autocomplete="off" placeholder="For example 12"><datalist id="tableList">@foreach($tables as $t)<option value="{{ $t }}">@endforeach</datalist></div>
@endif
<div class="hp" aria-hidden="true"><label>Website<input id="hp" tabindex="-1" autocomplete="off"></label></div>
@php($ask = $w->mode === 'dine_in' ? (array) ($w->user_fields ?? []) : ['name', 'phone', 'email', 'notes'])
@if(in_array('name', $ask) || ($w->mode === 'dine_in' && ! $table))<label for="cname">Your name</label><input id="cname" autocomplete="name" maxlength="100">@endif
@if(in_array('phone', $ask) || $w->mode !== 'dine_in' || in_array('mpesa', (array) $w->payments))<label for="cphone">Phone</label><input id="cphone" inputmode="tel" autocomplete="tel" maxlength="30">@endif
@if(in_array('email', $ask))<label for="cemail">Email (optional)</label><input id="cemail" type="email" autocomplete="email" maxlength="120">@endif
@if(in_array('notes', $ask))<label for="cnotes">Notes for the kitchen (optional)</label><textarea id="cnotes" rows="2" maxlength="250"></textarea>@endif
@php($pays = collect($w->payments ?: ['cash'])->filter(fn ($p) => ! (($p === 'mpesa' && ! $mpesa) || ($p === 'card' && ! $card)))->values())
<h3 class="sec-h">Payment</h3>
@if($pays->isEmpty())<p class="warn" role="alert">No payment method is available right now. Please try again later or speak to us.</p>
@else<div class="pays" role="radiogroup" aria-label="How would you like to pay?">@foreach($pays as $i => $p)<label class="po"><input type="radio" name="pay" value="{{ $p }}" @checked($i === 0)> <span>{{ ['cash' => $w->mode === 'delivery' ? 'Cash on delivery / at collection' : 'Cash (to the waiter or at the counter)', 'card_on_delivery' => 'Card on delivery / at the counter', 'mpesa' => 'M-Pesa (a request is sent to your phone)', 'card' => 'Card online'][$p] ?? ucfirst($p) }}</span></label>@endforeach</div>@endif
@if($w->mode !== 'qr_menu')
<div id="rewards" style="margin-top:12px;padding:12px;border:1px solid rgba(128,128,128,.35);border-radius:12px">
<div id="rwOut"><b>Rewards</b><p class="small muted" style="margin:4px 0 8px">Sign in with your email to collect points, get member offers and use your points on this order. We create your rewards account the first time. Combo prices apply to everyone.</p>
<label for="rwEmail">Email</label><input id="rwEmail" type="email" autocomplete="email" maxlength="190"><button type="button" class="add" id="rwSend" style="margin-top:6px">Email me a code</button>
<div id="rwCodeBox" hidden><label for="rwCode">Six-digit code</label><input id="rwCode" inputmode="numeric" maxlength="10" autocomplete="one-time-code"><label class="check" style="font-weight:500"><input type="checkbox" id="rwMk"> Send me offers by email (optional)</label><button type="button" class="add" id="rwVerify" style="margin-top:6px">Sign in</button></div>
<p class="small" id="rwMsg" role="status" aria-live="polite"></p></div>
<div id="rwIn" hidden><b id="rwHi"></b><p class="small muted" id="rwPts" style="margin:4px 0"></p><div id="rwUse" hidden><label for="rwRedeem">Use points on this order</label><input id="rwRedeem" type="number" min="0" step="1" value="0" style="max-width:160px"><span class="small muted" id="rwMax"></span></div><button type="button" class="add" id="rwOutBtn" style="margin-top:6px">Sign out</button></div>
</div>
@endif
<div id="totals" style="margin-top:12px"></div>
<p id="msg" class="err" role="alert"></p>
<button class="btn" id="place" type="button" @disabled(! $open['open'] || ! $rules['accepting'] || $pays->isEmpty())>Place order</button>
</div></div></div>
@endif
</main>
<script src="https://unpkg.com/leaflet@1.9.4/dist/leaflet.js"></script>
<script>
(function(){
const CLOSED=@json(! $open['open'] || ! $rules['accepting']), GENERAL=@json($w->mode === 'dine_in' && ! $table), MENU=@json($menu['categories']), CUR=@json($cur), MODE=@json($w->mode), URLS={quote:@json(route('web.quote',$w->slug)),place:@json(route('web.place',$w->slug)),code:@json(route('web.member.code',$w->slug)),verify:@json(route('web.member.verify',$w->slug)),me:@json(route('web.member.me',$w->slug))}, KEY=@json($key);
let TABLE=@json($table), HOME=@json($siteLat !== null ? [(float)$siteLat,(float)$siteLng] : null), cart=[], lat=null, lng=null, mapOn=false, qTimer=null;
const $=id=>document.getElementById(id), fmt=n=>CUR+' '+Number(n).toLocaleString(undefined,{minimumFractionDigits:2,maximumFractionDigits:2});
function h(t,a,...k){const e=document.createElement(t);for(const x in (a||{}))x==='class'?e.className=a[x]:x.startsWith('on')?e[x]=a[x]:e.setAttribute(x,a[x]);k.flat().forEach(c=>e.append(c instanceof Node?c:String(c??'')));return e;}
// ---- menu
const root=$('menu'), ITEMS={}, CARDS=[], HEADS=[];
MENU.forEach(c=>c.items.forEach(it=>{it.cat=c.name;ITEMS[it.sku]=it;}));
MENU.forEach((c,ci)=>{const head=h('h2',{class:'cat',id:'c'+ci},c.name);root.append(head);const group={head,cards:[]};HEADS.push(group);c.items.forEach(it=>{
  const t=h('div',{class:'t'},h('b',{},it.name,it.sold_out?h('span',{class:'badge-so'},'Sold out'):''),it.pitch?h('span',{class:'pitch'},it.pitch):'',it.description?h('span',{class:'d'},it.description):'',it.allergens?h('div',{class:'al'},'Allergens: '+it.allergens):'');
  const sz=h('div',{class:'sizes'});
  it.sizes.forEach(s=>{const label=(s.size?s.size+' · ':'')+fmt(s.price);sz.append(MODE==='qr_menu'?h('span',{class:'price'},label):it.sold_out?h('button',{class:'add',type:'button',disabled:'disabled'},label):h('button',{class:'add',type:'button','aria-label':'Add '+it.name+' '+label,onclick:()=>(it.groups&&it.groups.length)?choose(it,s):add(it,s,[])},'+ '+label));});
  t.append(sz);const inb=h('div',{class:'inb'});t.append(inb);
  const card=h('div',{class:'item'+(it.sold_out?' gone':'')},h('div',{class:'pic'},it.image?h('img',{src:it.image,alt:it.name,loading:'lazy',decoding:'async'}):(it.name||'?').trim().charAt(0).toUpperCase()),t);
  card._text=(it.name+' '+(it.description||'')+' '+c.name).toLowerCase();card._inb=inb;card._it=it;CARDS.push(card);group.cards.push(card);root.append(card);});});
const qbox=$('q');
if(qbox)qbox.addEventListener('input',()=>{const v=qbox.value.trim().toLowerCase();HEADS.forEach(g=>{let n=0;g.cards.forEach(c=>{const ok=!v||c._text.includes(v);c.hidden=!ok;ok&&n++;});g.head.hidden=!n;});});
// ---- the chip row follows the section on screen
const chips=[...document.querySelectorAll('.chips .chip')];
if('IntersectionObserver' in window&&chips.length){const io=new IntersectionObserver(es=>{es.forEach(e=>{if(e.isIntersecting){chips.forEach(c=>c.classList.toggle('on',c.getAttribute('href')==='#'+e.target.id));const on=document.querySelector('.chips .chip.on');on&&on.scrollIntoView({inline:'center',block:'nearest'});}});},{rootMargin:'-20% 0px -70% 0px'});document.querySelectorAll('h2.cat').forEach(x=>io.observe(x));}
chips[0]&&chips[0].classList.add('on');
// ---- installable app + offline copy of the menu
(function(){
  if('serviceWorker' in navigator){navigator.serviceWorker.register({!! json_encode(route('web.sw', $w->slug), JSON_UNESCAPED_SLASHES) !!},{scope:{!! json_encode(parse_url(route('web.show', $w->slug), PHP_URL_PATH).'/', JSON_UNESCAPED_SLASHES) !!}}).catch(()=>{});}
  const off=document.getElementById('offline'),sync=()=>{off.style.display=navigator.onLine?'none':'block';};addEventListener('online',sync);addEventListener('offline',sync);sync();
  const ins=document.getElementById('install');let ev=null;
  addEventListener('beforeinstallprompt',e=>{e.preventDefault();ev=e;ins.style.display='inline-block';});
  ins.onclick=async()=>{if(!ev)return;ev.prompt();await ev.userChoice;ev=null;ins.style.display='none';};
  if(/iphone|ipad/i.test(navigator.userAgent)&&!navigator.standalone){ins.style.display='inline-block';ins.onclick=()=>alert('To install: tap the Share button, then "Add to Home Screen".');}
})();
if(MODE==='qr_menu')return;
// ---- cart
function add(it,s,mods,quiet){if(it.sold_out)return;const sig=mods.map(m=>m.group+':'+m.option).sort().join(',');const k=it.sku+'|'+s.size+'|'+sig;const l=cart.find(x=>x.k===k);const each=s.price+mods.reduce((a,m)=>a+m.price,0);l?l.qty=Math.min(50,l.qty+1):cart.push({k,sku:it.sku,name:it.name,size:s.size,mods,price:each,qty:1});render();if(!quiet)toast(it);}
function quickAdd(it){const s=it.sizes[0];(it.groups&&it.groups.some(g=>g.min>0))?choose(it,s):add(it,s,[],true);}
// ---- upselling: what the venue pairs with the items in the basket, else a course the basket is missing
function suggestions(base){
  const inCart=new Set(cart.map(l=>l.sku)),out=[],push=x=>{if(x&&!x.sold_out&&!inCart.has(x.sku)&&!out.includes(x))out.push(x);};
  (base?[base]:cart.map(l=>ITEMS[l.sku])).forEach(it=>it&&(it.goes_with||[]).forEach(k=>push(ITEMS[k])));
  if(!base&&out.length<3){const has=new Set(cart.map(l=>(ITEMS[l.sku]||{}).course||''));
    ['Beverages','Dessert'].forEach(w=>{if(!has.has(w))Object.values(ITEMS).filter(x=>x.course===w).slice(0,2).forEach(push);});}
  return out.slice(0,4);
}
let toastT=null;
function toast(it){
  const t=$('toast'),sg=suggestions(it);clearTimeout(toastT);t.replaceChildren(h('div',{},'Added '+it.name+' to your basket'));
  if(sg.length){t.append(h('div',{class:'small',style:'opacity:.85;margin-top:6px'},'Goes well with:'),h('div',{class:'tc'},sg.map(x=>h('button',{type:'button',onclick:()=>{quickAdd(x);}},'+ '+x.name+' '+fmt(x.sizes[0].price)))));}
  t.classList.add('on');toastT=setTimeout(()=>t.classList.remove('on'),sg.length?6500:1800);
}
// ---- choices (modifier groups): a small dialog, defaults ticked, limits enforced as the guest picks
function choose(it,s){
  const dlg=$('choose');dlg.replaceChildren();const err=h('p',{class:'err',role:'alert'});
  const picks=[];
  dlg.append(h('h2',{style:'margin-top:0'},it.name+(s.size?' · '+s.size:'')));
  it.groups.forEach(g=>{
    const single=g.max===1,fs=h('fieldset',{style:'border:0;padding:0;margin:0 0 12px'},h('legend',{style:'font-weight:700'},g.name+(g.min>0?' (choose '+(g.min===1&&single?'one':'at least '+g.min)+')':g.max?' (up to '+g.max+')':' (optional)')));
    g.options.forEach((o,i)=>{const inp=h('input',{type:single?'radio':'checkbox',name:'g_'+g.code,value:o.name});if(o.default||(single&&g.min>0&&i===0&&!g.options.some(x=>x.default)))inp.checked=true;picks.push({g,o,inp});
      fs.append(h('label',{class:'check',style:'font-weight:500'},inp,' '+o.name+(o.price>0?' (+'+fmt(o.price)+')':'')));});
    dlg.append(fs);});
  dlg.append(err,h('div',{style:'display:flex;gap:8px'},h('button',{class:'btn',type:'button',onclick:()=>{
    const mods=[];for(const g of it.groups){const on=picks.filter(p=>p.g===g&&p.inp.checked);
      if(on.length<g.min){err.textContent='Please choose '+(g.min===1?'one option':'at least '+g.min)+' for '+g.name+'.';return;}
      if(g.max!==null&&on.length>g.max){err.textContent='You can choose at most '+g.max+' for '+g.name+'.';return;}
      on.forEach(p=>mods.push({group:g.code,option:p.o.name,price:p.o.price,groupName:g.name}));}
    dlg.close();add(it,s,mods);}},'Add to order'),h('button',{class:'add',type:'button',onclick:()=>dlg.close()},'Cancel')));
  dlg.showModal();
}
function total(){return cart.reduce((a,l)=>a+l.price*l.qty,0);}
function render(){
  const n=cart.reduce((a,l)=>a+l.qty,0);$('bar').hidden=!n;$('cnt').textContent=n+(n===1?' item':' items');$('sum').textContent=fmt(total());
  const box=$('lines');box.replaceChildren();
  if(!cart.length)box.append(h('div',{class:'empty'},'Your basket is empty. Add something from the menu.'));
  cart.forEach(l=>{const it=ITEMS[l.sku],gone=it&&it.sold_out;box.append(h('div',{class:'ln'+(gone?' bad':'')},
    h('div',{class:'nm'},h('b',{},l.name),l.size?h('span',{class:'muted small'},' · '+l.size):'',gone?h('span',{class:'badge-so'},'Sold out'):'',(l.mods&&l.mods.length)?h('div',{class:'muted small'},l.mods.map(m=>m.option).join(', ')):''),
    h('span',{class:'price'},fmt(l.price*l.qty)),
    h('div',{class:'ctl'},h('div',{class:'q'},h('button',{type:'button','aria-label':'Less of '+l.name,onclick:()=>{l.qty--;if(l.qty<1)cart.splice(cart.indexOf(l),1);render();}},'−'),h('span',{'aria-live':'polite'},l.qty),h('button',{type:'button','aria-label':'More of '+l.name,onclick:()=>{if(l.qty<50)l.qty++;render();}},'+')),
      h('button',{type:'button',class:'rm','aria-label':'Remove '+l.name,onclick:()=>{cart.splice(cart.indexOf(l),1);render();}},'Remove'))));});
  if(cart.length>1)box.append(h('button',{type:'button',class:'rm',style:'margin-top:8px;border:0;background:none;color:var(--muted);cursor:pointer',onclick:()=>{if(confirm('Remove everything from your basket?')){cart.length=0;render();}}},'Clear basket'));
  const ups=$('ups'),sg=cart.length?suggestions():[];ups.hidden=!sg.length;ups.replaceChildren();
  if(sg.length){ups.append(h('h3',{},'Make it complete'),h('div',{class:'row2'},sg.map(x=>h('div',{class:'u'},h('b',{},x.name),x.pitch?h('span',{class:'small muted'},x.pitch):'',h('span',{class:'price'},fmt(x.sizes[0].price)),h('button',{class:'add',type:'button',onclick:()=>quickAdd(x)},'+ Add')))));}
  CARDS.forEach(c=>{const q=cart.filter(l=>l.sku===c._it.sku).reduce((a,l)=>a+l.qty,0);c._inb.textContent=q?q+' in your basket':'';c._inb.classList.toggle('on',q>0);});
  const bad=cart.some(l=>ITEMS[l.sku]&&ITEMS[l.sku].sold_out);const pb=$('place');if(pb&&!CLOSED)pb.disabled=bad||!document.querySelector('input[name=pay]');
  if(!cart.length&&$('sheet').classList.contains('on'))$('sheet').classList.remove('on');
  quoteSoon();
}
// ---- an open page learns what has sold out meanwhile
{const poll=async()=>{try{const r=await fetch(@json(route('web.stock',$w->slug)),{headers:{Accept:'application/json'}});const j=await r.json();const off=new Set(j.sold_out||[]);let ch=false;Object.values(ITEMS).forEach(it=>{const v=off.has(it.sku);if(v!==!!it.sold_out){it.sold_out=v;ch=true;}});
  if(ch){CARDS.forEach(c=>{const it=c._it;c.classList.toggle('gone',!!it.sold_out);c.querySelectorAll('.sizes .add').forEach(b=>b.disabled=!!it.sold_out);const bd=c.querySelector('.badge-so');if(it.sold_out&&!bd)c.querySelector('b').append(h('span',{class:'badge-so'},'Sold out'));if(!it.sold_out&&bd)bd.remove();});if(typeof render==='function'&&MODE!=='qr_menu')render();}}catch(e){}};setInterval(poll,60000);}
$('open').onclick=()=>{$('sheet').classList.add('on');setupMap();quoteSoon();};$('close').onclick=()=>$('sheet').classList.remove('on');
// ---- table line (dine-in)
function tableNow(){return MODE==='dine_in'?(TABLE||($('tableSel')?$('tableSel').value.trim():'')):'';}
if(MODE==='dine_in'){const tl=$('tableLine');tl.textContent=TABLE?'You are ordering for table '+TABLE+'.':'Enter your name and table number when you order and we will start a tab for you.';}
// ---- delivery
const modeNow=()=>MODE==='delivery'?(document.querySelector('input[name=mode]:checked')||{}).value||'delivery':MODE;
document.querySelectorAll('input[name=mode]').forEach(r=>r.onchange=()=>{$('addr')&&($('addr').hidden=modeNow()!=='delivery');quoteSoon();});
function setupMap(){
  if(mapOn||!$('map')||typeof L==='undefined')return;mapOn=true;const c=HOME||[-1.2921,36.8219];const map=L.map('map').setView(c,13);L.tileLayer('https://tile.openstreetmap.org/{z}/{x}/{y}.png',{maxZoom:19,attribution:'© OpenStreetMap'}).addTo(map);let mk=null;
  const pin=(a,b)=>{lat=a;lng=b;mk?mk.setLatLng([a,b]):mk=L.marker([a,b]).addTo(map);quoteSoon();};
  map.on('click',e=>pin(e.latlng.lat,e.latlng.lng));
  $('loc').onclick=()=>navigator.geolocation?navigator.geolocation.getCurrentPosition(p=>{map.setView([p.coords.latitude,p.coords.longitude],16);pin(p.coords.latitude,p.coords.longitude);},()=>{$('zoneMsg').textContent='We could not get your location. Tap the map to pin it.';}):0;
  setTimeout(()=>map.invalidateSize(),200);
}
// ---- quote and order
function body(extra){
  return Object.assign({mode:modeNow(),general:GENERAL,lines:cart.map(l=>({sku:l.sku,size:l.size,qty:l.qty,mods:(l.mods||[]).map(m=>({group:m.group,option:m.option}))})),lat:lat,lng:lng,district:$('district')?$('district').value:'',table:tableNow(),idem:KEY,website:$('hp').value,
    customer:{name:$('cname')?$('cname').value:'',phone:$('cphone')?$('cphone').value:'',email:$('cemail')?$('cemail').value:'',notes:$('cnotes')?$('cnotes').value:''},
    address:{street:$('street')?$('street').value:'',landmark:$('landmark')?$('landmark').value:''},payment_method:(document.querySelector('input[name=pay]:checked')||{}).value||'cash',member:MEMBER,redeem_points:$('rwRedeem')?parseInt($('rwRedeem').value||'0',10)||0:0},extra||{});
}
const csrf=document.querySelector('meta[name=csrf-token]').content;
// ---- rewards: sign in with an emailed code (the same sign-in as the loyalty app); the browser remembers it
let MEMBER='';const MKEY='mensa-member-'+location.pathname;
try{MEMBER=localStorage.getItem(MKEY)||localStorage.getItem('mensa-member-app')||'';}catch(e){}
function setMember(t){MEMBER=t||'';try{t?localStorage.setItem(MKEY,t):localStorage.removeItem(MKEY);}catch(e){}}
function showMember(j){
  if(!$('rewards'))return;const on=!!(j&&j.ok);
  $('rwOut').hidden=on;$('rwIn').hidden=!on;if(!on){return;}
  $('rwHi').textContent='Hi '+(j.name||'there')+'!';$('rwPts').textContent=j.points+' points'+(j.tier?' · '+j.tier:'');
  if($('cname')&&!$('cname').value&&j.full_name)$('cname').value=j.full_name;
}
if($('rewards')){
  $('rwSend').onclick=async()=>{const {j}=await post(URLS.code,{email:$('rwEmail').value});$('rwMsg').textContent=j.message||'Enter a valid email address.';if(j.ok)$('rwCodeBox').hidden=false;};
  $('rwVerify').onclick=async()=>{const {ok,j}=await post(URLS.verify,{email:$('rwEmail').value,code:$('rwCode').value,marketing:$('rwMk').checked});$('rwMsg').textContent=ok?'':(j.message||'That code did not work.');if(ok){setMember(j.token);showMember(j);quoteSoon();}};
  $('rwOutBtn').onclick=()=>{setMember('');$('rwRedeem').value=0;showMember(null);$('rwCodeBox').hidden=true;quoteSoon();};
  if(MEMBER)post(URLS.me,{member:MEMBER}).then(({ok,j})=>{if(ok)showMember(j);else setMember('');});
}
async function post(url,b){const r=await fetch(url,{method:'POST',headers:{'Content-Type':'application/json',Accept:'application/json','X-CSRF-TOKEN':csrf},body:JSON.stringify(b)});let j={};try{j=await r.json();}catch(e){}return {ok:r.ok&&j.ok,j};}
function quoteSoon(){clearTimeout(qTimer);qTimer=setTimeout(quote,350);}
async function quote(){
  const box=$('totals');if(!box||!cart.length)return;
  const {ok,j}=await post(URLS.quote,body());box.replaceChildren();
  if(!ok){const zm=$('zoneMsg');const m=j.message||'Please check your order.';if(modeNow()==='delivery'&&j.errors&&j.errors.address){zm&&(zm.textContent=m);zm&&(zm.className='small warn');box.append(h('div',{class:'tot'},h('span',{},'Subtotal'),h('span',{},fmt(total()))));}else{zm&&(zm.textContent='');box.append(h('p',{class:'warn small'},m));}return;}
  if($('zoneMsg')){$('zoneMsg').className='small';$('zoneMsg').textContent=j.zone_name?'We deliver to you ('+j.zone_name+').':'';}
  box.append(h('div',{class:'tot'},h('span',{},'Subtotal'),h('span',{},fmt(j.subtotal))));
  if(j.mode==='delivery')box.append(h('div',{class:'tot'},h('span',{},'Delivery'),h('span',{},j.fee>0?fmt(j.fee):'Free')));
  const L=j.loyalty||{};
  if(j.surcharge>0)box.append(h('div',{class:'tot'},h('span',{},'Surcharge'),h('span',{},'+'+fmt(j.surcharge))));
  if(j.discount>0){box.append(h('div',{class:'tot'},h('span',{},'Offers, combos and points'),h('span',{},'-'+fmt(j.discount))));if(L.label)box.append(h('p',{class:'small muted',style:'margin:0 0 6px'},L.label.replace(/^Loyalty: /,'')));}
  (L.gifts||[]).forEach(g=>box.append(h('p',{class:'small',style:'margin:0 0 6px'},'Gift: '+g)));
  (L.messages||[]).forEach(m=>box.append(h('p',{class:'small muted',style:'margin:0 0 6px'},m)));
  if(L.member&&$('rwUse')){$('rwUse').hidden=!(L.member.max_points>0||L.redeem.points>0);$('rwMax').textContent=' up to '+L.member.max_points+' points ('+fmt(L.member.max_points*L.member.point_value)+')';$('rwRedeem').max=L.member.max_points;$('rwPts').textContent=L.member.points+' points'+(L.member.tier?' · '+L.member.tier:'');}
  if(L.bonus_points>0)box.append(h('p',{class:'small',style:'margin:0 0 6px'},'You will earn '+L.bonus_points+' bonus points with this order.'));
  box.append(h('div',{class:'tot price'},h('span',{},'Total'),h('span',{},fmt(j.total))));
}
$('place').onclick=async()=>{
  const b=$('place');$('msg').textContent='';b.disabled=true;b.textContent='Placing your order…';
  const {ok,j}=await post(URLS.place,body());
  if(ok){if(j.pay&&j.pay.redirect){(window.top||window).location.href=j.pay.redirect;}else location.href=j.url;return;}
  b.disabled=!!CLOSED;b.textContent='Place order';$('msg').textContent=j.message||'Something went wrong. Please try again.';
};
document.querySelectorAll('#checkout input,#checkout select').forEach(e=>e.addEventListener('change',quoteSoon));
if($('rwRedeem'))$('rwRedeem').addEventListener('input',quoteSoon);
render();
})();
</script></body></html>
