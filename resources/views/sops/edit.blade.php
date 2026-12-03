@extends('layouts.app')
@section('title', $sop ? 'Edit procedure' : 'New procedure')
@section('content')
<h1>{{ $sop ? 'Edit procedure' : 'New procedure' }}</h1>
@if($errors->any())<div class="card err">{{ $errors->first() }}</div>@endif
@if(session('ok'))<p class="ok">{{ session('ok') }}</p>@endif
<form method="post" action="{{ route('sops.save') }}" class="card">@csrf
@if($sop)<input type="hidden" name="id" value="{{ $sop->id }}">@endif
<div class="row" style="gap:12px;flex-wrap:wrap;align-items:end">
<div style="flex:1;min-width:240px"><label>Name</label><input name="title" value="{{ old('title', $sop->title ?? '') }}" maxlength="120" required placeholder="Closing the kitchen"></div>
<div><label>Department</label><select name="department_id"><option value="">Any</option>@foreach($depts as $d)<option value="{{ $d->id }}" {{ (string) old('department_id', $sop->department_id ?? '') === (string) $d->id ? 'selected' : '' }}>{{ $d->name }}</option>@endforeach</select></div>
<div><label>Review every (months)</label><input type="number" name="review_months" min="1" max="60" value="{{ old('review_months', $sop->review_months ?? '') }}" style="width:100px"></div></div>
<label class="check" style="margin-top:12px"><input type="checkbox" name="must_read" value="1" {{ old('must_read', $mustRead) ? 'checked' : '' }}> Staff must read and acknowledge it</label>
<div class="row" style="gap:12px;flex-wrap:wrap"><div><label>Job titles (none selected = everyone)</label><select name="job_title_ids[]" multiple size="5" style="min-width:200px">@foreach($titles as $j)<option value="{{ $j->id }}" {{ in_array($j->id, old('job_title_ids', $selTitles)) ? 'selected' : '' }}>{{ $j->name }}</option>@endforeach</select></div>
<div><label>Sites (none selected = all)</label><select name="site_ids[]" multiple size="5" style="min-width:200px">@foreach($sites as $s)<option value="{{ $s->id }}" {{ in_array($s->id, old('site_ids', $selSites)) ? 'selected' : '' }}>{{ $s->name }}</option>@endforeach</select></div></div>
<p class="muted">If this is not ticked the procedure sits in the staff library for anyone to read, with nothing to acknowledge. Hold Ctrl or Cmd to pick several.</p>
<label>Text of {{ $draft ? 'the draft (version '.$draft->number.')' : ($current ? 'the next version (the published one is version '.$current->number.')' : 'the first version') }}</label>
<textarea name="body" rows="16" maxlength="60000" placeholder="# Purpose&#10;Why this matters.&#10;&#10;# Steps&#10;1. First do this&#10;2. Then this&#10;- A bullet point is a line starting with a dash">{{ old('body', $draft->body ?? ($current->body ?? '')) }}</textarea>
<p class="muted">A line starting with # is a heading, with 1. a numbered step, with - a bullet. Staff app and this page show it as written.</p>
<label>What changed (optional)</label><input name="change_note" maxlength="255" value="{{ old('change_note', $draft->change_note ?? '') }}">
<p class="mt"><button class="btn" name="action" value="draft">Save draft</button> <button class="btn primary" name="action" value="publish" onclick="return confirm('Publish now? People who must read it will be asked to acknowledge it.')">Publish</button> <a class="btn" href="{{ route('sops.index') }}">Back</a></p></form>
@if($history->isNotEmpty())<div class="card"><h3 style="margin-top:0">Versions</h3><table class="nodt"><tbody>@foreach($history as $h)<tr><td>v{{ $h->number }}</td><td><span class="badge {{ $h->status === 'published' ? '' : 'off' }}">{{ ucfirst($h->status) }}</span></td><td>{{ $h->published_at?->format('d M Y') }}</td><td class="muted">{{ $h->change_note }}</td></tr>@endforeach</tbody></table></div>@endif
@endsection
