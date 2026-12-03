@extends('layouts.app')
@section('title', 'Inspect')
@section('content')
<h1>Inspect</h1>
@if($errors->any())<div class="card err">{{ $errors->first() }}</div>@endif
@if(! $tpl)
<form method="get" class="card"><label>Inspection form</label><select name="template">@foreach($tpls as $t)<option value="{{ $t->id }}">{{ $t->name }} ({{ $siteNames[$t->site_id] ?? '' }})</option>@endforeach</select>
<p class="mt"><button class="btn primary">Start</button></p>@if($tpls->isEmpty())<p class="muted">There are no inspection forms yet. <a href="{{ route('inspections.templates') }}">Add one</a>.</p>@endif</form>
@else
<form method="post" action="{{ route('inspections.store') }}" class="card">@csrf
<input type="hidden" name="template_id" value="{{ $tpl->id }}">@if($task)<input type="hidden" name="task_id" value="{{ $task->id }}">@endif
<h3 style="margin-top:0">{{ $tpl->name }} <span class="muted">pass mark {{ $tpl->pass_mark }}%</span></h3>
@if($task)<p class="sub">Checking the task "{{ $task->title }}"@if($employee) by {{ $employee->display_name }}@endif. A fail sends it back to them.</p>
@else<div class="row" style="gap:12px;flex-wrap:wrap"><div><label>Whose work (optional)</label><select name="employee_id"><option value="">Nobody in particular</option>@foreach($people as $p)<option value="{{ $p->id }}">{{ $p->display_name }}</option>@endforeach</select></div>
<div><label>Area (optional)</label><input name="zone" maxlength="80" placeholder="Ground floor washroom"></div></div>@endif
<table class="nodt"><thead><tr><th>Point</th><th>Pass</th><th>Fail</th><th>N/A</th></tr></thead><tbody>
@foreach($tpl->items as $i => $text)<tr><td>{{ $text }}</td>@foreach(['pass', 'fail', 'na'] as $v)<td><input type="radio" name="results[{{ $i }}]" value="{{ $v }}" required {{ old("results.$i") === $v ? 'checked' : '' }} aria-label="{{ $v }}: {{ $text }}"></td>@endforeach</tr>@endforeach</tbody></table>
<label>Notes (optional)</label><input name="notes" maxlength="500">
<p class="mt"><button class="btn primary">Record inspection</button> <a class="btn" href="{{ route('inspections.index') }}">Cancel</a></p></form>
@endif
@endsection
