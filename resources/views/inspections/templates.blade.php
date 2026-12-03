@extends('layouts.app')
@section('title', 'Inspection forms')
@section('content')
<h1>Inspection forms</h1>
<p class="sub">A form lists what an inspector looks at, such as a washroom or a station. Each point is marked pass, fail or not applicable. Link a form to a task template to spot-check a share of the work that is handed in.</p>
@if(session('ok'))<p class="ok">{{ session('ok') }}</p>@endif
@if($errors->any())<div class="card err">{{ $errors->first() }}</div>@endif
<form method="post" action="{{ route('inspections.template.save') }}" class="card">@csrf
@if($edit)<input type="hidden" name="id" value="{{ $edit->id }}">@endif
<h3 style="margin-top:0">{{ $edit ? 'Change form' : 'New form' }}</h3>
<div class="row" style="gap:12px;flex-wrap:wrap;align-items:end">
<div><label>Site</label><select name="site_id" {{ $edit ? 'disabled' : '' }}>@foreach($sites as $s)<option value="{{ $s->id }}" {{ $s->id === $site ? 'selected' : '' }}>{{ $s->name }}</option>@endforeach</select>@if($edit)<input type="hidden" name="site_id" value="{{ $edit->site_id }}">@endif</div>
<div style="flex:1;min-width:220px"><label>Name</label><input name="name" value="{{ old('name', $edit->name ?? '') }}" maxlength="120" required placeholder="Washroom inspection"></div>
<div><label>Pass mark (%)</label><input type="number" name="pass_mark" min="1" max="100" value="{{ old('pass_mark', $edit->pass_mark ?? 80) }}" style="width:90px" required></div></div>
<label>Things to check (one per line)</label><textarea name="items" rows="7" maxlength="6000" required placeholder="Floors clean and dry&#10;Soap and paper stocked&#10;No odour">{{ old('items', $edit ? implode("\n", $edit->items) : '') }}</textarea>
<p class="mt"><button class="btn primary">{{ $edit ? 'Save form' : 'Add form' }}</button> @if($edit)<a class="btn" href="{{ route('inspections.templates') }}">Cancel</a>@endif</p></form>
<div class="card"><h3 style="margin-top:0">Forms</h3><table class="nodt"><thead><tr><th>Name</th><th>Site</th><th class="n">Points</th><th class="n">Pass mark</th><th></th></tr></thead><tbody>
@forelse($tpls as $t)<tr><td><b>{{ $t->name }}</b> @if(! $t->is_active)<span class="badge off">Off</span>@endif</td><td>{{ $siteNames[$t->site_id] ?? '' }}</td><td class="n">{{ count($t->items) }}</td><td class="n">{{ $t->pass_mark }}%</td>
<td style="white-space:nowrap"><a class="btn small primary" href="{{ route('inspections.new', ['template' => $t->id]) }}">Inspect now</a> <a class="btn small" href="{{ route('inspections.templates', ['edit' => $t->id]) }}">Change</a>
<form method="post" action="{{ route('inspections.template.toggle', $t) }}" class="inline">@csrf<button class="btn small">{{ $t->is_active ? 'Turn off' : 'Turn on' }}</button></form>
<form method="post" action="{{ route('inspections.template.delete', $t) }}" class="inline" onsubmit="return confirm('Delete this form? Inspections already recorded keep their results.')">@csrf @method('DELETE')<button class="btn small">Delete</button></form></td></tr>
@empty<tr><td colspan="5" class="muted">No forms yet. Add the first one above.</td></tr>@endforelse</tbody></table></div>
@endsection
