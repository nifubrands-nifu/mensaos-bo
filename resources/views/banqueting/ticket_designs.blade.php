@extends('layouts.app')
@section('title', 'Ticket designs')
@section('content')
<h1>Ticket designs</h1>
<p class="sub">Brand your tickets with your logo, a background and a picture of the event. Make a design, mark one as the site's default, and let each event pick its own and add its own picture, so every event's ticket looks like that event. The logo is always printed first, at the very top.</p>
@if(session('ok'))<div class="card ok">{{ session('ok') }}</div>@endif
@if($errors->any())<div class="card err">@foreach($errors->all() as $e){{ $e }}<br>@endforeach</div>@endif
<form method="get" class="row"><div><label>Site</label><select name="site" onchange="this.form.submit()"><option value="">All sites</option>@foreach($sites as $x)<option value="{{ $x->id }}" @selected($siteId === $x->id)>{{ $x->code }} — {{ $x->name }}</option>@endforeach</select></div></form>
<div class="row" style="gap:16px;align-items:flex-start;flex-wrap:wrap">
<div class="card" style="min-width:230px">
<h3>Designs</h3>
@forelse($templates as $t)
<p style="margin:6px 0"><a href="{{ route('bq.tickets.designs', ['template' => $t->id]) }}" @if($sel && $sel->id === $t->id) style="font-weight:700" @endif><span style="display:inline-block;width:12px;height:12px;border-radius:3px;background:{{ $t->accent }};vertical-align:middle"></span> {{ $t->name }}</a> @if($t->is_default)<span class="chip ok">default</span>@endif <span class="muted">{{ ucfirst($t->layout) }}</span></p>
@empty<p class="muted"><b>Standard ticket</b> (built in) is used until you make your own. Pick a colour and add your logo; the preview on the right shows it straight away.</p>@endforelse
@if($can)<p><a class="btn" href="{{ route('bq.tickets.designs', ['site' => $siteId]) }}">+ New design</a></p>@endif
</div>
@if($can || $sel)
<form method="post" action="{{ route('bq.tickets.designs.save') }}" enctype="multipart/form-data" class="card" style="flex:1;min-width:300px;max-width:520px">@csrf
<h3>{{ $sel ? 'Edit design' : 'New design' }}</h3>
@if($sel)<input type="hidden" name="id" value="{{ $sel->id }}">@endif
<label>Name</label><input type="text" name="name" maxlength="80" required value="{{ old('name', $sel->name ?? '') }}" placeholder="e.g. Valentine, Wine tasting, House style" @disabled(! $can)>
<label>Site</label><select name="site_id" @disabled(! $can)><option value="">All sites</option>@foreach($sites as $x)<option value="{{ $x->id }}" @selected(old('site_id', $sel->site_id ?? $siteId) == $x->id)>{{ $x->code }} — {{ $x->name }}</option>@endforeach</select>
<label>Layout</label><select name="layout" @disabled(! $can)>@foreach($layouts as $k => $l)<option value="{{ $k }}" @selected(old('layout', $sel->layout ?? 'standard') === $k)>{{ $l }}</option>@endforeach</select>
<label>Colour</label><input type="color" name="accent" value="{{ old('accent', $sel->accent ?? '#21594D') }}" style="width:80px;height:38px" @disabled(! $can)>
<label class="check"><input type="checkbox" name="show_logo" value="1" @checked(old('show_logo', $sel->show_logo ?? true)) @disabled(! $can)> Print the logo at the top</label>
<label>Words under the event name (optional)</label><input type="text" name="tagline" maxlength="160" value="{{ old('tagline', $sel->tagline ?? '') }}" placeholder="An evening of wine and live jazz" @disabled(! $can)>
<label>Small print at the bottom (optional)</label><input type="text" name="footer" maxlength="200" value="{{ old('footer', $sel->footer ?? '') }}" placeholder="No refunds. Doors close at 9pm. Smart casual." @disabled(! $can)>
<label>Logo</label><input type="file" name="logo" accept="image/png,image/jpeg,image/webp" @disabled(! $can)>@if(in_array('logo', $pics))<label class="check"><input type="checkbox" name="remove_logo" value="1"> Remove the logo I uploaded</label>@else<p class="muted">Without one, the store's logo from Loyalty branding is used if there is one, otherwise the site name is printed.</p>@endif
<label>Background picture (for the Poster layout and as the fallback for Banner)</label><input type="file" name="background" accept="image/png,image/jpeg,image/webp" @disabled(! $can)>@if(in_array('background', $pics))<label class="check"><input type="checkbox" name="remove_background" value="1"> Remove the background</label>@endif
<label class="check"><input type="checkbox" name="is_default" value="1" @checked(old('is_default', $sel->is_default ?? false)) @disabled(! $can)> This is the default for tickets of events that did not pick a design</label>
<p class="muted">Pictures: PNG, JPEG or WebP up to 10 MB; they are scaled down and saved for printing. Each event can add its own picture on its Tickets page, so no two events need to look the same.</p>
@if($can)<p class="mt"><button class="btn primary">Save design</button></p>@endif
</form>
@endif
@if(! $sel)
<div class="card" style="min-width:300px;flex:1"><h3>Preview</h3>
<iframe id="livePrev" title="Ticket preview" src="{{ route('bq.tickets.designs.sample', ['site' => $siteId]) }}#toolbar=0&view=Fit" style="width:100%;max-width:640px;height:300px;border:1px solid var(--line,#ccc);border-radius:8px;background:#eee"></iframe>
<p class="muted">This is the standard ticket as it prints. Change the colour or layout and the preview follows. The logo shows once you save the design (until then the store logo is used, if there is one).</p></div>
<script>(function(){var f=document.querySelector('form[action="{{ route('bq.tickets.designs.save') }}"]'),p=document.getElementById('livePrev'),t;if(!f||!p)return;function go(){var q=new URLSearchParams();['site_id','layout','accent','tagline','footer'].forEach(function(n){var e=f.elements[n];if(e&&e.value)q.set(n==='site_id'?'site':n,e.value)});q.set('show_logo',f.elements.show_logo&&f.elements.show_logo.checked?1:0);p.src='{{ route('bq.tickets.designs.sample') }}?'+q.toString()+'#toolbar=0&view=Fit'}f.addEventListener('input',function(){clearTimeout(t);t=setTimeout(go,500)});})();</script>
@endif
@if($sel)
<div class="card" style="min-width:300px">
<h3>Preview</h3>
<form method="get" class="row" style="gap:8px"><input type="hidden" name="template" value="{{ $sel->id }}"><select name="event" onchange="this.form.submit()"><option value="">Sample ticket</option>@foreach($events as $ev)<option value="{{ $ev->id }}" @selected(request('event') == $ev->id)>{{ $ev->name }}</option>@endforeach</select></form>
<iframe title="Ticket preview" src="{{ route('bq.tickets.designs.preview', ['template' => $sel->id, 'event' => request('event')]) }}#toolbar=0" style="width:100%;max-width:640px;height:300px;border:1px solid var(--line,#ccc);border-radius:8px;background:#eee"></iframe>
<p class="muted">This is the real ticket, drawn with the saved design. Save first, then it refreshes.</p>
@if($can)<form method="post" action="{{ route('bq.tickets.designs.delete', $sel) }}" onsubmit="return confirm('Delete this design?')">@csrf<button class="btn">Delete design</button></form>@endif
</div>
@endif
</div>
@endsection
