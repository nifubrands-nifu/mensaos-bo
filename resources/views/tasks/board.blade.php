@extends('layouts.app')
@section('title', 'Tasks')
@section('content')
<div class="hr">
<div class="hr-head"><div><h1>Tasks</h1>
<p class="sub">Each day's tasks are made from the <a href="{{ route('tasks.templates') }}">templates</a> for whoever is on the published rota. Staff do them in the Staff app; you check what they hand in.</p></div>
@php $qs = fn ($v) => request()->fullUrlWithQuery(['view' => $v]); $view = in_array($view ?? '', ['list','board','timeline']) ? $view : 'list'; @endphp
<div class="hr-tools"><div class="seg2"><a href="{{ $qs('list') }}" class="{{ $view === 'list' ? 'on' : '' }}">List</a><a href="{{ $qs('board') }}" class="{{ $view === 'board' ? 'on' : '' }}">Board</a><a href="{{ $qs('timeline') }}" class="{{ $view === 'timeline' ? 'on' : '' }}">Timeline</a></div>
<form method="get"><input type="hidden" name="view" value="{{ $view }}"><input type="date" name="date" value="{{ $date }}"><select name="site"><option value="">All my sites</option>@foreach($sites as $s)<option value="{{ $s->id }}" {{ $site === $s->id ? 'selected' : '' }}>{{ $s->name }}</option>@endforeach</select><button class="btn">Show</button></form>
<a class="btn cta" href="#one-off">+ New task</a></div></div>
@if(session('ok'))<p class="ok">{{ session('ok') }}</p>@endif
@if($errors->any())<div class="card err">{{ $errors->first() }}</div>@endif
@if($made && $made['nobody'] > 0)<div class="card muted">{{ $made['nobody'] }} template(s) found nobody on the published rota for this day, so they made no task. Publish the rota, or check the job title.</div>@endif

<div class="stats">
@foreach([['Tasks', $sum['total'], ''], ['Handed in', $sum['done'], ''], ['Checked', $sum['checked'], ''], ['Waiting for you', $sum['waiting'], $sum['waiting'] ? 'warn' : ''], ['Overdue', $sum['overdue'], $sum['overdue'] ? 'bad' : ''], ['Nobody yet', $sum['unassigned'], $sum['unassigned'] ? 'warn' : '']] as [$l, $v, $cl])
<div class="stat {{ $cl }}"><small>{{ $l }}</small><b>{{ $v }}</b></div>@endforeach</div>
@php
    $pill = function ($t) { return $t->isOverdue() ? 'bad' : ['open' => 'info', 'in_progress' => 'warn', 'submitted' => 'draft', 'verified' => 'ok'][$t->status] ?? ''; };
    $nm = fn ($t) => $t->employee_id ? ($names[$t->employee_id] ?? '') : '';
@endphp

@if($view === 'list')
<div class="rows">
<div class="rowcard head" style="grid-template-columns:2.4fr 1.1fr 1fr .9fr 1fr auto"><span>Task</span><span>Who</span><span>Due</span><span>Steps</span><span>Status</span><span></span></div>
@forelse($tasks as $t)
@php $z = $tz[$t->site_id] ?: 'UTC'; $n = count($t->steps ?? []); $d = collect($t->steps ?? [])->where('done', true)->count(); @endphp
<div class="rowcard" style="grid-template-columns:2.4fr 1.1fr 1fr .9fr 1fr auto">
<div class="t"><b>{{ $t->title }}</b>
<small>{{ $siteNames[$t->site_id] ?? '' }}@if($t->priority === 2) · <span style="color:#B3342A;font-weight:700">High priority</span>@endif @if($t->rework_count) · sent back {{ $t->rework_count }}x @endif @if($t->require_photo) · photo needed @endif @if($t->inspect_required) · spot check @endif</small>
@if($t->note)<small>Note: {{ $t->note }}</small>@endif
@if($t->reject_reason && $t->status === 'in_progress')<small>Sent back: {{ $t->reject_reason }}</small>@endif
@foreach($photos[$t->id] ?? [] as $ph)<a href="{{ route('tasks.photo', $ph->id) }}" target="_blank" rel="noopener"><img src="{{ route('tasks.photo', $ph->id) }}" alt="Photo" loading="lazy" style="width:44px;height:44px;object-fit:cover;border-radius:8px;margin:5px 4px 0 0"></a>@endforeach</div>
<div>@if($t->employee_id)<span class="who">@include('partials.avatar', ['name' => $nm($t), 'size' => 'sm'])<b>{{ $nm($t) }}</b></span>@else<span class="muted">Anyone on shift</span>@endif</div>
<div><span class="k">Due</span>{{ $t->due_at->copy()->setTimezone($z)->format('H:i') }}</div>
<div>@if($n)<div class="pbar"><i style="width:{{ round($d / $n * 100) }}%"></i></div><small class="muted">{{ $d }} of {{ $n }}</small>@endif</div>
<div><span class="st {{ $pill($t) }}">{{ ucfirst($t->label()) }}</span></div>
<div style="white-space:nowrap">@include('tasks._actions', ['t' => $t, 'passed' => $passed])</div>
</div>
@empty<div class="card muted">No tasks for this day. Add a template, or give a one-off task below.</div>@endforelse
</div>

@elseif($view === 'board')
@php $cols = ['open' => 'To do', 'in_progress' => 'In progress', 'submitted' => 'Waiting for you', 'verified' => 'Checked']; @endphp
<div class="kan">
@foreach($cols as $key => $lab)
@php $in = $tasks->where('status', $key); @endphp
<div class="kcol"><h4><span>{{ $lab }}</span><span>{{ $in->count() }}</span></h4>
@foreach($in as $t)
@php $z = $tz[$t->site_id] ?: 'UTC'; $n = count($t->steps ?? []); $d = collect($t->steps ?? [])->where('done', true)->count(); @endphp
<div class="kcard"><b>{{ $t->title }}</b>
<span class="st {{ $pill($t) }}">{{ $t->isOverdue() ? 'Overdue' : 'Due '.$t->due_at->copy()->setTimezone($z)->format('H:i') }}</span>
@if($n)<div class="pbar" style="margin-top:8px"><i style="width:{{ round($d / $n * 100) }}%"></i></div>@endif
@if($t->note)<small class="muted" style="display:block;margin-top:6px">{{ $t->note }}</small>@endif
<div class="meta"><span class="who">@if($t->employee_id)@include('partials.avatar', ['name' => $nm($t), 'size' => 'sm'])<span>{{ $nm($t) }}</span>@else Anyone @endif</span><span>{{ $siteNames[$t->site_id] ?? '' }}</span></div>
@if($key === 'submitted')<div style="margin-top:8px">@include('tasks._actions', ['t' => $t, 'passed' => $passed])</div>@endif</div>
@endforeach</div>
@endforeach</div>

@else
@php
    $from = 6; $to = 24; $span = ($to - $from) * 60;
    $lanes = $tasks->groupBy(fn ($t) => $t->employee_id ?: 0);
    $nowMin = null;
    $nowSite = $site ?: ($sites->first()->id ?? null);
    if ($date === now()->toDateString() && $nowSite) { $zz = $tz[$nowSite] ?: 'UTC'; $x = now()->setTimezone($zz); $nowMin = $x->hour * 60 + $x->minute; }
@endphp
<div class="card">
<div class="tlh" style="--n:{{ $to - $from }};margin-left:170px">@for($h = $from; $h < $to; $h++)<span>{{ sprintf('%02d', $h) }}</span>@endfor</div>
@forelse($lanes as $emp => $list)
<div style="display:grid;grid-template-columns:170px 1fr;gap:0;align-items:center;margin-bottom:8px">
<div class="who" style="padding-right:10px">@if($emp)@include('partials.avatar', ['name' => $names[$emp] ?? '', 'size' => 'sm'])<b>{{ $names[$emp] ?? '' }}</b>@else<b class="muted">Anyone on shift</b>@endif</div>
<div class="tl" style="--n:{{ $to - $from }};height:{{ 14 + $list->count() * 26 }}px">
@foreach($list as $i => $t)
@php $z = $tz[$t->site_id] ?: 'UTC'; $e = $t->due_at->copy()->setTimezone($z); $end = $e->hour * 60 + $e->minute; $st = max($from * 60, $end - 60); $end = min($to * 60, max($end, $st + 20));
  $left = round(($st - $from * 60) / $span * 100, 2); $w = round(($end - $st) / $span * 100, 2);
  $cc = $t->isOverdue() ? 'c0' : ['open' => 'c1', 'in_progress' => 'c3', 'submitted' => 'c2', 'verified' => 'c4'][$t->status] ?? 'c1'; @endphp
<div class="seg {{ $cc }}" style="left:{{ $left }}%;width:{{ $w }}%;top:{{ 4 + $i * 26 }}px;bottom:auto;height:22px;justify-content:flex-start;padding:0 8px" title="{{ $t->title }} · due {{ $e->format('H:i') }}">{{ $t->title }}</div>
@endforeach
@if($nowMin !== null && $nowMin >= $from * 60 && $nowMin <= $to * 60)<span class="now" style="left:{{ round(($nowMin - $from * 60) / $span * 100, 2) }}%"></span>@endif
</div></div>
@empty<p class="muted">No tasks for this day.</p>@endforelse
<div class="legend"><span><i class="b1"></i>To do</span><span><i class="b3"></i>In progress</span><span><i class="b2"></i>Waiting for you</span><span><i class="b4"></i>Checked</span><span><i class="b0"></i>Overdue</span> <span>Each bar ends at the time the task is due.</span></div>
</div>
@endif
<div id="one-off"></div>
<form method="post" action="{{ route('tasks.create') }}" class="card">@csrf
<h3 style="margin-top:0">Give a one-off task</h3>
<div class="row" style="gap:12px;flex-wrap:wrap;align-items:end">
<div><label>Site</label><select name="site_id">@foreach($sites as $s)<option value="{{ $s->id }}" {{ $site === $s->id ? 'selected' : '' }}>{{ $s->name }}</option>@endforeach</select></div>
<div style="flex:1;min-width:200px"><label>What</label><input name="title" maxlength="120" required placeholder="Deep clean the terrace"></div>
<div><label>Day</label><input type="date" name="work_date" value="{{ $date }}" required></div>
<div><label>Due</label><input type="time" name="due_time" value="17:00" required></div>
<div><label>Person</label><select name="employee_id"><option value="">Anyone in the job title</option>@foreach($people as $p)<option value="{{ $p->id }}">{{ $p->display_name }}</option>@endforeach</select></div>
<div><label>or job title</label><select name="job_title_id"><option value="">None</option>@foreach($titles as $j)<option value="{{ $j->id }}">{{ $j->name }}</option>@endforeach</select></div>
<div><label>Priority</label><select name="priority"><option value="1">Normal</option><option value="2">High</option></select></div></div>
<label>Steps (optional, one per line; with steps it becomes a checklist)</label><textarea name="steps" rows="3" maxlength="4000"></textarea>
<label>Instructions (optional)</label><input name="instructions" maxlength="2000">
<label class="check"><input type="checkbox" name="require_photo" value="1"> Needs a photo as proof</label>
<p class="mt"><button class="btn primary">Add task</button></p></form>
</div>
@endsection
