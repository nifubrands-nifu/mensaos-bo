@extends('layouts.app')
@section('title', 'Task templates')
@section('content')
<h1>Task templates</h1>
<p class="sub">A template is a repeating duty, such as the opening checklist. Every day it becomes a task for whoever is on the published rota. "Each person" gives everyone in that role their own copy; "One shared task" is taken by the first person who accepts it.</p>
@if(session('ok'))<p class="ok">{{ session('ok') }}</p>@endif
@if($errors->any())<div class="card err">{{ $errors->first() }}</div>@endif
<form method="post" action="{{ route('tasks.template.save') }}" class="card">@csrf
@if($edit)<input type="hidden" name="id" value="{{ $edit->id }}">@endif
<h3 style="margin-top:0">{{ $edit ? 'Change template' : 'New template' }}</h3>
<div class="row" style="gap:12px;flex-wrap:wrap;align-items:end">
<div><label>Site</label><select name="site_id" {{ $edit ? 'disabled' : '' }}>@foreach($sites as $s)<option value="{{ $s->id }}" {{ $s->id === $site ? 'selected' : '' }}>{{ $s->name }}</option>@endforeach</select>@if($edit)<input type="hidden" name="site_id" value="{{ $edit->site_id }}">@endif</div>
<div style="flex:1;min-width:220px"><label>Name</label><input name="title" value="{{ old('title', $edit->title ?? '') }}" maxlength="120" required placeholder="Closing checklist"></div>
<div><label>Type</label><select name="kind"><option value="checklist" {{ old('kind', $edit->kind ?? 'checklist') === 'checklist' ? 'selected' : '' }}>Checklist</option><option value="task" {{ old('kind', $edit->kind ?? '') === 'task' ? 'selected' : '' }}>Single task</option></select></div>
<div><label>Done by (job title)</label><select name="job_title_id"><option value="">Anyone on the rota</option>@foreach($titles as $j)<option value="{{ $j->id }}" {{ (string) old('job_title_id', $edit->job_title_id ?? '') === (string) $j->id ? 'selected' : '' }}>{{ $j->name }}</option>@endforeach</select></div>
<div><label>Given to</label><select name="assign_mode"><option value="each" {{ old('assign_mode', $edit->assign_mode ?? 'each') === 'each' ? 'selected' : '' }}>Each person</option><option value="pool" {{ old('assign_mode', $edit->assign_mode ?? '') === 'pool' ? 'selected' : '' }}>One shared task</option></select></div>
<div><label>Due (site time)</label><input type="time" name="due_time" value="{{ old('due_time', $edit->due_time ?? '12:00') }}" required></div>
<div><label>Minutes</label><input type="number" name="estimated_minutes" min="1" max="600" value="{{ old('estimated_minutes', $edit->estimated_minutes ?? '') }}" style="width:90px"></div>
<div><label>Priority</label><select name="priority"><option value="1">Normal</option><option value="2" {{ (int) old('priority', $edit->priority ?? 1) === 2 ? 'selected' : '' }}>High</option></select></div></div>
<label>Days</label><div class="row" style="gap:12px;flex-wrap:wrap">@php $sel = old('days', $edit ? $edit->dayList() : [1,2,3,4,5,6,7]); @endphp @foreach($days as $n => $l)<label class="check"><input type="checkbox" name="days[]" value="{{ $n }}" {{ in_array($n, array_map('intval', (array) $sel), true) ? 'checked' : '' }}> {{ $l }}</label>@endforeach</div>
<label>Steps (one per line)</label><textarea name="steps" rows="6" maxlength="6000" placeholder="Wipe all tables&#10;Mop the floor&#10;Empty the bins">{{ old('steps', $edit ? implode("\n", $edit->steps ?? []) : '') }}</textarea>
<label>Instructions (optional)</label><input name="instructions" value="{{ old('instructions', $edit->instructions ?? '') }}" maxlength="2000">
<label class="check"><input type="checkbox" name="require_photo" value="1" {{ old('require_photo', $edit->require_photo ?? false) ? 'checked' : '' }}> Needs a photo as proof before it can be handed in</label>
<div class="row" style="gap:12px;flex-wrap:wrap;align-items:end"><div><label>Spot-check with inspection form</label><select name="inspection_template_id"><option value="">No spot checks</option>@foreach($inspections as $f)@if($f->site_id === $site)<option value="{{ $f->id }}" {{ (string) old('inspection_template_id', $edit->inspection_template_id ?? '') === (string) $f->id ? 'selected' : '' }}>{{ $f->name }}</option>@endif @endforeach</select></div>
<div><label>Share checked (%)</label><input type="number" name="inspect_pct" min="0" max="100" value="{{ old('inspect_pct', $edit->inspect_pct ?? 0) }}" style="width:90px"></div></div>
<p class="muted">Picked at random when the work is handed in. Picked work can only be closed after a passing inspection, and a failed inspection sends it back.</p>
<p class="mt"><button class="btn primary">{{ $edit ? 'Save template' : 'Add template' }}</button> @if($edit)<a class="btn" href="{{ route('tasks.templates') }}">Cancel</a>@endif</p></form>
<div class="card"><h3 style="margin-top:0">Templates</h3><table class="nodt"><thead><tr><th>Name</th><th>Site</th><th>Done by</th><th>Days</th><th>Due</th><th class="n">Steps</th><th></th></tr></thead><tbody>
@forelse($tpls as $t)<tr><td><b>{{ $t->title }}</b> @if(! $t->is_active)<span class="badge off">Off</span>@endif <span class="muted">{{ $t->kind }}, {{ $t->assign_mode === 'pool' ? 'shared' : 'each person' }}</span></td><td>{{ $siteNames[$t->site_id] ?? '' }}</td><td>{{ $t->job_title_id ? ($titleNames[$t->job_title_id] ?? '') : 'Anyone on the rota' }}</td>
<td>{{ count($t->dayList()) === 7 ? 'Every day' : collect($t->dayList())->map(fn ($d) => $days[$d])->implode(' ') }}</td><td>{{ $t->due_time }}</td><td class="n">{{ count($t->steps ?? []) }}@if($t->require_photo) <span class="badge">photo</span>@endif @if($t->inspect_pct)<span class="badge">{{ $t->inspect_pct }}% checked</span>@endif</td>
<td style="white-space:nowrap"><a class="btn small" href="{{ route('tasks.templates', ['edit' => $t->id]) }}">Change</a>
<form method="post" action="{{ route('tasks.template.toggle', $t) }}" class="inline">@csrf<button class="btn small">{{ $t->is_active ? 'Turn off' : 'Turn on' }}</button></form>
<form method="post" action="{{ route('tasks.template.delete', $t) }}" class="inline" onsubmit="return confirm('Delete this template? Tasks already made from it stay.')">@csrf @method('DELETE')<button class="btn small">Delete</button></form></td></tr>
@empty<tr><td colspan="7" class="muted">No templates yet. Add the first one above, for example an opening or closing checklist.</td></tr>@endforelse</tbody></table></div>
@endsection
