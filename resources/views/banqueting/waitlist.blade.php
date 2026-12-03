@extends('layouts.app')
@section('title', 'Waitlist')
@section('content')
@include('banqueting._desk_nav')
<div class="toolbar"><div><h1>Waitlist</h1><p class="sub" style="margin:0">Guests waiting for a table, in the order they came. Seating one books a table for now and seats it through the normal rules.</p></div>
<form method="get"><select name="site_id" onchange="this.form.submit()"><option value="">All sites</option>@foreach($sites as $s)<option value="{{ $s->id }}" {{ $siteId === $s->id ? 'selected' : '' }}>{{ $s->code }} · {{ $s->name }}</option>@endforeach</select></form></div>
@if(session('ok'))<div class="flash ok">{{ session('ok') }}</div>@endif
@if($errors->has('form'))<div class="flash bad">{{ $errors->first('form') }}</div>@endif
<div class="kpis"><div class="kpi"><div><small>Waiting</small><b>{{ $rows->where('status', 'waiting')->count() }}</b></div><i>◔</i></div><div class="kpi ok"><div><small>Notified</small><b>{{ $rows->where('status', 'notified')->count() }}</b></div><i>✓</i></div>
<div class="kpi"><div><small>Guests in line</small><b>{{ $rows->sum('party_size') }}</b></div><i>☺</i></div></div>
@if($can)
<form method="post" action="{{ route('bq.waitlist.add') }}" class="card"><h3 style="margin-top:0">Add a party</h3>@csrf
<div class="row" style="gap:10px;flex-wrap:wrap;align-items:flex-end"><div><label>Site</label><select name="site_id" required>@foreach($sites as $s)<option value="{{ $s->id }}">{{ $s->code }}</option>@endforeach</select></div>
<div><label>Name</label><input type="text" name="guest_name" maxlength="100" placeholder="Guest name"></div><div><label>Phone</label><input type="text" name="phone" maxlength="40"></div>
<div style="max-width:90px"><label>Guests</label><input type="number" name="party_size" min="1" value="2" required></div><div style="max-width:130px"><label>Quoted wait (min)</label><input type="number" name="quoted_minutes" min="0" max="480"></div>
<div><label>Venue (optional)</label><select name="venue_id"><option value="">Any</option>@foreach($venues as $v)<option value="{{ $v->id }}">{{ $siteMap[$v->site_id] ?? '' }} · {{ $v->name }}</option>@endforeach</select></div>
<div><button class="btn primary">Add</button></div></div></form>
@endif
<div class="card"><table class="nodt"><thead><tr><th>#</th><th>Guest</th><th class="n">Party</th><th>Waiting</th><th>Status</th><th></th></tr></thead><tbody>
@foreach($rows as $i => $e)@php($mins = (int) $e->created_at->diffInMinutes(now()))
<tr><td>{{ $i + 1 }}</td><td><b>{{ $e->guest_name }}</b><br><small class="muted">{{ $e->phone }} {{ $venueMap[$e->venue_id] ?? '' }} {{ $e->notes }}</small></td><td class="n">{{ $e->party_size }}</td>
<td>{{ $mins }} min @if($e->quoted_minutes !== null)<br><small class="{{ $mins > $e->quoted_minutes ? '' : 'muted' }}" @if($mins > $e->quoted_minutes) style="color:var(--bad)" @endif>quoted {{ $e->quoted_minutes }}</small>@endif</td>
<td><span class="chip {{ $e->status === 'notified' ? 'ok' : 'warn' }}">{{ \App\Services\WaitlistService::STATUSES[$e->status] }}</span></td>
<td>@if($can)<div class="pills">
@if($e->status === 'waiting')<form method="post" action="{{ route('bq.waitlist.act', [$e, 'notify']) }}" class="inline">@csrf<button class="btn">Table ready</button></form>@endif
@if($e->phone && ($num = $phone($e->phone)))<a class="btn" href="https://wa.me/{{ ltrim($num, '+') }}?text={{ rawurlencode('Hello '.$e->guest_name.', your table is ready.') }}" target="_blank" rel="noopener">WhatsApp</a><a class="btn" href="tel:{{ $num }}">Call</a>@endif
<form method="post" action="{{ route('bq.waitlist.act', [$e, 'seat']) }}" class="inline row" style="gap:6px">@csrf
<select name="table_id" style="width:auto"><option value="">Table…</option>@foreach($tables->where('venue_id', $e->venue_id ?: null) as $t)<option value="{{ $t->id }}">{{ $t->label }} ({{ $t->seats }})</option>@endforeach @if(! $e->venue_id)@foreach($tables as $t)<option value="{{ $t->id }}">{{ $venueMap[$t->venue_id] ?? '' }} · {{ $t->label }} ({{ $t->seats }})</option>@endforeach @endif</select>
<button class="btn primary">Seat</button></form>
<form method="post" action="{{ route('bq.waitlist.act', [$e, 'left']) }}" class="inline">@csrf<button class="btn">Left</button></form></div>@endif</td></tr>@endforeach</tbody></table>
@if($rows->isEmpty())<p class="muted">Nobody is waiting.</p>@endif</div>
@if($recent->isNotEmpty())<div class="card"><h3 style="margin-top:0">Closed in the last day</h3>@foreach($recent as $e)<div><span class="chip {{ $e->status === 'seated' ? 'ok' : 'mute' }}">{{ \App\Services\WaitlistService::STATUSES[$e->status] }}</span> {{ $e->guest_name }} · {{ $e->party_size }} · <small class="muted">{{ $e->closed_at?->format('H:i') }}</small></div>@endforeach</div>@endif
@endsection
