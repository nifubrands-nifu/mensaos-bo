@extends('layouts.app')
@section('title', 'Audit and controls')
@section('content')
@php
$u = auth()->user();
$mng = $u->allows('accounting.manage');
$m = fn ($c) => number_format($c / 100, 2);
$tabs = ['alerts' => 'Alerts', 'sod' => 'Segregation of duties', 'limits' => 'Authorisation limits', 'evidence' => 'Evidence', 'history' => 'Transaction history'];
@endphp
<h1>Audit and internal controls</h1>
<p class="sub">Reports for all of this are under Finance Reports, Audit and internal controls. Every change here is written to the audit log, which cannot be edited.</p>
@if(session('ok'))<p class="ok">{{ session('ok') }}</p>@endif
@if($errors->any())<div class="card err">{{ $errors->first() }}</div>@endif
<p>@foreach($tabs as $k => $l)<a class="btn {{ $tab === $k ? 'primary' : '' }}" href="{{ route('controls.show', ['tab' => $k]) }}">{{ $l }}</a> @endforeach</p>

@if($tab === 'alerts')
<div class="row" style="gap:8px;align-items:end;flex-wrap:wrap">
@foreach(['open' => 'Open', 'reviewed' => 'Reviewed', 'dismissed' => 'Dismissed'] as $k => $l)<a class="btn {{ $status === $k ? 'primary' : '' }}" href="{{ route('controls.show', ['tab' => 'alerts', 'status' => $k]) }}">{{ $l }} ({{ $counts[$k] ?? 0 }})</a>@endforeach
@if($mng)<form method="post" action="{{ route('controls.scan') }}" class="row" style="gap:6px;align-items:end">@csrf<div><label>From</label><input type="date" name="from" value="{{ now()->subDays(29)->toDateString() }}"></div><div><label>To</label><input type="date" name="to" value="{{ now()->toDateString() }}"></div><button class="btn">Scan now</button></form>@endif</div>
<p class="sub">The scan runs every night. It looks for: manual journals entered after hours, large round-sum journals, backdated journals, bursts of reversals and voids by one person, repeated failed sign-ins from one address, reopened months and approvals refused for being over a limit. Each finding is raised once.</p>
<div class="card"><table><thead><tr><th>Severity</th><th>What</th><th>Detected</th><th>Review</th></tr></thead><tbody>
@foreach($alerts as $a)<tr><td>{{ ucfirst($a->severity) }}</td><td>{{ $a->summary }}@if($a->subject_type === 'journal_entry') <a href="{{ route('accounting.show', (int) $a->subject_key) }}">Open journal</a> @endif <a href="{{ route('controls.show', ['tab' => 'history', 'type' => $a->subject_type, 'id' => $a->subject_key]) }}">History</a></td><td>{{ $a->detected_at->format('Y-m-d H:i') }}</td>
<td>@if($a->status === 'open' && $mng)<form method="post" action="{{ route('controls.review', $a) }}" style="display:flex;gap:4px">@csrf<input name="note" placeholder="What you found" required><select name="status"><option value="reviewed">Reviewed</option><option value="dismissed">Dismiss</option></select><button class="btn">Save</button></form>
@elseif($a->status !== 'open'){{ ucfirst($a->status) }} by {{ $names[$a->reviewed_by] ?? '' }}: {{ $a->review_note }} @if($mng)<form method="post" action="{{ route('controls.review', $a) }}" style="display:inline">@csrf<input type="hidden" name="status" value="open"><button class="btn">Reopen</button></form>@endif @endif</td></tr>@endforeach</tbody></table>
@if($alerts->isEmpty())<p class="muted">Nothing here.</p>@endif</div>

@elseif($tab === 'sod')
<p class="sub">Roles that hold two rights that should be kept apart. Accepting a conflict needs a reason and someone other than the person concerned; it is listed in the report with who accepted it, and can expire.</p>
<div class="card"><table><thead><tr><th>Person</th><th>Role</th><th>Conflict</th><th>Status</th><th></th></tr></thead><tbody>
@foreach($conflicts as $c)<tr><td>{{ $c['user']->name }}</td><td>{{ $c['user']->role }}</td><td>{{ $c['text'] }} <span class="muted">({{ $c['rights'] }})</span></td><td>{{ $c['waiver'] ? 'Accepted: '.$c['waiver']->reason : 'Open' }}</td>
<td>@if($mng && $c['waiver'])<form method="post" action="{{ route('controls.unwaive', $c['waiver']) }}">@csrf<button class="btn">Withdraw</button></form>@elseif($mng && $c['user']->id !== $u->id)<form method="post" action="{{ route('controls.waive') }}" style="display:flex;gap:4px">@csrf<input type="hidden" name="user_id" value="{{ $c['user']->id }}"><input type="hidden" name="pair" value="{{ $c['pair'] }}"><input name="reason" placeholder="Reason and compensating control" required><input type="date" name="until" title="Until (optional)"><button class="btn">Accept</button></form>@endif</td></tr>@endforeach</tbody></table>
@if(empty($conflicts))<p class="muted">No conflicts.</p>@endif</div>

@elseif($tab === 'limits')
<p class="sub">The largest amount someone may post, approve or release. A limit on a person beats one on their role. Where none is set, there is no limit. Going over the limit is refused, and the attempt is logged.</p>
@if($mng)
<form method="post" action="{{ route('controls.limit.save') }}" class="card">@csrf
<div class="row" style="gap:12px;flex-wrap:wrap;align-items:end">
<div><label>For</label><select name="action">@foreach($actions as $k => $l)<option value="{{ $k }}">{{ $l }}</option>@endforeach</select></div>
<div><label>Applies to</label><select name="subject_type" id="st"><option value="role">A role</option><option value="user">A person</option></select></div>
<div id="rk"><label>Role</label><select name="role_key">@foreach($roles as $r)<option>{{ $r }}</option>@endforeach</select></div>
<div id="uk" style="display:none"><label>Person</label><select name="user_key">@foreach($users as $x)<option value="{{ $x->id }}">{{ $x->name }}</option>@endforeach</select></div>
<div><label>Largest amount</label><input name="amount" required style="width:130px"></div><button class="btn primary">Save limit</button></div></form>
<script>(function(){var s=document.getElementById('st');function f(){document.getElementById('rk').style.display=s.value==='role'?'block':'none';document.getElementById('uk').style.display=s.value==='user'?'block':'none';}s.addEventListener('change',f);f();})();</script>
@endif
<div class="card"><table><thead><tr><th>Action</th><th>Applies to</th><th class="r">Largest amount</th><th></th></tr></thead><tbody>
@foreach($limits as $l)<tr><td>{{ $actions[$l->action] ?? $l->action }}</td><td>{{ $l->subject_type === 'role' ? 'Role: '.$l->subject_key : 'Person: '.($names[(int) $l->subject_key] ?? $l->subject_key) }}</td><td class="r">{{ $m($l->max_cents) }}</td><td>@if($mng)<form method="post" action="{{ route('controls.limit.remove', $l) }}">@csrf<button class="btn">Remove</button></form>@endif</td></tr>@endforeach</tbody></table>
@if($limits->isEmpty())<p class="muted">No limits set.</p>@endif</div>

@elseif($tab === 'evidence')
<p class="sub">Supporting files for journals, month-end closes, invoices and alerts. They are kept privately with their SHA-256 fingerprint, checked every time one is opened, and cannot be changed or deleted. Allowed: pdf, png, jpg, csv, xlsx, docx, txt up to 8 MB.</p>
@if($u->allows('accounting.post'))
<form method="post" action="{{ route('controls.upload') }}" enctype="multipart/form-data" class="card">@csrf
<div class="row" style="gap:12px;flex-wrap:wrap;align-items:end">
<div><label>Supports</label><select name="subject_type">@foreach($subjects as $k => $l)<option value="{{ $k }}">{{ $l }}</option>@endforeach</select></div>
<div><label>Number or month</label><input name="subject_key" maxlength="40" style="width:130px" placeholder="JNL-000123 or 2026-10"></div>
<div style="flex:1;min-width:180px"><label>Title</label><input name="title" maxlength="150" required></div>
<div><label>File</label><input type="file" name="file" required></div><button class="btn primary">Attach</button></div></form>
@endif
<form method="get" class="row" style="gap:8px;align-items:end"><input type="hidden" name="tab" value="evidence"><div><label>Filter</label><select name="subject_type"><option value="">All</option>@foreach($subjects as $k => $l)<option value="{{ $k }}" {{ request('subject_type') === $k ? 'selected' : '' }}>{{ $l }}</option>@endforeach</select></div><div><input name="subject_key" value="{{ request('subject_key') }}" placeholder="Number or month"></div><button class="btn">Show</button></form>
<div class="card"><table><thead><tr><th>Attached</th><th>Supports</th><th>Title</th><th>By</th><th>Fingerprint</th><th></th></tr></thead><tbody>
@foreach($files as $f)<tr><td>{{ substr((string) $f->created_at, 0, 10) }}</td><td>{{ $subjects[$f->subject_type] ?? $f->subject_type }} {{ $f->subject_key }}</td><td>{{ $f->title }}<div class="muted">{{ $f->original_name }}, {{ number_format($f->size_bytes / 1024, 1) }} KB</div></td><td>{{ $names[$f->uploaded_by] ?? '' }}</td><td><code>{{ substr($f->sha256, 0, 12) }}</code></td><td><a href="{{ route('controls.download', $f) }}">Open</a></td></tr>@endforeach</tbody></table>
@if($files->isEmpty())<p class="muted">No evidence attached.</p>@endif</div>

@else
<p class="sub">Everything the audit log recorded about one record, oldest first. Pick a kind of record and enter its id (the number in the audit log's Entity column), or follow a History link from an alert.</p>
<form method="get" class="row" style="gap:8px;align-items:end"><input type="hidden" name="tab" value="history"><div><label>Kind</label><select name="type">@foreach($types as $t)<option {{ $type === $t ? 'selected' : '' }}>{{ $t }}</option>@endforeach</select></div><div><label>Id</label><input name="id" value="{{ $id }}" style="width:110px"></div><button class="btn">Show</button></form>
<div class="card"><table><thead><tr><th>When</th><th>Who</th><th>Action</th><th>Before</th><th>After</th><th>Reason</th></tr></thead><tbody>
@foreach($trail as $a)<tr><td>{{ $a->created_at->format('Y-m-d H:i') }}</td><td>{{ $a->actor->name ?? '' }}</td><td>{{ $a->action }}</td><td><code>{{ $a->before_json ? \Illuminate\Support\Str::limit(json_encode($a->before_json), 120) : '' }}</code></td><td><code>{{ $a->after_json ? \Illuminate\Support\Str::limit(json_encode($a->after_json), 120) : '' }}</code></td><td>{{ $a->reason }}</td></tr>@endforeach</tbody></table>
@if($trail->isEmpty())<p class="muted">Nothing recorded for that record.</p>@endif</div>
@endif
@endsection
