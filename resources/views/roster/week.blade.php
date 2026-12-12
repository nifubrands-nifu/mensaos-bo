@extends('layouts.app')
@section('title', 'Rota')
@section('content')
<div class="hr">
@if(! $site)<h1>Rota</h1><p class="muted">No sites available.</p>@else
@php
    $mgr = $u->allows('hr.manage');
    $cut = fn ($s) => \App\Services\RosterService::minutes($s->start_time, $s->end_time) - $s->break_minutes;
    $totH = round($shifts->whereNotNull('employee_id')->sum(fn ($s) => max(0, $cut($s))) / 60, 1);
    $openN = $shifts->whereNull('employee_id')->count();
    $today = now()->toDateString();
    $rows = collect([null])->merge($people);
    $tcol = fn ($id) => $id ? 'c'.($id % 6) : 'c5';
@endphp
<div class="hr-head"><div><h1>Rota</h1><p class="sub">Week of {{ $days->first()->format('j M') }} – {{ $days->last()->format('j M Y') }}. Striped shifts are drafts: staff see them only once published.</p><p class="no-print" style="margin:4px 0"><a href="{{ route('roster.calendar', ['site' => $site->id, 'month' => $monday->format('Y-m')]) }}">Month calendar</a> · <a href="{{ route('roster.types') }}">Shift types</a> · @include('documents._print', ['type' => 'rota', 'id' => $site->id, 'week' => $days->first()->toDateString(), 'label' => 'Print rota'])</p></div>
<div class="hr-tools"><form method="get"><select name="site" onchange="this.form.submit()">@foreach($sites as $s)<option value="{{ $s->id }}" {{ $s->id === $site->id ? 'selected' : '' }}>{{ $s->name }}</option>@endforeach</select><input type="date" name="week" value="{{ $monday->toDateString() }}"><button class="btn">Go</button></form>
<div class="nav2"><a href="{{ route('roster.week', ['site' => $site->id, 'week' => $monday->copy()->subWeek()->toDateString()]) }}">‹</a><a href="{{ route('roster.week', ['site' => $site->id, 'week' => now()->startOfWeek()->toDateString()]) }}" style="width:auto;padding:0 12px;border-radius:17px;font-size:13px">This week</a><a href="{{ route('roster.week', ['site' => $site->id, 'week' => $monday->copy()->addWeek()->toDateString()]) }}">›</a></div>
@if($mgr)<button type="button" class="btn cta" data-add="" data-date="{{ $monday->toDateString() }}">+ Add shift</button>@endif</div></div>
@if(session('ok'))<p class="ok">{{ session('ok') }}</p>@endif
@if($errors->any())<div class="card err">{{ $errors->first() }}</div>@endif
@if($warnings)<div class="flash bad"><b>Check:</b>@foreach($warnings as $w)<div>{{ $w }}</div>@endforeach</div>@endif
<div class="stats">
<div class="stat"><small>Shifts</small><b>{{ $shifts->count() }}</b></div>
<div class="stat"><small>Scheduled hours</small><b>{{ $totH }}</b></div>
<div class="stat {{ $drafts ? 'warn' : '' }}"><small>Drafts</small><b>{{ $drafts }}</b><em>not yet published</em></div>
<div class="stat {{ $openN ? 'warn' : '' }}"><small>Open shifts</small><b>{{ $openN }}</b><em>nobody assigned</em></div>
<div class="stat"><small>People</small><b>{{ $people->count() }}</b></div></div>
<div class="card" style="overflow-x:auto;padding:12px"><table class="rt nodt">
<tr><th>Person</th>@foreach($days as $d)<th class="{{ $d->toDateString() === $today ? 'today' : '' }}">{{ $d->format('D') }}<small>{{ $d->day }}</small></th>@endforeach<th>Hours</th></tr>
@foreach($rows as $p)
<tr class="{{ $p ? '' : 'open' }}"><td>@if($p)<span class="who">@include('partials.avatar', ['name' => $p->display_name])<b>{{ $p->display_name }}</b></span>@else<b>Open shifts</b><small class="muted" style="display:block">Nobody assigned</small>@endif</td>
@foreach($days as $d)@php $ds = $d->toDateString(); $cell = $shifts->filter(fn ($s) => $s->work_date->toDateString() === $ds && ($p ? $s->employee_id === $p->id : $s->employee_id === null)); @endphp
<td class="{{ $ds === $today ? 'today' : '' }}">
@foreach($cell as $s)
<button type="button" class="shift {{ $tcol($s->job_title_id) }} {{ $s->status === 'draft' ? 'draft' : '' }}" @if($mgr) data-edit="{{ route('roster.shift.update', $s) }}" data-del="{{ route('roster.shift.delete', $s) }}" data-emp="{{ $s->employee_id }}" data-date="{{ $ds }}" data-start="{{ $s->start_time }}" data-end="{{ $s->end_time }}" data-brk="{{ $s->break_minutes }}" data-pub="{{ $s->status === 'published' ? 1 : 0 }}" data-who="{{ $p?->display_name ?? 'Open shift' }}" @endif>
<b>{{ $s->start_time }}–{{ $s->end_time }}</b><small>{{ $titleNames[$s->job_title_id] ?? '' }}{{ $s->status === 'draft' ? ' · draft' : '' }}</small></button>
@endforeach
@if($mgr)<button type="button" class="btn small" style="opacity:.55;padding:1px 8px" data-add="{{ $p?->id }}" data-date="{{ $ds }}" title="Add a shift">+</button>@endif
</td>@endforeach
<td><b>{{ $p ? ($hours[$p->id] ?? 0) : '' }}</b></td></tr>
@endforeach
<tr class="cover"><td>Staffed</td>@foreach($days as $d)@php $n = $shifts->filter(fn ($s) => $s->work_date->toDateString() === $d->toDateString() && $s->employee_id)->pluck('employee_id')->unique()->count(); @endphp<td class="{{ $n === 0 ? 'low' : '' }}">{{ $n }} {{ $n === 1 ? 'person' : 'people' }}</td>@endforeach<td></td></tr>
</table></div>

@if($mgr)
<dialog class="dlg" id="addDlg"><h3>Add a shift</h3>
<form method="post" action="{{ route('roster.shift.create') }}">@csrf<input type="hidden" name="site_id" value="{{ $site->id }}">
<div class="grid2"><div class="full"><label>Person</label><select name="employee_id" id="aEmp"><option value="">Open shift</option>@foreach($people as $p)<option value="{{ $p->id }}">{{ $p->display_name }}</option>@endforeach</select></div>
<div><label>Date</label><input type="date" name="work_date" id="aDate" value="{{ $monday->toDateString() }}" required></div><div><label>Role</label><select name="job_title_id"><option value=""></option>@foreach($titles as $t)<option value="{{ $t->id }}">{{ $t->name }}</option>@endforeach</select></div>
@php($stypes = \App\Models\ShiftType::where('is_active', true)->where(fn ($q) => $q->whereNull('site_id')->orWhere('site_id', $site->id))->orderBy('start_time')->get())
@if($stypes->count())<div class="full"><label>Shift <span class="muted">(fills the times; change them if you need to)</span></label><select name="shift_type_id" onchange="var o=this.selectedOptions[0];if(o.dataset.s){var f=this.form;f.start_time.value=o.dataset.s;f.end_time.value=o.dataset.e;f.break_minutes.value=o.dataset.b}"><option value="">Custom times</option>@foreach($stypes as $st)<option value="{{ $st->id }}" data-s="{{ $st->start_time }}" data-e="{{ $st->end_time }}" data-b="{{ $st->break_minutes }}">{{ $st->name }} · {{ $st->start_time }}–{{ $st->end_time }} · {{ $st->hours() }} h</option>@endforeach</select></div>@endif
<div><label>Start</label><input type="time" name="start_time" required></div><div><label>End</label><input type="time" name="end_time" required></div>
<div><label>Break (min)</label><input type="number" name="break_minutes" min="0" value="0"></div><div><label>Notes</label><input type="text" name="notes" maxlength="255"></div></div>
<p class="mt"><button class="btn primary">Add shift</button> <button type="button" class="btn" data-close>Cancel</button></p></form></dialog>

<dialog class="dlg" id="editDlg"><h3>Edit shift <small class="muted" id="eWho"></small></h3>
<form method="post" id="eForm">@csrf<input type="hidden" name="site_id" value="{{ $site->id }}"><input type="hidden" name="work_date" id="eDate"><input type="hidden" name="employee_id" id="eEmp">
<div class="grid2"><div><label>Start</label><input type="time" name="start_time" id="eStart" required></div><div><label>End</label><input type="time" name="end_time" id="eEnd" required></div>
<div><label>Break (min)</label><input type="number" name="break_minutes" id="eBrk" min="0"></div><div id="eReasonBox"><label>Reason to change</label><input type="text" name="reason" id="eReason" maxlength="255"></div></div>
<p class="mt"><button class="btn primary">Save</button> <button type="button" class="btn" data-close>Cancel</button></p></form>
<form method="post" id="dForm" style="margin-top:14px;border-top:1px solid var(--line);padding-top:12px">@csrf<span id="dReasonBox"><input type="text" name="reason" id="dReason" placeholder="Reason for removing" maxlength="255" style="width:60%;display:inline-block"></span> <button class="btn">Remove shift</button></form></dialog>

<div class="card" style="flex:1;min-width:260px"><h3 style="margin-top:0">Publish and copy</h3>
<form method="post" action="{{ route('roster.publish') }}" class="inline">@csrf<input type="hidden" name="site_id" value="{{ $site->id }}"><input type="hidden" name="from" value="{{ $days->first()->toDateString() }}"><input type="hidden" name="to" value="{{ $days->last()->toDateString() }}"><button class="btn primary" {{ $drafts ? '' : 'disabled' }}>Publish {{ $drafts }} draft shift(s)</button></form>
<form method="post" action="{{ route('roster.copy') }}" style="margin-top:10px">@csrf<input type="hidden" name="site_id" value="{{ $site->id }}"><input type="hidden" name="from" value="{{ $monday->toDateString() }}"><label>Copy this week to the week of</label><input type="date" name="to" value="{{ $monday->copy()->addWeek()->toDateString() }}"> <button class="btn">Copy as drafts</button></form></div>
<script>
(function () {
  var $ = function (i) { return document.getElementById(i); };
  document.querySelectorAll('[data-close]').forEach(function (b) { b.onclick = function () { b.closest('dialog').close(); }; });
  document.querySelectorAll('[data-add]').forEach(function (b) { b.onclick = function () { $('aEmp').value = b.dataset.add || ''; $('aDate').value = b.dataset.date; $('addDlg').showModal(); }; });
  document.querySelectorAll('.shift[data-edit]').forEach(function (b) { b.onclick = function () {
    var d = b.dataset; $('eForm').action = d.edit; $('dForm').action = d.del; $('eDate').value = d.date; $('eEmp').value = d.emp || '';
    $('eStart').value = d.start; $('eEnd').value = d.end; $('eBrk').value = d.brk; $('eWho').textContent = '· ' + d.who + ', ' + d.date;
    var pub = d.pub === '1'; $('eReasonBox').style.display = pub ? '' : 'none'; $('dReason').required = pub; $('dReasonBox').style.display = pub ? '' : 'none'; $('editDlg').showModal();
  }; });
})();
</script>
@endif
@if($mgr)
<div class="card"><h3 style="margin-top:0">Availability (when people cannot work)</h3>
@foreach($people as $p)@if(isset($unavail[$p->id]))<div style="margin-bottom:6px"><b>{{ $p->display_name }}</b>:
@foreach($unavail[$p->id] as $a)<span class="st info">{{ $a->weekday ? ['','Mon','Tue','Wed','Thu','Fri','Sat','Sun'][$a->weekday] : $a->on_date?->format('Y-m-d') }} {{ $a->start_time ? $a->start_time.'–'.$a->end_time : 'all day' }}@if($a->reason) ({{ $a->reason }})@endif</span> <form method="post" action="{{ route('roster.avail.remove', $a) }}" class="inline">@csrf <button class="btn small">x</button></form> @endforeach</div>@endif @endforeach
<form method="post" action="" id="avail" class="row" style="gap:8px;flex-wrap:wrap;align-items:flex-end;margin-top:10px" onsubmit="this.action='{{ url('hr/roster/availability') }}/'+this.employee.value">@csrf
<div><label>Person</label><select name="employee">@foreach($people as $p)<option value="{{ $p->id }}">{{ $p->display_name }}</option>@endforeach</select></div>
<div><label>Weekday</label><select name="weekday"><option value=""></option>@foreach(['Mon','Tue','Wed','Thu','Fri','Sat','Sun'] as $i => $n)<option value="{{ $i + 1 }}">{{ $n }}</option>@endforeach</select></div><div><label>or date</label><input type="date" name="on_date"></div>
<div><label>From</label><input type="time" name="start_time"></div><div><label>To</label><input type="time" name="end_time"></div><div><label>Reason</label><input type="text" name="reason" maxlength="255"></div><div><button class="btn">Add</button></div></form></div>
@endif
@endif
</div>
@endsection
