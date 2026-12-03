@extends('layouts.app')
@section('title', $e->display_name)
@section('content')
@php($mg = $u->allows('hr.manage'))
<h1>{{ $e->display_name }} <span class="badge">{{ $e->number }}</span> <span class="badge">{{ $e->status }}</span></h1>
<p class="sub">{{ $titleNames[$e->job_title_id] ?? 'No job title' }}@if($dept) · {{ $dept }}@endif @if($manager) · reports to {{ $manager }}@endif @if($e->status_reason) · {{ $e->status_reason }}@endif</p>
@if($pin)<div class="flash token"><b>New PIN for {{ $e->display_name }} — tell them now, it cannot be shown again:</b> <code style="font-size:20px">{{ $pin }}</code></div>@endif
<div class="row" style="gap:16px;flex-wrap:wrap;align-items:flex-start">
<div class="card" style="flex:1;min-width:300px"><h3 style="margin-top:0">Details</h3>
<table class="nodt"><tr><td>Name</td><td>{{ $e->first_name }} {{ $e->last_name }}</td></tr><tr><td>Email</td><td>{{ $e->email }}</td></tr><tr><td>Phone</td><td>{{ $e->phone }}</td></tr><tr><td>Start date</td><td>{{ $e->start_date?->format('Y-m-d') }}</td></tr><tr><td>End date</td><td>{{ $e->end_date?->format('Y-m-d') }}</td></tr></table>
@if($mg)<p><a class="btn" href="{{ route('hr.edit', $e) }}">Edit details</a></p>@endif</div>
<div class="card" style="flex:1;min-width:300px"><h3 style="margin-top:0">Status</h3>
@if($mg)
@foreach(\App\Services\HrService::MOVES as $act => $mv)@if(in_array($e->status, $mv[0]) && (! $mv[2] || $u->allows('hr.approve')))
<form method="post" action="{{ route('hr.act', [$e, $act]) }}" class="inline" style="display:block;margin-bottom:8px">@csrf
@if(in_array($act, ['suspend','terminate','rehire']))<input type="text" name="reason" placeholder="Reason" maxlength="255" required style="width:200px;display:inline-block">@endif
@if($act === 'terminate')<input type="date" name="end_date" value="{{ now()->toDateString() }}" style="width:150px;display:inline-block">@endif
<button class="btn {{ $act === 'terminate' ? '' : 'primary' }}" @if($act === 'terminate') onclick="return confirm('End employment? POS access is removed and the PIN is cleared.')" @endif>{{ ucfirst($act) }}</button></form>
@endif @endforeach
@else<p class="muted">You can view but not change status.</p>@endif</div></div>
<div class="card"><h3 style="margin-top:0">POS access</h3>
@if($blockers)<p><b>Cannot sign in to the POS:</b> {{ implode('; ', $blockers) }}.</p>@else<p><b>Can sign in</b> at the sites below while assigned.</p>@endif
<p class="muted">Role template: <b>{{ $tplName[$e->pos_role_template_id] ?? 'none' }}</b> · PIN: {{ $e->pin_hash ? 'set '.$e->pin_set_at?->format('Y-m-d') : 'not set' }}</p>
@if($mg && $e->status !== 'left')
<form method="post" action="{{ route('hr.template', $e) }}" class="inline">@csrf<select name="template" style="width:auto"><option value="">None</option>@foreach($templates->where('is_active', true) as $t)<option value="{{ $t->id }}" {{ $e->pos_role_template_id === $t->id ? 'selected' : '' }}>{{ $t->name }} ({{ $t->pos_role }})</option>@endforeach</select> <input type="text" name="reason" placeholder="Reason (optional)" maxlength="255" style="width:180px;display:inline-block"> <button class="btn">Set role</button></form>
<form method="post" action="{{ route('hr.pin', $e) }}" class="inline" style="margin-top:8px" onsubmit="return confirm('Issue a new PIN? The old one stops working at the next POS sync.')">@csrf<button class="btn">{{ $e->pin_hash ? 'Reset PIN' : 'Issue PIN' }}</button></form>
@if($e->pin_hash)<form method="post" action="{{ route('hr.pin.revoke', $e) }}" class="inline" style="margin-top:8px">@csrf<input type="text" name="reason" placeholder="Reason" maxlength="255" required style="width:180px;display:inline-block"> <button class="btn">Revoke PIN</button></form>@endif
@endif</div>
<div class="card"><h3 style="margin-top:0">Where they work</h3>
<table class="nodt"><tr><th>Site</th><th>Title</th><th>From</th><th>To</th><th></th></tr>
@foreach($assignments as $a)<tr><td>{{ $siteNames[$a->site_id] ?? '' }} @if($a->is_primary)<span class="badge">primary</span>@endif</td><td>{{ $titleNames[$a->job_title_id] ?? '' }}</td><td>{{ $a->starts_on?->format('Y-m-d') }}</td><td>{{ $a->ends_on?->format('Y-m-d') }}</td>
<td>@if($mg && ! $a->ends_on && $e->status !== 'left' && $u->canSeeSite($a->site_id))<form method="post" action="{{ route('hr.assign.end', $a) }}" class="inline">@csrf<input type="date" name="ends_on" value="{{ now()->toDateString() }}" style="width:150px;display:inline-block"> <input type="text" name="reason" placeholder="Reason" required maxlength="255" style="width:130px;display:inline-block"> <button class="btn">End</button></form>@endif</td></tr>@endforeach</table>
@if($mg && $e->status !== 'left')
<form method="post" action="{{ route('hr.assign', $e) }}" class="row" style="gap:8px;flex-wrap:wrap;align-items:flex-end;margin-top:10px">@csrf
<div><label>Site</label><select name="site_id">@foreach($sites as $s)<option value="{{ $s->id }}">{{ $s->name }}</option>@endforeach</select></div>
<div><label>Title</label><select name="job_title_id"><option value=""></option>@foreach($titles as $t)<option value="{{ $t->id }}">{{ $t->name }}</option>@endforeach</select></div>
<div><label>From</label><input type="date" name="starts_on" value="{{ now()->toDateString() }}" required></div><div><label>To (optional)</label><input type="date" name="ends_on"></div>
<div><label><input type="checkbox" name="is_primary" value="1" style="width:auto"> Primary</label></div><div><button class="btn">Add assignment</button></div></form>@endif</div>
@if($canDocs)
<div class="card" id="certs"><h3 style="margin-top:0">Health certificates &amp; tests</h3>
@php($lab = ['expired' => ['bad', 'Expired'], 'failed' => ['bad', 'Failed'], 'missing' => ['bad', 'Missing'], 'expiring' => ['warn', 'Expiring soon'], 'pending' => ['info', 'Pending'], 'valid' => ['ok', 'Valid'], 'none' => ['mute', 'Not held']])
<table class="nodt"><thead><tr><th>What</th><th>Status</th><th>Issued</th><th>Expires</th><th>Result</th><th>Issued by</th></tr></thead><tbody>
@foreach($tracked as $c)<tr><td>{{ $c['kind']->name }}@if($c['kind']->is_required) <span class="muted">*</span>@endif</td><td><span class="chip {{ $lab[$c['state']][0] }}">{{ $lab[$c['state']][1] }}</span></td><td>{{ $c['doc']?->issued_on?->format('j M Y') }}</td><td>{{ $c['doc']?->expires_on?->format('j M Y') }}@if($c['days'] !== null) <span class="muted">({{ $c['days'] < 0 ? abs($c['days']).' days ago' : $c['days'].' days left' }})</span>@endif</td><td>{{ $c['doc']?->result }}</td><td>{{ $c['doc']?->issuer }}</td></tr>@endforeach</tbody></table>
<form method="post" action="{{ route('hr.doc.add', $e) }}" enctype="multipart/form-data" class="row" style="gap:8px;flex-wrap:wrap;align-items:flex-end;margin-top:12px">@csrf
<div><label>Add or renew</label><select name="kind_id" required>@foreach($kinds as $k)<option value="{{ $k->id }}">{{ $k->name }}</option>@endforeach</select></div>
<div><label>Title</label><input type="text" name="title" maxlength="120" required placeholder="e.g. Annual medical 2026"></div>
<div><label>Issued</label><input type="date" name="issued_on" required></div><div><label>Expires (blank = usual validity)</label><input type="date" name="expires_on"></div>
<div><label>Result</label><select name="result"><option value="">n/a</option><option value="pass">Pass</option><option value="fail">Fail</option><option value="pending">Pending</option></select></div>
<div><label>Issued by</label><input type="text" name="issuer" maxlength="120" placeholder="Clinic or laboratory"></div>
<div><label>File</label><input type="file" name="file" accept=".pdf,.jpg,.jpeg,.png"></div><div><button class="btn primary">Save</button></div></form></div>
@endif
@if($canDocs)
<div class="card"><h3 style="margin-top:0">Documents</h3>
<table class="nodt"><tr><th>Type</th><th>Title</th><th>Reference</th><th>Expires</th><th>Keep until</th><th></th></tr>
@foreach($docs as $d)<tr><td>{{ \App\Services\HrService::DOC_TYPES[$d->type] ?? $d->type }}</td><td>@if($d->file_path)<a href="{{ route('hr.doc.open', $d) }}">{{ $d->title }}</a>@else{{ $d->title }}@endif</td><td>{{ $d->reference }}</td><td>{{ $d->expires_on?->format('Y-m-d') }} @if($d->expires_on?->isPast())<span class="badge" style="background:#fbe1dd;color:var(--bad)">expired</span>@endif</td><td>{{ $d->retain_until?->format('Y-m-d') }}</td>
<td><form method="post" action="{{ route('hr.doc.remove', $d) }}" class="inline">@csrf<input type="text" name="reason" placeholder="Reason" required maxlength="255" style="width:120px;display:inline-block"> <button class="btn">Remove</button></form></td></tr>@endforeach</table>
@if($docs->isEmpty())<p class="muted">No documents.</p>@endif
<form method="post" action="{{ route('hr.doc.add', $e) }}" enctype="multipart/form-data" class="row" style="gap:8px;flex-wrap:wrap;align-items:flex-end;margin-top:10px">@csrf
<div><label>Type</label><select name="type">@foreach(\App\Services\HrService::DOC_TYPES as $k => $l)<option value="{{ $k }}">{{ $l }}</option>@endforeach</select></div>
<div><label>Title</label><input type="text" name="title" maxlength="120" required></div><div><label>Reference</label><input type="text" name="reference" maxlength="80"></div>
<div><label>Issued</label><input type="date" name="issued_on"></div><div><label>Expires</label><input type="date" name="expires_on"></div><div><label>Keep until</label><input type="date" name="retain_until"></div>
<div><label>File (PDF, JPG, PNG, 5 MB)</label><input type="file" name="file" accept=".pdf,.jpg,.jpeg,.png"></div><div><button class="btn">Add document</button></div></form></div>
@endif
<p><a class="btn" href="{{ route('hr.employees') }}">Back to employees</a></p>
@endsection
