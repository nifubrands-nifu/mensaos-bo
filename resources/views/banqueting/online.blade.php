@extends('layouts.app')
@section('title', 'Online booking')
@section('content')
<h1>Online booking</h1>
<p class="sub">Guests reserve a table on a public page. Reservations land here, reach the POS host screen within a minute, and count against the same seats as staff bookings.</p>
@if(session('ok'))<div class="card ok">{{ session('ok') }}</div>@endif
@if($errors->any())<div class="card err">@foreach($errors->all() as $e){{ $e }}<br>@endforeach</div>@endif
@if(! $site)<p class="muted">No site available to you.</p>@else
<form method="get" class="row"><div><label>Site</label><select name="site" onchange="this.form.submit()">@foreach($sites as $x)<option value="{{ $x->id }}" {{ $x->id === $site->id ? 'selected' : '' }}>{{ $x->code }} — {{ $x->name }}</option>@endforeach</select></div></form>
<form method="post" action="{{ route('bq.online.save') }}" class="card" style="max-width:900px">@csrf<input type="hidden" name="site_id" value="{{ $site->id }}">
<label class="check"><input type="checkbox" name="enabled" value="1" {{ $s['enabled'] ? 'checked' : '' }} @disabled(! $can)> Accept online reservations</label>
@if($s['enabled'])<p>Guest page: <a href="{{ route('book.form', $site->code) }}" target="_blank" rel="noopener">{{ route('book.form', $site->code) }}</a></p>@endif
<label class="check"><input type="checkbox" name="auto_confirm" value="1" {{ $s['auto_confirm'] ? 'checked' : '' }} @disabled(! $can)> Confirm automatically (otherwise each one waits as "Requested" for staff)</label>
<div class="row" style="gap:12px;flex-wrap:wrap">
<div style="width:130px"><label>Opens</label><input type="text" name="opens" value="{{ $s['opens'] }}" placeholder="12:00" @disabled(! $can)></div>
<div style="width:130px"><label>Last seating</label><input type="text" name="closes" value="{{ $s['closes'] }}" placeholder="21:00" @disabled(! $can)></div>
<div style="width:130px"><label>Time step (min)</label><input type="number" name="slot_minutes" value="{{ $s['slot_minutes'] }}" @disabled(! $can)></div>
<div style="width:130px"><label>Stay (min)</label><input type="number" name="duration_min" value="{{ $s['duration_min'] }}" @disabled(! $can)></div>
<div style="width:150px"><label>Seats at one time</label><input type="number" name="covers" value="{{ $s['covers'] }}" @disabled(! $can)></div>
<div style="width:150px"><label>Largest party online</label><input type="number" name="max_party" value="{{ $s['max_party'] }}" @disabled(! $can)></div>
<div style="width:150px"><label>Notice needed (min)</label><input type="number" name="min_notice_min" value="{{ $s['min_notice_min'] }}" @disabled(! $can)></div>
<div style="width:150px"><label>Days ahead</label><input type="number" name="max_days_ahead" value="{{ $s['max_days_ahead'] }}" @disabled(! $can)></div>
<div style="width:190px"><label>Guest may cancel until (min before)</label><input type="number" name="cancel_cutoff_min" value="{{ $s['cancel_cutoff_min'] }}" @disabled(! $can)></div></div>
<label>Closed on</label><div class="row" style="gap:12px">@foreach(['Sun','Mon','Tue','Wed','Thu','Fri','Sat'] as $i => $d)<label class="check" style="width:auto"><input type="checkbox" name="closed_weekdays[]" value="{{ $i }}" {{ in_array($i, $s['closed_weekdays'], true) ? 'checked' : '' }} @disabled(! $can)> {{ $d }}</label>@endforeach</div>
<label>Days closed (YYYY-MM-DD, separated by commas or spaces)</label><input type="text" name="blackout_dates" value="{{ implode(', ', $s['blackout_dates']) }}" @disabled(! $can)>
<label>Message at the top of the booking page</label><input type="text" name="welcome" maxlength="300" value="{{ $s['welcome'] }}" @disabled(! $can)>
<label class="check"><input type="checkbox" name="choose_tables" value="1" @checked($s['choose_tables']) @disabled(! $can)> Let guests choose their table on the floor plan (one table, or several to sit together)</label>
<p class="muted">Needs an area that is offered online, with its tables drawn on the floor plan (Banqueting &gt; Floor plan). Guests can also leave it and be seated on arrival.</p>
<h3>Guest messages</h3>
<div class="row" style="gap:16px">@foreach(\App\Services\GuestMessageService::CHANNELS as $k => $l)<label class="check" style="width:auto"><input type="checkbox" name="channels[{{ $k }}]" value="1" {{ ! empty($s['channels'][$k]) ? 'checked' : '' }} @disabled(! $can)> {{ $l }}</label>@endforeach</div>
<div class="row" style="gap:12px;flex-wrap:wrap"><div style="width:140px"><label>Phone country code</label><input type="text" name="country_code" value="{{ $s['country_code'] }}" @disabled(! $can)></div>
<div style="width:190px"><label>Reminder (hours before, 0 = none)</label><input type="number" name="reminder_hours" value="{{ $s['reminder_hours'] }}" @disabled(! $can)></div></div>
<label>How to pay a deposit (shown to the guest)</label><input type="text" name="deposit_instructions" maxlength="300" value="{{ $s['deposit_instructions'] }}" placeholder="Send to Till 123456 (M-Pesa) with your reference" @disabled(! $can)>
<details><summary>Message wording and WhatsApp template names</summary>
<p class="muted">Leave a wording blank to use the standard one. Placeholders: @foreach(\App\Services\GuestMessageService::PLACEHOLDERS as $p){{ '{'.$p.'}' }} @endforeach. WhatsApp business messages usually need a template approved by your provider; enter its name per message, or leave blank.</p>
@foreach(\App\Services\GuestMessageService::KINDS as $k => $l)<label>{{ $l }}</label><input type="text" name="templates[{{ $k }}]" maxlength="600" value="{{ $s['templates'][$k] ?? '' }}" placeholder="{{ \App\Services\GuestMessageService::TEMPLATES[$k] }}" @disabled(! $can)><input type="text" name="whatsapp_templates[{{ $k }}]" maxlength="80" value="{{ $s['whatsapp_templates'][$k] ?? '' }}" placeholder="WhatsApp template name" @disabled(! $can)>@endforeach</details>
<p class="muted">SMS and WhatsApp go through the SMS / WhatsApp integrations (Integrations screen); email uses the server mail settings. A channel with no working provider shows as failed in Guest messages.</p>
<p class="muted">Seats at one time is what the floor can seat together; every live reservation (staff, online, POS) uses its party size for its stay. Larger parties are asked to call.</p>
@if($can)<p class="mt"><button class="btn primary">Save</button></p>@endif</form>
@endif
<h2 style="margin-top:22px">Floor plan for online booking</h2>
<p class="muted">Guests choose from the same floor plan as the restaurant: these are the POS sections with the same table names, seats, shapes and layout. Tick the areas guests may book online. The layout itself is changed on the POS and follows here by itself.</p>
<form method="post" action="{{ route('bq.online.areas') }}" class="card" style="max-width:900px">@csrf<input type="hidden" name="site_id" value="{{ $site->id }}">
@forelse($areas->filter(fn ($v) => $v->tables->count()) as $v)
<div style="margin-bottom:16px"><label class="check"><input type="checkbox" name="areas[]" value="{{ $v->id }}" {{ $v->online_bookable ? 'checked' : '' }} @disabled(! $can)> <b>{{ $v->name }}</b> · {{ $v->tables->count() }} tables, {{ $v->tables->sum('seats') }} seats
@if($v->layout_source === 'pos') <span class="muted">· layout from the POS</span>@elseif($v->layout_source === 'config') <span class="muted">· waiting for the POS to send its layout; tables shown in the POS's default arrangement</span>@else <span class="muted">· drawn in Banqueting &gt; Floor plan</span>@endif</label>
<div style="position:relative;height:190px;max-width:520px;border:1px solid var(--line,#ddd);border-radius:8px;background:rgba(127,127,127,.06);overflow:hidden">@foreach($v->tables as $t)<span title="{{ $t->label }} · {{ $t->seats }} seats" style="position:absolute;left:{{ $t->x }}%;top:{{ $t->y }}%;transform:translate(-50%,-50%);min-width:30px;padding:3px 5px;font-size:.7rem;text-align:center;border:1px solid #2f9e6b;background:rgba(47,158,107,.15);border-radius:{{ $t->shape === 'round' ? '999px' : '5px' }}">{{ $t->label }}</span>@endforeach</div></div>
@empty
<p class="muted" style="margin:0">No floor plan yet. Add floor sections under Setup &gt; Floor &amp; table numbering, or connect the POS so it sends its floor plan.</p>
@endforelse
@if($can && $areas->filter(fn ($v) => $v->tables->count())->count())<p class="mt"><button class="btn primary">Save areas</button></p>@endif</form>
@php($brand = \App\Services\GuestBrandService::forSite($site->id))
<h2 style="margin-top:22px">Blocked tables and VIP deposits</h2>
@php($ruled = $areas->filter(fn ($v) => $v->tables->count()))
<form method="post" action="{{ route('bq.online.rules') }}" class="card" style="max-width:900px">@csrf<input type="hidden" name="site_id" value="{{ $site->id }}">
<p class="muted">Untick <b>Online</b> to keep a table off the online plan (held for the host stand or walk-ins). Give a section or a table a <b>deposit</b> and guests must pay it to reserve: the largest of the section's deposit, the deposit rules and the chosen tables' deposits is asked. Leave the deposit empty for none.</p>
@forelse($ruled as $v)<div style="margin-bottom:14px"><b>{{ $v->name }}</b> <span class="muted">· deposit for the whole section</span> <input type="text" name="venue_deposit[{{ $v->id }}]" value="{{ $v->deposit_cents ? number_format($v->deposit_cents / 100, 2, '.', '') : '' }}" placeholder="none" style="width:110px" @disabled(! $can)>
<table class="nodt" style="margin-top:6px"><thead><tr><th>Table</th><th class="n">Seats</th><th>Online</th><th>Deposit</th></tr></thead><tbody>@foreach($v->tables as $t)<tr><td>{{ $t->label }}</td><td class="n">{{ $t->seats }}</td><td><input type="checkbox" name="table_online[]" value="{{ $t->id }}" {{ $t->online_bookable ? 'checked' : '' }} @disabled(! $can)></td><td><input type="text" name="table_deposit[{{ $t->id }}]" value="{{ $t->deposit_cents ? number_format($t->deposit_cents / 100, 2, '.', '') : '' }}" placeholder="none" style="width:110px" @disabled(! $can)></td></tr>@endforeach</tbody></table></div>
@empty<p class="muted">No tables yet. They arrive from the POS floor plan.</p>@endforelse
@if($can && $ruled->count())<p class="mt"><button class="btn primary">Save table rules</button></p>@endif</form>

<h2 style="margin-top:22px">Look of the booking page</h2>
<p class="muted">Your logo, colours and photos on the page guests see at <a href="{{ route('book.form', $site->code) }}" target="_blank" rel="noopener">{{ route('book.form', $site->code) }}</a>.</p>
<form class="card" method="post" action="{{ route('bq.online.design') }}" style="max-width:720px">@csrf<input type="hidden" name="site_id" value="{{ $site->id }}">
@include('partials.guest_design_fields', ['d' => $brand, 'field' => 'design'])
@if($can)<p class="mt"><button class="btn primary">Save look</button></p>@endif</form>
@include('partials.guest_pictures', ['pics' => \App\Services\GuestBrandService::images('site', $site->id), 'canEdit' => $can, 'siteId' => $site->id, 'uploadUrl' => route('bq.brand.upload'), 'removeUrl' => fn ($id) => route('bq.brand.remove', $id).'?site_id='.$site->id, 'imgUrl' => fn ($i) => route('book.image', [$site->code, $i->sha1])])
@endsection
