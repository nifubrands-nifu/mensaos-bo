@extends('layouts.app')
@section('title', 'New ticketed event')
@section('content')
<h1>New ticketed event</h1>
<p class="sub">An event your site hosts itself and sells tickets for: a wine tasting, a Valentine dinner, a Sunday brunch. No customer or quotation is needed. After saving you add the ticket types and prices (entrance fee, redeemable voucher, or a special package with a costed menu).</p>
@if($errors->has('form'))<div class="card err">{{ $errors->first('form') }}</div>@endif
<form method="post" action="{{ route('bq.event.ticketed.store') }}" class="card" style="max-width:1000px">@csrf<input type="hidden" name="key" value="{{ $key }}">
<div class="row" style="gap:12px;flex-wrap:wrap">
<div style="width:220px"><label>Site</label><select name="site_id" id="tk-site" required>@foreach($sites as $s)<option value="{{ $s->id }}" @selected((int) old('site_id') === $s->id)>{{ $s->code }} · {{ $s->name }}</option>@endforeach</select></div>
<div style="width:260px"><label>Venue or section</label><select name="venue_id" id="tk-venue" required>@foreach($venues as $v)<option value="{{ $v->id }}" data-site="{{ $v->site_id }}" @selected((int) old('venue_id') === $v->id)>{{ $v->name }} ({{ $v->seated_capacity }} seated / {{ $v->standing_capacity }} standing)</option>@endforeach</select></div>
<div style="width:300px"><label>Event name</label><input type="text" name="name" maxlength="120" required value="{{ old('name') }}" placeholder="Valentine Dinner"></div>
<div style="width:150px"><label>Date (site time)</label><input type="date" name="date" required value="{{ old('date') }}"></div>
<div style="width:110px"><label>Starts</label><input type="time" name="start_time" required value="{{ old('start_time', '19:00') }}"></div>
<div style="width:110px"><label>Ends</label><input type="time" name="end_time" required value="{{ old('end_time', '23:00') }}"></div>
<div style="width:200px"><label>Most tickets (whole event)</label><input type="number" name="ticket_capacity" min="1" value="{{ old('ticket_capacity') }}" placeholder="venue capacity"></div>
<div style="width:260px"><label>Where tickets are sold</label><select name="sales_channel"><option value="both">Online and at the POS counter</option><option value="online" @selected(old('sales_channel') === 'online')>Online only</option></select></div>
<div style="flex:1;min-width:260px"><label>Notes (for staff)</label><input type="text" name="notes" maxlength="500" value="{{ old('notes') }}"></div></div>
<p class="muted">Pick the whole venue, or a section of it, to set the capacity the event can never go over. Sales online need M-Pesa and Pesapal set up; POS sales are linked to the till and the cashier's shift.</p>
<p class="mt"><button class="btn primary">Create and add tickets</button> <a class="btn" href="{{ route('bq.events') }}">Cancel</a></p>
</form>
<script>
(function () {
  var s = document.getElementById('tk-site'), v = document.getElementById('tk-venue');
  function f() { var first = null; [].forEach.call(v.options, function (o) { var ok = o.dataset.site === s.value; o.hidden = !ok; o.disabled = !ok; if (ok && !first) first = o; }); if (v.selectedOptions[0] && v.selectedOptions[0].disabled && first) v.value = first.value; }
  s.addEventListener('change', f); f();
})();
</script>
@endsection
