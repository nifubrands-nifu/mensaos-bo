@extends('layouts.app')
@section('title', 'Stock take plan')
@section('content')
<h1>Stock take plan</h1>
<p class="sub">Set this up first. For each site and shift, say how many counts must be done and who is responsible. The stock app only lets a responsible person start a count, during that shift, up to the number planned. Today's progress is shown beside each shift and in the owner app.</p>
@if(session('ok'))<p class="ok">{{ session('ok') }}</p>@endif
@if($errors->any())<div class="card err">{{ $errors->first() }}</div>@endif
<form method="post" action="{{ route('stocktake.save') }}" class="card">@csrf
@if($edit)<input type="hidden" name="id" value="{{ $edit->id }}">@endif
<h3 style="margin-top:0">{{ $edit ? 'Change shift' : 'New shift' }}</h3>
<div class="row" style="gap:12px;flex-wrap:wrap;align-items:end">
<div><label>Site</label><select name="site_id" onchange="location='{{ route('stocktake.plan') }}?site='+this.value" {{ $edit ? 'disabled' : '' }}>@foreach($sites as $s)<option value="{{ $s->id }}" {{ $s->id === $site ? 'selected' : '' }}>{{ $s->name }}</option>@endforeach</select>@if($edit)<input type="hidden" name="site_id" value="{{ $edit->site_id }}">@endif</div>
<div><label>Shift name</label><input name="name" value="{{ old('name', $edit->name ?? '') }}" placeholder="Opening, Lunch, Closing" maxlength="80" required></div>
<div><label>Starts</label><input type="time" name="starts_at" value="{{ old('starts_at', $edit->starts_at ?? '06:00') }}" required></div>
<div><label>Ends</label><input type="time" name="ends_at" value="{{ old('ends_at', $edit->ends_at ?? '10:00') }}" required></div>
<div><label>Counts in the shift</label><input type="number" name="takes" min="1" max="10" value="{{ old('takes', $edit->takes ?? 1) }}" style="width:90px" required></div>
<div><label>What is counted</label><select name="storage_id"><option value="">The whole site</option>@foreach($storages->where('site_id', $site) as $st)<option value="{{ $st->id }}" {{ (string) old('storage_id', $edit->storage_id ?? '') === (string) $st->id ? 'selected' : '' }}>{{ $st->name }}</option>@endforeach</select></div></div>
<label>Days</label><div class="row" style="gap:12px;flex-wrap:wrap">@php $sel = old('days', $edit ? $edit->dayList() : [1,2,3,4,5,6,7]); @endphp @foreach($days as $n => $l)<label class="check"><input type="checkbox" name="days[]" value="{{ $n }}" {{ in_array($n, $sel) ? 'checked' : '' }}> {{ $l }}</label>@endforeach</div>
<label>Responsible (they are the only ones who can start these counts)</label>
<div class="row" style="gap:14px;flex-wrap:wrap">@php $chosen = old('user_ids', $edit ? $edit->users->pluck('id')->all() : []); @endphp @forelse($people as $p)<label class="check"><input type="checkbox" name="user_ids[]" value="{{ $p->id }}" {{ in_array($p->id, $chosen) ? 'checked' : '' }}> {{ $p->name }} <small class="muted">{{ $p->role }}</small></label>@empty<span class="muted">No one can count stock at this site yet. Give a user the stock adjustment permission and access to the site.</span>@endforelse</div>
<label>Notes (optional)</label><input name="notes" value="{{ old('notes', $edit->notes ?? '') }}" maxlength="255">
<p class="mt"><button class="btn primary">{{ $edit ? 'Save shift' : 'Add shift' }}</button> @if($edit)<a class="btn" href="{{ route('stocktake.plan', ['site' => $edit->site_id]) }}">Cancel</a>@endif</p></form>
<div class="card"><h3 style="margin-top:0">Planned shifts</h3>
<table><thead><tr><th>Site</th><th>Shift</th><th>Time</th><th>Days</th><th class="n">Counts</th><th>Counts</th><th>Responsible</th><th>Today</th><th></th></tr></thead><tbody>
@forelse($rules as $r)@php $t = $today[$r->id] ?? null; $dn = collect($r->dayList())->map(fn ($d) => $days[$d])->implode(' '); @endphp
<tr><td>{{ $siteNames[$r->site_id] ?? '' }}</td><td><b>{{ $r->name }}</b> @if(! $r->is_active)<span class="badge off">Off</span>@endif</td><td>{{ $r->starts_at }} to {{ $r->ends_at }}</td><td>{{ count($r->dayList()) === 7 ? 'Every day' : $dn }}</td><td class="n">{{ $r->takes }}</td>
<td>{{ $r->storage_id ? ($storages->firstWhere('id', $r->storage_id)->name ?? '') : 'Whole site' }}</td><td>{{ $r->users->pluck('name')->implode(', ') }}</td>
<td>@if($t){{ $t['done'] }} of {{ $t['takes'] }} <span class="badge {{ $t['state'] === 'complete' ? '' : ($t['state'] === 'missed' ? 'off' : '') }}">{{ ucfirst($t['state']) }}</span>@else<span class="muted">not today</span>@endif</td>
<td style="white-space:nowrap"><a class="btn small" href="{{ route('stocktake.plan', ['edit' => $r->id]) }}">Change</a>
<form method="post" action="{{ route('stocktake.toggle', $r) }}" class="inline">@csrf<button class="btn small">{{ $r->is_active ? 'Turn off' : 'Turn on' }}</button></form>
<form method="post" action="{{ route('stocktake.delete', $r) }}" class="inline" onsubmit="return confirm('Delete this shift?')">@csrf @method('DELETE')<button class="btn small">Delete</button></form></td></tr>
@empty<tr><td colspan="9" class="muted">Nothing planned yet, so the stock app cannot start a count. Add the first shift above.</td></tr>@endforelse</tbody></table></div>
@endsection
