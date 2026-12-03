@extends('layouts.app')
@section('title', 'Attendance')
@section('content')
<div class="hr">
<div class="hr-head"><div><h1>Time attendance</h1>
<p class="sub">Clock-in and clock-out events from the POS. A correction keeps the clock's own time and records who changed it and why. Times are shown in the site's clock.</p></div>
<div class="hr-tools"><form method="get">
<input type="date" name="from" value="{{ $from }}"><input type="date" name="to" value="{{ $to }}">
<select name="site"><option value="">All sites</option>@foreach($sites as $s)<option value="{{ $s->id }}" {{ (int) ($f['site'] ?? 0) === $s->id ? 'selected' : '' }}>{{ $s->name }}</option>@endforeach</select>
<select name="employee"><option value="">Everyone</option>@foreach($people as $p)<option value="{{ $p->id }}" {{ (int) ($f['employee'] ?? 0) === $p->id ? 'selected' : '' }}>{{ $p->display_name }}</option>@endforeach</select>
<button class="btn">Show</button></form>
<a class="btn" href="{{ route('time.timesheet', ['from' => $from, 'to' => $to]) }}">Timesheet</a>
@if($u->allows('hr.manage'))<a class="btn cta" href="#add-punch">+ Add punch</a>@endif</div></div>
@if(session('ok'))<p class="ok">{{ session('ok') }}</p>@endif
@if($errors->any())<div class="card err">{{ $errors->first() }}</div>@endif
@php
    $live = $rows->filter(fn ($r) => ! $r->voided_at);
    $mins = $live->sum(fn ($r) => $r->clock_in_at && $r->clock_out_at ? $r->clock_in_at->diffInMinutes($r->clock_out_at) : 0);
    $lateN = collect($punct)->filter(fn ($p) => $p['late'] > $grace)->count();
    $onTime = collect($punct)->filter(fn ($p) => $p['late'] <= $grace)->count();
    $openN = $live->filter(fn ($r) => $r->clock_in_at && ! $r->clock_out_at)->count();
    $fixedN = $live->where('is_corrected', true)->count();
    $noShift = $live->filter(fn ($r) => $r->clock_in_at && ! isset($punct[$r->id]))->count();
    $fromH = 5; $toH = 24; $span = ($toH - $fromH) * 60;
@endphp
<div class="stats">
<div class="stat"><small>Clocked hours</small><b>{{ number_format($mins / 60, 1) }}</b><em>{{ $live->count() }} records</em></div>
<div class="stat {{ $lateN ? 'warn' : '' }}"><small>Late clock-in</small><b>{{ $lateN }}</b><em>{{ $onTime }} on time</em></div>
<div class="stat {{ $openN ? 'warn' : '' }}"><small>Still clocked in</small><b>{{ $openN }}</b><em>no clock-out yet</em></div>
<div class="stat {{ $missed->count() ? 'bad' : '' }}"><small>Missed punches</small><b>{{ $missed->count() }}</b><em>to fix below</em></div>
<div class="stat"><small>Corrected</small><b>{{ $fixedN }}</b><em>by a manager</em></div>
<div class="stat"><small>No rota shift</small><b>{{ $noShift }}</b><em>not on the published rota</em></div>
</div>
@if($missed->isNotEmpty())<div class="card"><h3 style="margin-top:0">Missed punches to fix</h3><div class="rows">
@foreach($missed as $m)<div class="rowcard bad" style="grid-template-columns:1.4fr 1fr 1fr 1fr 2.4fr">
<div class="who">@include('partials.avatar', ['name' => $names[$m->employee_id] ?? '', 'size' => 'sm'])<b>{{ $names[$m->employee_id] ?? '' }}</b></div>
<div class="t"><span class="k">Site</span>{{ $siteNames[$m->site_id] ?? '' }}</div>
<div><span class="k">Clock-in</span>{{ $m->clock_in_at?->copy()->setTimezone($tz[$m->site_id] ?: 'UTC')->format('d M H:i') ?? 'missing' }}</div>
<div><span class="k">Clock-out</span>{{ $m->clock_out_at?->copy()->setTimezone($tz[$m->site_id] ?: 'UTC')->format('d M H:i') ?? 'missing' }}</div>
<div>@if($u->allows('hr.manage') && ! $m->voided_at)<form method="post" action="{{ route('time.correct', $m) }}" class="inline">@csrf
<select name="action" style="width:auto">@if($m->clock_in_at)<option value="set_out">Set clock-out</option>@endif<option value="set_in">Set clock-in</option><option value="void">Void</option></select>
<input type="text" name="value" placeholder="2026-12-31 18:30" style="width:140px;display:inline-block"> <input type="text" name="reason" placeholder="Reason" required maxlength="255" style="width:120px;display:inline-block"> <button class="btn">Fix</button></form>@endif</div></div>@endforeach</div></div>@endif
<div class="legend"><span><i style="background:#2F7FD0"></i>Worked</span><span><i style="background:#E0572E"></i>Late start</span><span><i style="background:#F59A23"></i>Over time</span><span><i style="border:1.5px dashed #9CB4C6"></i>Rota shift</span><span><i style="background:#2F7FD0;opacity:.5"></i>Still clocked in</span></div>
<div class="rows">
@foreach($rows as $r)
@php
    $z = $tz[$r->site_id] ?: 'UTC';
    $in = $r->clock_in_at?->copy()->setTimezone($z); $out = $r->clock_out_at?->copy()->setTimezone($z);
    $day = ($in ?? $out)?->copy()->startOfDay();
    $m = fn ($c) => $c ? max($fromH * 60, min($toH * 60, (int) $day->diffInMinutes($c, false))) : null;
    $a = $m($in); $b = $out ? $m($out) : ($in && $in->isToday() ? $m(now()->setTimezone($z)) : null);
    $p = $punct[$r->id] ?? null; $isLate = $p && $p['late'] > $grace;
    $ps = $p ? ((int) substr($p['start'], 0, 2)) * 60 + (int) substr($p['start'], 3, 2) : null; $pe = $p && ! empty($p['end']) ? ((int) substr($p['end'], 0, 2)) * 60 + (int) substr($p['end'], 3, 2) : null;
    if ($pe !== null && $pe <= $ps) { $pe = $toH * 60; }
    $pct = fn ($x) => round(($x - $fromH * 60) / $span * 100, 2);
    $hrs = $in && $out ? $in->diffInMinutes($out) / 60 : null;
    $planH = $ps !== null && $pe !== null ? ($pe - $ps) / 60 : null;
@endphp
<div class="rowcard {{ $r->voided_at ? '' : ($isLate ? 'warn' : '') }}" style="grid-template-columns:260px 1fr 130px">
<div class="who">@include('partials.avatar', ['name' => $names[$r->employee_id] ?? '', 'size' => ''])<div><b>{{ $names[$r->employee_id] ?? '' }}</b><small>{{ $day?->format('D d M') }} · {{ $siteNames[$r->site_id] ?? '' }}</small></div></div>
<div>
<div class="tl" style="--n:{{ $toH - $fromH }}">
@if($ps !== null && $pe !== null)<span class="plan" style="left:{{ $pct(max($fromH * 60, $ps)) }}%;width:{{ max(0.5, $pct(min($toH * 60, $pe)) - $pct(max($fromH * 60, $ps))) }}%"></span>@endif
@if($a !== null && $b !== null && $b > $a && ! $r->voided_at)
@php $lateTo = $isLate ? min($b, $ps + $p['late']) : $a; $otFrom = $pe !== null && $planH !== null && $b > $pe ? max($pe, $a) : null; $mainEnd = $otFrom ?? $b; @endphp
@if($isLate && $ps !== null && $lateTo > $a)<span class="seg late" style="left:{{ $pct($a) }}%;width:{{ $pct($lateTo) - $pct($a) }}%"></span>@endif
<span class="seg {{ $out ? 'work' : 'open' }}" style="left:{{ $pct($isLate && $ps !== null ? max($a, $lateTo) : $a) }}%;width:{{ max(0.4, $pct($mainEnd) - $pct($isLate && $ps !== null ? max($a, $lateTo) : $a)) }}%"></span>
@if($otFrom !== null)<span class="seg ot" style="left:{{ $pct($otFrom) }}%;width:{{ $pct($b) - $pct($otFrom) }}%"></span>@endif
@endif
</div>
<small class="muted">@if($r->voided_at)<s>Voided</s> · @endif{{ $p ? 'Rota '.$p['start'].($p['end'] ?? '' ? '–'.$p['end'] : '') : 'no rota shift' }}@if($isLate) · <b style="color:#B3342A">{{ $p['late'] }} min late</b>@elseif($p) · on time @endif · {{ $r->source === 'pos' ? \App\Services\TimekeepingService::sourceLabel($r->in_source) : ucfirst($r->source) }}@if($r->is_corrected) · <span class="st info" style="padding:1px 8px">corrected</span>@endif</small>
@foreach($fixes[$r->id] ?? [] as $x)<small class="muted" style="display:block">{{ $x->action }}: {{ $x->reason }}</small>@endforeach
</div>
<div style="text-align:right"><div style="display:grid;grid-template-columns:1fr 1fr;text-align:left;gap:4px"><div><span class="k">In</span><b>{{ $in?->format('H:i') ?? '—' }}</b></div><div><span class="k">Out</span><b>{{ $out?->format('H:i') ?? '—' }}</b></div></div>
<div class="st {{ $hrs === null ? 'warn' : 'info' }}" style="margin-top:6px">{{ $hrs !== null ? number_format($hrs, 2).' h' : 'open' }}</div></div>
@if($u->allows('hr.manage'))<div style="grid-column:1/-1"><details><summary class="muted" style="cursor:pointer;font-size:12.5px">Correct this record</summary>
<form method="post" action="{{ route('time.correct', $r) }}" class="inline" style="margin-top:8px">@csrf<select name="action" style="width:auto"><option value="set_in">Set clock-in</option><option value="set_out">Set clock-out</option><option value="void">Void</option></select>
<input type="text" name="value" placeholder="2026-12-31 18:30" style="width:150px;display:inline-block"> <input type="text" name="reason" placeholder="Reason" required maxlength="255" style="width:170px;display:inline-block"> <button class="btn">Correct</button></form></details></div>@endif
</div>
@endforeach
@if($rows->isEmpty())<div class="card muted">No attendance in that range.</div>@endif
</div>
@if($u->allows('hr.manage'))
<form method="post" action="{{ route('time.add') }}" class="card row" id="add-punch" style="gap:8px;flex-wrap:wrap;align-items:flex-end">@csrf<h3 style="width:100%;margin:0">Add a missed punch by hand</h3>
<div><label>Person</label><select name="employee_id">@foreach($people->where('status', 'active') as $p)<option value="{{ $p->id }}">{{ $p->display_name }}</option>@endforeach</select></div>
<div><label>Site</label><select name="site_id">@foreach($sites as $s)<option value="{{ $s->id }}">{{ $s->name }}</option>@endforeach</select></div>
<div><label>In (site time)</label><input type="text" name="clock_in" placeholder="2026-12-31 08:00" style="width:150px"></div><div><label>Out</label><input type="text" name="clock_out" placeholder="2026-12-31 17:00" style="width:150px"></div>
<div style="flex:1;min-width:180px"><label>Reason</label><input type="text" name="reason" maxlength="255" required></div><div><button class="btn">Add</button></div></form>@endif
</div>
@endsection
