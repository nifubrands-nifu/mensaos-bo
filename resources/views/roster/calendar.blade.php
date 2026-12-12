@extends('layouts.app')
@section('title', 'Rota calendar')
@section('content')
<div class="toolbar"><div><h1>Rota calendar</h1><p class="sub" style="margin:0">A month at a glance. Dashed shifts are drafts, amber ones have nobody assigned.</p></div>
@if($site)<form method="get"><select name="site" onchange="this.form.submit()" aria-label="Site">@foreach($sites as $s)<option value="{{ $s->id }}" @selected($s->id === $site->id)>{{ $s->name }}</option>@endforeach</select>
<input type="hidden" name="month" value="{{ $first->format('Y-m') }}">
<select name="employee" onchange="this.form.submit()" aria-label="Person"><option value="">Everyone</option>@foreach($people as $p)<option value="{{ $p->id }}" @selected($employee === $p->id)>{{ $p->display_name }}</option>@endforeach</select>
<a class="btn" href="{{ route('roster.calendar', ['site' => $site->id, 'month' => $first->copy()->subMonth()->format('Y-m'), 'employee' => $employee]) }}">‹</a><b>{{ $first->format('F Y') }}</b><a class="btn" href="{{ route('roster.calendar', ['site' => $site->id, 'month' => $first->copy()->addMonth()->format('Y-m'), 'employee' => $employee]) }}">›</a>
<a class="btn" href="{{ route('roster.week', ['site' => $site->id, 'week' => $first->toDateString()]) }}">Week view</a><a class="btn" href="{{ route('roster.types') }}">Shift types</a></form>@endif</div>
@if(! $site)<p class="muted">No sites available.</p>@else
<style>
.cal{display:grid;grid-template-columns:repeat(7,minmax(0,1fr));gap:4px}
.cal .h{font-weight:600;text-align:center;padding:4px}
.cal .d{min-height:92px;border:1px solid var(--line,#ddd);border-radius:6px;padding:4px;font-size:.8rem;overflow:hidden}
.cal .d.out{opacity:.45}.cal .d.today{outline:2px solid var(--accent,#4a7c59)}
.cal .n{font-weight:600}.cal .s{display:block;border-left:4px solid #888;padding:1px 4px;margin-top:2px;background:rgba(128,128,128,.1);border-radius:3px;white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
.cal .s.draft{border-style:dashed}.cal .s.open{background:rgba(220,150,0,.18)}
@media(max-width:700px){.cal{display:block}.cal .h{display:none}.cal .d{min-height:0;margin-bottom:4px}.cal .d.out{display:none}}
</style>
<div class="card"><div class="cal">
@foreach(['Mon','Tue','Wed','Thu','Fri','Sat','Sun'] as $dn)<div class="h">{{ $dn }}</div>@endforeach
@for($d = $start->copy(); $d->lte($end); $d->addDay())
@php($key = $d->toDateString())
<div class="d {{ $d->month !== $first->month ? 'out' : '' }} {{ $key === now()->toDateString() ? 'today' : '' }}">
<span class="n">{{ $d->day }}</span>
@foreach($shifts->get($key, collect()) as $s)
<a class="s {{ $s->status }} {{ $s->employee_id ? '' : 'open' }}" style="border-left-color:{{ $colors[$s->shift_type_id] ?? '#888' }}" href="{{ route('roster.week', ['site' => $site->id, 'week' => $key]) }}" title="{{ $types[$s->shift_type_id] ?? 'Shift' }}">
{{ $s->start_time }}–{{ $s->end_time }} {{ $s->employee_id ? ($names[$s->employee_id] ?? '') : 'Open' }}</a>
@endforeach
</div>
@endfor
</div></div>
@endif
@endsection
