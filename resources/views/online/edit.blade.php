@extends('layouts.app')
@section('title', $w ? $w->name : 'Add website')
@section('content')
<h1>{{ $w ? $w->name : 'Add a website' }}</h1>
<p class="sub"><a href="{{ route('online.index') }}">← Websites</a> @if($w)· <a href="{{ $w->url() }}" target="_blank" rel="noopener">{{ $w->url() }}</a> · <a href="{{ route('online.qr', $w) }}">QR codes</a>@endif</p>
@if(session('ok'))<p class="ok">{{ session('ok') }}</p>@endif
@if($errors->any())<p class="err" role="alert">{{ $errors->first() }}</p>@endif
@php($tabs = ['main' => 'Main', 'site' => 'Website pages', 'pages' => 'Page builder', 'design' => 'Design', 'marketing' => 'Marketing & SEO', 'payments' => 'Orders & payments', 'hours' => 'Opening hours', 'dine' => 'Dine-in'])
@if($w)<div style="display:flex;gap:6px;flex-wrap:wrap;margin-bottom:12px">@foreach($tabs as $k => $l)@if($k !== 'dine' || $w->mode === 'dine_in')@if(! in_array($k, ['payments', 'hours']) || $w->mode !== 'qr_menu')<a class="btn sm {{ $tab === $k ? 'primary' : '' }}" href="{{ route('online.edit', [$w, 'tab' => $k]) }}">{{ $l }}</a>@endif @endif @endforeach</div>@endif
@php($t = $w ? $tab : 'main')
@php($d = $w?->design ?? [])
@php($m = $w?->marketing ?? [])
<form class="card" method="post" action="{{ $w ? route('online.update', $w) : route('online.store') }}" style="max-width:720px">@csrf<input type="hidden" name="tab" value="{{ $t }}">
@if($t === 'main')
<label>Name</label><input name="name" value="{{ old('name', $w?->name) }}" required maxlength="100">
<label>Address of the website</label><div style="display:flex;align-items:center;gap:6px"><span class="muted">{{ url('/w') }}/</span><input name="slug" value="{{ old('slug', $w?->slug) }}" required pattern="[a-z0-9](?:[a-z0-9-]*[a-z0-9])?" placeholder="my-restaurant"></div>
<p class="muted">Lower-case letters, digits and hyphens. This is the link on the QR code.</p>
<label>Mode</label><select name="mode">@foreach(\App\Models\Website::MODES as $k => $l)<option value="{{ $k }}" @selected(old('mode', $w?->mode ?? 'qr_menu') === $k)>{{ $l }}</option>@endforeach</select>
<p class="muted">QR menu: guests browse and tell the waiter. Delivery / Collection: guests order and pay online or on delivery. Dine-in: guests order from the table; each table has its own QR code.</p>
<label>Outlet</label><select name="site_id">@foreach($sites as $s)<option value="{{ $s->id }}" @selected((int) old('site_id', $w?->site_id) === $s->id)>{{ $s->name }}</option>@endforeach</select>
<label>Menu</label><select name="menu_id"><option value="">Auto-generate: everything the outlet sells</option>@foreach($menus as $mn)<option value="{{ $mn->id }}" @selected((int) old('menu_id', $w?->menu_id) === $mn->id)>{{ $mn->name }}</option>@endforeach</select>
<p class="muted">Prices come from the outlet's price lists; an item with no price, or switched off at the outlet (Site menu), is not shown. <a href="{{ route('online.menu.create') }}">Make a web menu</a>.@if($w) Showing {{ $preview }} item(s) now.@endif</p>
<label>Own domain (optional)</label><input name="domain" value="{{ old('domain', $w?->domain) }}" placeholder="menu.myrestaurant.com"><p class="muted">Point the domain at this Back Office. It is only shown on the QR page as the address to print.</p>
@if($w)<label class="check"><input type="checkbox" name="is_active" value="1" @checked($w->is_active)> Website is on</label>@endif
@elseif($t === 'site')
@php($feat = \App\Services\SiteTemplates::features($w))
@php($pg = \App\Services\SiteTemplates::pages($w))
@php($raw = $w->site_pages ?? [])
<p class="muted">Turn this ordering link into a full website with pages for the home, menu, events and contact. Without it, the link stays the ordering page only. Your logo, cover photo and gallery come from the <a href="{{ route('online.edit', [$w, 'tab' => 'design']) }}">Design</a> tab. @if($feat['site'])The site: <a href="{{ route('site.home', $w->slug) }}" target="_blank" rel="noopener">{{ route('site.home', $w->slug) }}</a>@endif</p>
<label>What the website shows</label>
@foreach(\App\Services\SiteTemplates::FEATURES as $k => $l)<label class="check"><input type="checkbox" name="features[{{ $k }}]" value="1" @checked($feat[$k])> {{ $l }}</label>@endforeach
<label>Template</label>
<div style="display:grid;grid-template-columns:repeat(auto-fill,minmax(200px,1fr));gap:10px">@foreach(\App\Services\SiteTemplates::ALL as $k => $tp)<label class="card" style="cursor:pointer;margin:0;padding:10px"><input type="radio" name="template" value="{{ $k }}" @checked(\App\Services\SiteTemplates::template($w) === $k)> <b>{{ $tp['name'] }}</b>
<span style="display:flex;gap:4px;margin:6px 0"><i style="width:34px;height:14px;border-radius:4px;background:{{ $tp['color'] }}"></i><i style="width:34px;height:14px;border-radius:4px;background:{{ $tp['accent'] }}"></i></span><span class="muted" style="font-size:13px">{{ $tp['blurb'] }}</span></label>@endforeach</div>
<label>Colours and fonts</label>
<label class="check"><input type="radio" name="site_pages[colors]" value="template" @checked($pg['colors'] === 'template')> Use the template's own colours</label>
<label class="check"><input type="radio" name="site_pages[colors]" value="brand" @checked($pg['colors'] === 'brand')> Use my colours, font and shape from the Design tab</label>
<h3>Home page</h3>
<label>Main heading</label><input name="site_pages[hero_title]" maxlength="90" value="{{ old('site_pages.hero_title', $raw['hero_title'] ?? '') }}" placeholder="{{ $w->name }}">
<label>Line under it</label><input name="site_pages[hero_sub]" maxlength="160" value="{{ old('site_pages.hero_sub', $raw['hero_sub'] ?? '') }}" placeholder="{{ $pg['hero_sub'] }}">
<label>Main button</label><select name="site_pages[hero_cta]">@foreach(\App\Services\SiteTemplates::CTA as $k => $l)<option value="{{ $k }}" @selected($pg['hero_cta'] === $k)>{{ $l }}</option>@endforeach</select>
<label>About title</label><input name="site_pages[about_title]" maxlength="60" value="{{ old('site_pages.about_title', $raw['about_title'] ?? '') }}" placeholder="Our story">
<label>About text</label><textarea name="site_pages[about_text]" rows="4" maxlength="900" placeholder="{{ $pg['about_text'] }}">{{ old('site_pages.about_text', $raw['about_text'] ?? '') }}</textarea>
<label>Three highlights <span class="muted">(title and a short line each)</span></label>
@for($i = 0; $i < 3; $i++)<div class="row"><input name="site_pages[highlights][{{ $i }}][title]" maxlength="50" placeholder="Title" value="{{ old("site_pages.highlights.$i.title", $pg['highlights'][$i]['title'] ?? '') }}"><input name="site_pages[highlights][{{ $i }}][text]" maxlength="160" placeholder="Short line" value="{{ old("site_pages.highlights.$i.text", $pg['highlights'][$i]['text'] ?? '') }}"></div>@endfor
<label>Offers and specials <span class="muted">(tag, title and a short line; up to four)</span></label>
@for($i = 0; $i < 4; $i++)<div class="row"><input name="site_pages[offers][{{ $i }}][tag]" maxlength="20" placeholder="Tag, e.g. Lunch" style="max-width:130px" value="{{ old("site_pages.offers.$i.tag", $pg['offers'][$i]['tag'] ?? '') }}"><input name="site_pages[offers][{{ $i }}][title]" maxlength="60" placeholder="Title" value="{{ old("site_pages.offers.$i.title", $pg['offers'][$i]['title'] ?? '') }}"><input name="site_pages[offers][{{ $i }}][text]" maxlength="160" placeholder="Short line" value="{{ old("site_pages.offers.$i.text", $pg['offers'][$i]['text'] ?? '') }}"></div>@endfor
<label>Contact email shown on the Contact page</label><input type="email" name="site_pages[email]" maxlength="120" value="{{ old('site_pages.email', $raw['email'] ?? '') }}">
<label>Line at the bottom of every page</label><input name="site_pages[footer]" maxlength="200" value="{{ old('site_pages.footer', $raw['footer'] ?? '') }}">
<p class="muted">Address, phone, opening hours and social links come from the Design and Marketing tabs. Events on the Events page are chosen on each event's ticket page.</p>
@elseif($t === 'pages')
@php($pg = \App\Services\SiteTemplates::pages($w))
@php($custom = \App\Services\SiteTemplates::customPages($w))
@php($homeNow = \App\Services\SiteTemplates::homeSections($w))
@php($imgOpts = collect([['Cover picture', $pics['cover'] ?? null], ['Logo', $pics['logo'] ?? null]])->filter(fn ($x) => $x[1])->merge(collect($pics['gallery'] ?? [])->values()->map(fn ($g, $i) => [$g->caption ?: 'Gallery picture '.($i + 1), $g])))
<p class="muted">Arrange the home page and add your own pages (for example Catering, Private dining or Our team). Pictures come from the <a href="{{ route('online.edit', [$w, 'tab' => 'design']) }}">Design</a> tab. Save to see the changes at <a href="{{ route('site.home', $w->slug) }}" target="_blank" rel="noopener">{{ route('site.home', $w->slug) }}</a>.</p>
<h3>Home page sections</h3>
<p class="muted">Lower numbers come first. Untick a section to hide it. Gallery and events also follow their switches on the Website pages tab.</p>
@foreach(\App\Services\SiteTemplates::HOME_SECTIONS as $k => $l)
<div class="row" style="align-items:center"><label class="check" style="flex:1"><input type="checkbox" name="site_pages[home][{{ $k }}][show]" value="1" @checked(in_array($k, $homeNow, true))> {{ $l }}</label><input type="number" name="site_pages[home][{{ $k }}][pos]" min="1" max="99" style="max-width:90px" value="{{ (array_search($k, array_merge($homeNow, array_diff(array_keys(\App\Services\SiteTemplates::HOME_SECTIONS), $homeNow)), true) + 1) * 10 }}" aria-label="Position of {{ $l }}"></div>@endforeach
<h3 style="margin-top:20px">Your own pages</h3>
<p class="muted">Up to {{ \App\Services\SiteTemplates::MAX_PAGES }} pages with up to {{ \App\Services\SiteTemplates::MAX_BLOCKS }} blocks each. Blocks follow the number in their Position box. To remove a page, tick Delete; to remove a block, set its type to nothing. The page address is <code>{{ route('site.page', [$w->slug, 'name']) }}</code>.</p>
@php($rows = array_merge($custom, count($custom) < \App\Services\SiteTemplates::MAX_PAGES ? [['title' => '', 'slug' => '', 'nav' => true, 'blocks' => []]] : []))
@foreach($rows as $i => $pgx)
<fieldset class="card" style="margin:10px 0"><legend><b>{{ $pgx['title'] !== '' ? $pgx['title'] : 'New page' }}</b></legend>
<div class="row"><div><label>Page title</label><input name="site_pages[custom][{{ $i }}][title]" maxlength="60" value="{{ $pgx['title'] }}"></div><div><label>Address ending</label><input name="site_pages[custom][{{ $i }}][slug]" maxlength="40" value="{{ $pgx['slug'] }}" placeholder="from the title"></div></div>
<label class="check"><input type="checkbox" name="site_pages[custom][{{ $i }}][nav]" value="1" @checked($pgx['nav'])> Show in the top menu</label>@if($pgx['title'] !== '')<label class="check"><input type="checkbox" name="site_pages[custom][{{ $i }}][delete]" value="1"> Delete this page</label>@endif
@php($blocks = array_pad($pgx['blocks'], min(count($pgx['blocks']) + 3, \App\Services\SiteTemplates::MAX_BLOCKS), ['type' => '']))
@foreach($blocks as $j => $b)<div style="border-top:1px solid var(--line,#ddd);padding-top:8px;margin-top:8px">
<div class="row"><div><label>Block {{ $j + 1 }}</label><select name="site_pages[custom][{{ $i }}][blocks][{{ $j }}][type]"><option value="">(nothing)</option>@foreach(\App\Services\SiteTemplates::BLOCKS as $bk => $bl)<option value="{{ $bk }}" @selected(($b['type'] ?? '') === $bk)>{{ $bl }}</option>@endforeach</select></div><div style="max-width:110px"><label>Position</label><input type="number" min="1" max="999" name="site_pages[custom][{{ $i }}][blocks][{{ $j }}][sort]" value="{{ ($j + 1) * 10 }}"></div></div>
<input name="site_pages[custom][{{ $i }}][blocks][{{ $j }}][heading]" maxlength="100" placeholder="Heading (or the author, for a quote)" value="{{ $b['heading'] ?? '' }}">
<textarea name="site_pages[custom][{{ $i }}][blocks][{{ $j }}][body]" rows="2" maxlength="2000" placeholder="Text">{{ $b['body'] ?? '' }}</textarea>
<div class="row"><select name="site_pages[custom][{{ $i }}][blocks][{{ $j }}][image]" aria-label="Picture"><option value="">No picture</option>@foreach($imgOpts as [$cap, $img])<option value="{{ $img->sha1 }}" @selected(($b['image'] ?? '') === $img->sha1)>{{ $cap }}</option>@endforeach</select>
<select name="site_pages[custom][{{ $i }}][blocks][{{ $j }}][side]" aria-label="Picture side"><option value="right" @selected(($b['side'] ?? 'right') === 'right')>Picture on the right</option><option value="left" @selected(($b['side'] ?? '') === 'left')>Picture on the left</option></select></div>
<div class="row"><input name="site_pages[custom][{{ $i }}][blocks][{{ $j }}][label]" maxlength="40" placeholder="Button text" value="{{ $b['label'] ?? '' }}"><select name="site_pages[custom][{{ $i }}][blocks][{{ $j }}][target]" aria-label="Button goes to">@foreach(\App\Services\SiteTemplates::TARGETS as $tk => $tl)<option value="{{ $tk }}" @selected(($b['target'] ?? 'menu') === $tk)>{{ $tl }}</option>@endforeach</select></div>
<input name="site_pages[custom][{{ $i }}][blocks][{{ $j }}][url]" maxlength="300" placeholder="https://… (only for another web address)" value="{{ $b['url'] ?? '' }}"></div>@endforeach
</fieldset>@endforeach
@elseif($t === 'design')
@php($dd = \App\Services\GuestBrandService::clean($d))
@include('partials.guest_design_fields', ['d' => $dd, 'field' => 'design', 'withLayout' => true])
<p class="muted">Save, then add the logo, cover and gallery photos in the Pictures box below.</p>
@elseif($t === 'marketing')
<label>Page title (search results)</label><input name="marketing[title]" value="{{ old('marketing.title', $m['title'] ?? '') }}" maxlength="70">
<label>Description (search results)</label><input name="marketing[description]" value="{{ old('marketing.description', $m['description'] ?? '') }}" maxlength="160">
@foreach(['facebook' => 'Facebook', 'instagram' => 'Instagram', 'x' => 'X', 'tiktok' => 'TikTok'] as $k => $l)<label>{{ $l }} link</label><input type="url" name="marketing[{{ $k }}]" value="{{ old('marketing.'.$k, $m[$k] ?? '') }}" placeholder="https://">@endforeach
@elseif($t === 'payments')
@php($ru = \App\Services\OnlineOrderService::rules($w))
<input type="hidden" name="rules_accepting" value="0"><input type="hidden" name="rules_delivery" value="0"><input type="hidden" name="rules_pickup" value="0"><input type="hidden" name="rules_auto_settle" value="0"><input type="hidden" name="rules_etims" value="0">
<label class="check"><input type="checkbox" name="rules_accepting" value="1" @checked($ru['accepting'])> Taking orders right now (switch off when the kitchen is overwhelmed)</label>
@if($w->mode === 'delivery')<label class="check"><input type="checkbox" name="rules_delivery" value="1" @checked($ru['delivery'])> Offer delivery <span class="muted">(zones and fees: <a href="{{ route('online.zones') }}">Delivery zones</a>)</span></label>
<label class="check"><input type="checkbox" name="rules_pickup" value="1" @checked($ru['pickup'])> Offer collection</label>@endif
<div class="row"><div><label>Minimum order</label><input name="rules[min_order]" type="number" step="0.01" min="0" value="{{ old('rules.min_order', $ru['min_order']) }}"></div><div><label>Ready in (minutes, delivery and collection)</label><input name="rules[lead_minutes]" type="number" min="0" max="480" value="{{ old('rules.lead_minutes', $ru['lead_minutes']) }}"></div></div>
<label>Payment methods guests can choose</label>
@foreach(\App\Models\Website::PAYMENTS as $k => $l)<label class="check"><input type="checkbox" name="payments[]" value="{{ $k }}" @checked(in_array($k, old('payments', $w->payments ?? ['cash'])))> {{ $l }}</label>@endforeach
<p class="muted">M-Pesa and card use the keys saved under Finances &gt; M-Pesa and Pesapal; a method without keys is hidden from guests. Cash and card-on-delivery orders go to the till at once; online payments wait until the money is confirmed.</p>
<label>When the till receives a paid order</label>
<label class="check"><input type="checkbox" name="rules_auto_settle" value="1" @checked($ru['auto_settle'])> Settle it on the till automatically (M-Pesa and card payments confirmed online are recorded as the payment, so nobody has to take the money again)</label>
<label class="check"><input type="checkbox" name="rules_etims" value="1" @checked($ru['etims'])> Issue a KRA eTIMS receipt for these orders <span class="muted">(needs the eTIMS plugin active on the till; when switched off, online orders are not reported to eTIMS)</span></label>
<p class="muted">Cash and card-on-delivery orders are settled by the cashier or driver as usual; the eTIMS receipt is issued when they are.</p>
<p class="muted">Delivery fee: set it per zone (flat, free above an amount, or by order amount) under <a href="{{ route('config.index', 'delivery_zone') }}">Delivery zones</a>; it is added to the order.</p>
@elseif($t === 'hours')
@php($ru = \App\Services\OnlineOrderService::rules($w))
<p class="muted">The hours this outlet takes website orders, in its own time zone ({{ $w->site->timezone ?: 'UTC' }}). They have nothing to do with till shifts: guests pay online and the order reaches the till whether or not a cashier is on a shift. Leave every day empty to take orders whenever the website is switched on. Once any day has hours, a day left empty is closed. A closing time earlier than the opening time runs past midnight.</p>
@foreach(\App\Services\OnlineOrderService::DAYS as $n => $day)<div class="row" style="align-items:end"><div><label>{{ $day }}: opens</label><input type="time" name="hours[{{ $n }}][open]" value="{{ old("hours.$n.open", $ru['hours'][$n]['open'] ?? '') }}"></div><div><label>closes</label><input type="time" name="hours[{{ $n }}][close]" value="{{ old("hours.$n.close", $ru['hours'][$n]['close'] ?? '') }}"></div></div>@endforeach
<label>Stop taking orders this many minutes before closing</label><input type="number" name="last_order_minutes" min="0" max="240" value="{{ old('last_order_minutes', $ru['last_order_minutes']) }}" style="max-width:160px">
@elseif($t === 'dine')
<p class="muted">Guests scan the QR code on their table and the table is added to the order automatically. The <b>general QR code</b> has no table: the guest types their name and table number and the till opens a tab for them. Print the codes from <a href="{{ route('online.qr', $w) }}">QR codes</a>.</p>
<label>QR image size: <span id="sz">{{ old('qr_size', $w->qr_size) }}</span> px</label><input type="range" name="qr_size" min="64" max="512" step="16" value="{{ old('qr_size', $w->qr_size) }}" oninput="document.getElementById('sz').textContent=this.value">
<label>What to ask the guest at checkout</label>
@foreach(\App\Models\Website::FIELDS as $k => $l)<label class="check"><input type="checkbox" name="user_fields[]" value="{{ $k }}" @checked(in_array($k, old('user_fields', $w->user_fields ?? [])))> {{ $l }}</label>@endforeach
<p class="muted">Keep it short: a dine-in guest needs far less than a delivery guest. Delivery and collection always ask for name and phone.</p>
@endif
@if($canEdit)<p class="mt"><button class="btn primary">Save</button> <a class="btn" href="{{ route('online.index') }}">Cancel</a></p>@endif
</form>
@if($w && $t === 'design')@include('partials.guest_pictures', ['pics' => \App\Services\GuestBrandService::images('website', $w->id), 'uploadUrl' => route('online.brand.upload', $w), 'removeUrl' => fn ($id) => route('online.brand.remove', [$w, $id]), 'imgUrl' => fn ($i) => route('web.brandimg', [$w->slug, $i->sha1])])@endif
@if($w && $canEdit && $t === 'main')<form method="post" action="{{ route('online.delete', $w) }}" onsubmit="return confirm('Switch this website off?')" style="margin-top:10px">@csrf<button class="btn sm">Switch off</button></form>@endif
@endsection
