@extends('layouts.app')
@section('title', 'Guest feedback')
@section('content')
<h1>Guest feedback</h1>
<p class="sub">What guests say and rate, from QR codes, social links and your website. Low ratings are flagged so someone can follow up.</p>
@include('feedback._nav', ['on' => 'inbox'])
@if(session('ok'))<p class="ok">{{ session('ok') }}</p>@endif
<form method="get" class="card" style="display:flex;gap:10px;flex-wrap:wrap;align-items:end">
<div><label>From</label><input type="date" name="from" value="{{ $from->toDateString() }}"></div><div><label>To</label><input type="date" name="to" value="{{ $to->toDateString() }}"></div>
<div><label>Outlet</label><select name="site"><option value="">All</option>@foreach($sites as $s)<option value="{{ $s->id }}" @selected($f['site'] === $s->id)>{{ $s->name }}</option>@endforeach</select></div>
<div><label>Form</label><select name="form"><option value="">All</option>@foreach($forms as $x)<option value="{{ $x->id }}" @selected($f['form'] === $x->id)>{{ $x->name }}</option>@endforeach</select></div>
<div><label>Status</label><select name="status"><option value="">Any</option>@foreach(['new' => 'New', 'seen' => 'Seen', 'resolved' => 'Resolved'] as $k => $l)<option value="{{ $k }}" @selected($f['status'] === $k)>{{ $l }}</option>@endforeach</select></div>
<div><label>Rating</label><select name="max"><option value="">Any</option><option value="2" @selected($f['max'] === 2)>2 stars or less</option><option value="3" @selected($f['max'] === 3)>3 stars or less</option></select></div>
<button class="btn sm primary" type="submit">Show</button><a class="btn sm" href="{{ route('fb.export') }}">Export CSV</a></form>

<div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(150px,1fr));gap:12px;margin-top:14px">
<div class="card" style="margin:0"><div class="muted small">Average rating</div><div style="font-size:2rem;font-weight:700">{{ $stats['avg'] ?? '–' }}<span class="muted" style="font-size:1rem"> / 5</span></div><div class="muted small">{{ $stats['n'] }} {{ $stats['n'] === 1 ? 'answer' : 'answers' }}</div></div>
<div class="card" style="margin:0"><div class="muted small">Recommend score (NPS)</div><div style="font-size:2rem;font-weight:700">{{ $stats['nps'] ?? '–' }}</div><div class="muted small">promoters minus detractors</div></div>
<div class="card" style="margin:0"><div class="muted small">Not yet looked at</div><div style="font-size:2rem;font-weight:700">{{ $stats['open'] }}</div></div>
<div class="card" style="margin:0"><div class="muted small">Low ratings to follow up</div><div style="font-size:2rem;font-weight:700;color:{{ $stats['low'] ? 'var(--bad,#a4281b)' : 'inherit' }}">{{ $stats['low'] }}</div><div class="muted small">2 stars or less, not resolved</div></div></div>

@if($stats['n'] > 0)
<div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(280px,1fr));gap:12px;margin-top:12px">
<div class="card" style="margin:0"><h3 style="margin-top:0">By what they rated</h3>
@forelse($stats['aspects'] as $label => $a)<div style="margin:8px 0"><div style="display:flex;justify-content:space-between"><span>{{ $label }}</span><b>{{ $a['avg'] }}</b></div><div style="height:8px;border-radius:6px;background:rgba(128,128,128,.2)"><div style="height:8px;border-radius:6px;width:{{ $a['avg'] * 20 }}%;background:{{ $a['avg'] >= 4 ? '#17634a' : ($a['avg'] >= 3 ? '#c98a00' : '#a4281b') }}"></div></div><div class="muted small">{{ $a['n'] }} ratings</div></div>@empty<p class="muted">Guests have not rated specific things yet.</p>@endforelse</div>
<div class="card" style="margin:0"><h3 style="margin-top:0">Stars</h3>@foreach($stats['stars'] as $i => $c)<div style="display:flex;gap:8px;align-items:center;margin:6px 0"><span style="width:44px">{{ $i }} ★</span><div style="flex:1;height:10px;border-radius:6px;background:rgba(128,128,128,.2)"><div style="height:10px;border-radius:6px;background:#F5A623;width:{{ $stats['n'] ? round($c * 100 / $stats['n']) : 0 }}%"></div></div><span style="width:34px;text-align:right">{{ $c }}</span></div>@endforeach
@if(count($stats['sites']) > 1)<h3>By outlet</h3>@foreach($stats['sites'] as $s)<div style="display:flex;justify-content:space-between;margin:4px 0"><span>{{ $s['name'] }} <span class="muted small">({{ $s['n'] }})</span></span><b>{{ $s['avg'] }}</b></div>@endforeach @endif
@if(count($stats['weeks']) > 1)<h3>Week by week</h3>@foreach($stats['weeks'] as $w => $x)<div style="display:flex;justify-content:space-between;margin:4px 0"><span class="muted">{{ \Illuminate\Support\Carbon::parse($w)->format('d M') }}</span><span>{{ $x['avg'] }} <span class="muted small">({{ $x['n'] }})</span></span></div>@endforeach @endif</div></div>
@endif

@forelse($rows as $x)
<div class="card" id="r{{ $x->id }}" style="margin-top:12px">
<div style="display:flex;justify-content:space-between;gap:10px;flex-wrap:wrap"><div><span style="color:#F5A623;font-size:1.2rem;letter-spacing:2px">{{ str_repeat('★', $x->overall) }}<span style="color:rgba(128,128,128,.4)">{{ str_repeat('★', 5 - $x->overall) }}</span></span> @if($x->status === 'new')<span class="badge">New</span>@elseif($x->status === 'resolved')<span class="badge off">Resolved</span>@endif @if($x->overall <= 2 && $x->status !== 'resolved')<span class="badge off">Follow up</span>@endif
<div class="muted small">{{ $x->created_at->format('d M Y H:i') }} · {{ $x->site?->name ?? 'Outlet not stated' }} · {{ $x->form?->name }} · via {{ $x->source }}@if($x->visit_ref) · order {{ $x->visit_ref }}@endif</div></div>
<div class="small" style="text-align:right">@if($x->name)<b>{{ $x->name }}</b><br>@endif @if($x->customer_id)<a href="{{ route('customers.show', $x->customer_id) }}">Customer record</a><br>@endif @if($x->email)<a href="mailto:{{ $x->email }}">{{ $x->email }}</a><br>@endif @if($x->phone){{ $x->phone }}@endif @if(($x->email || $x->phone) && ! $x->may_contact)<br><span class="muted">Did not ask to be contacted</span>@endif</div></div>
@if($x->ratings)<p style="margin:10px 0 0">@foreach($x->ratings as $k => $v)<span class="badge" style="margin-right:4px">{{ collect($x->form?->aspects)->firstWhere('key', $k)['label'] ?? $k }} {{ $v }}/5</span>@endforeach @if($x->recommend !== null)<span class="badge">Recommend {{ $x->recommend }}/10</span>@endif</p>@endif
@if($x->comment)<p style="margin:10px 0 0;white-space:pre-line">“{{ $x->comment }}”</p>@endif
@if($x->reply)<p class="muted small" style="margin:8px 0 0"><b>Our note:</b> {{ $x->reply }}</p>@endif
@if(auth()->user()->allows('customers.manage'))<form method="post" action="{{ route('fb.handle', $x) }}" style="display:flex;gap:8px;flex-wrap:wrap;margin-top:10px;align-items:end">@csrf<input name="reply" maxlength="2000" placeholder="Note on how this was followed up" style="flex:1;min-width:200px" value="{{ $x->reply }}"><select name="status" style="width:auto">@foreach(['new' => 'New', 'seen' => 'Seen', 'resolved' => 'Resolved'] as $k => $l)<option value="{{ $k }}" @selected($x->status === $k)>{{ $l }}</option>@endforeach</select><button class="btn sm" type="submit">Save</button></form>@endif
</div>
@empty<div class="card"><p class="muted">No feedback for these filters yet. Print the QR code from <a href="{{ route('fb.forms') }}">Forms &amp; QR codes</a> and put it on tables, receipts and your social pages.</p></div>
@endforelse
{{ $rows->links() }}
@endsection
