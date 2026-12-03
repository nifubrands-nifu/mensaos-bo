@extends('layouts.app')
@section('title', 'Certificates & tests')
@section('content')
@php($lab = ['expired' => ['bad', 'Expired'], 'failed' => ['bad', 'Failed'], 'missing' => ['bad', 'Missing'], 'expiring' => ['warn', 'Expiring'], 'pending' => ['info', 'Pending'], 'valid' => ['ok', 'Valid'], 'none' => ['mute', '—']])
<div class="toolbar"><div><h1>Certificates &amp; tests</h1><p class="sub" style="margin:0">Health certificates and staff tests, from the date of issue to the date of expiry. Warnings go out 30, 14 and 7 days before, and when a record expires.</p></div></div>
<div class="kpis">
@foreach([['expired', 'Expired', 'bad', '!'], ['missing', 'Missing', 'bad', '?'], ['expiring', 'Expiring soon', 'warn', '◔'], ['valid', 'All valid', 'ok', '✓']] as [$k, $t, $c, $i])
<a class="kpi {{ $c }}" href="{{ route('hr.compliance', ['state' => $k] + request()->only('q', 'site')) }}"><div><small>{{ $t }}</small><b>{{ $counts[$k] ?? 0 }}</b></div><i>{{ $i }}</i></a>@endforeach</div>
<form method="get" class="card toolbar" style="padding:14px 18px">
<input type="search" name="q" value="{{ $f['q'] ?? '' }}" placeholder="Search by name or number" style="min-width:220px">
<select name="site"><option value="">All sites</option>@foreach($sites as $s)<option value="{{ $s->id }}" {{ (string) ($f['site'] ?? '') === (string) $s->id ? 'selected' : '' }}>{{ $s->name }}</option>@endforeach</select>
<select name="state"><option value="">Everyone</option><option value="attention" {{ ($f['state'] ?? '') === 'attention' ? 'selected' : '' }}>Needs attention</option>@foreach(['expired','failed','missing','expiring','pending','valid'] as $k)<option value="{{ $k }}" {{ ($f['state'] ?? '') === $k ? 'selected' : '' }}>{{ $lab[$k][1] }}</option>@endforeach</select>
<button class="btn">Filter</button></form>
<div class="card" style="overflow-x:auto"><table class="nodt matrix"><thead><tr><th>Employee</th>@foreach($kinds as $k)<th>{{ $k->name }}@if($k->is_required) <span class="muted">*</span>@endif</th>@endforeach<th>Overall</th></tr></thead><tbody>
@foreach($rows as $row)@php($e = $row['employee'])<tr><td><a href="{{ route('hr.show', $e) }}#certs">{{ $e->display_name }}</a><span class="when">{{ $e->number }}</span></td>
@foreach($kinds as $k)@php($c = $row['cells'][$k->id])<td class="cell">@if($c['state'] === 'none')<span class="muted">—</span>@else<span class="chip {{ $lab[$c['state']][0] }}">{{ $lab[$c['state']][1] }}</span>@if($c['doc']?->expires_on)<span class="when">{{ $c['doc']->issued_on?->format('j M Y') ?? '?' }} → {{ $c['doc']->expires_on->format('j M Y') }}@if($c['days'] !== null) · {{ $c['days'] < 0 ? abs($c['days']).' d ago' : $c['days'].' d left' }}@endif</span>@endif @endif</td>@endforeach
<td><span class="chip {{ $lab[$row['state']][0] }}">{{ $lab[$row['state']][1] }}</span></td></tr>@endforeach</tbody></table>
@if(! count($rows))<p class="muted">No one matches.</p>@endif
<p class="muted" style="margin-bottom:0">* required for everyone. Add or renew a record on the person's page; the newest record for each kind is the one that counts, so a renewal stops the warnings for the old one.</p></div>
<div class="row" style="gap:16px;flex-wrap:wrap;align-items:flex-start">
<div class="card" style="flex:2;min-width:320px"><h3 style="margin-top:0">What is tracked</h3>
<table class="nodt"><thead><tr><th>Name</th><th>Type</th><th class="n">Valid for (days)</th><th class="n">Warn (days)</th><th>Required</th><th></th></tr></thead><tbody>
@foreach($allKinds as $k)<tr><td>{{ $k->name }} @unless($k->is_active)<span class="muted">(off)</span>@endunless</td><td>{{ \App\Services\HrService::DOC_TYPES[$k->doc_type] ?? $k->doc_type }}</td><td class="n">{{ $k->validity_days ?? '—' }}</td><td class="n">{{ $svc->warnDays($k) }}</td><td>{{ $k->is_required ? 'yes' : 'no' }}</td>
<td>@if($u->allows('hr.approve'))<form method="post" action="{{ route('hr.compliance.kind') }}" class="inline">@csrf<input type="hidden" name="id" value="{{ $k->id }}"><input type="hidden" name="name" value="{{ $k->name }}"><input type="hidden" name="doc_type" value="{{ $k->doc_type }}"><input type="hidden" name="validity_days" value="{{ $k->validity_days }}"><input type="hidden" name="warn_days" value="{{ $k->warn_days }}"><input type="hidden" name="is_required" value="{{ $k->is_required ? 1 : 0 }}"><input type="hidden" name="is_active" value="{{ $k->is_active ? 0 : 1 }}"><button class="btn">{{ $k->is_active ? 'Turn off' : 'Turn on' }}</button></form>@endif</td></tr>@endforeach</tbody></table>
@if($u->allows('hr.approve'))
<form method="post" action="{{ route('hr.compliance.kind') }}" class="row" style="gap:8px;flex-wrap:wrap;align-items:flex-end;margin-top:10px">@csrf
<div><label>Code</label><input type="text" name="code" maxlength="30" required style="width:120px" placeholder="typhoid_test"></div><div><label>Name</label><input type="text" name="name" maxlength="80" required></div>
<div><label>Type</label><select name="doc_type">@foreach(['health_cert', 'test', 'certificate', 'medical'] as $t)<option value="{{ $t }}">{{ \App\Services\HrService::DOC_TYPES[$t] }}</option>@endforeach</select></div>
<div><label>Valid for (days)</label><input type="number" name="validity_days" min="1" style="width:100px"></div><div><label>Warn (days)</label><input type="number" name="warn_days" min="1" style="width:90px" placeholder="30"></div>
<div><label><input type="checkbox" name="is_required" value="1" style="width:auto"> Required</label></div><div><button class="btn primary">Add</button></div></form>
<p class="muted">The validity periods above are starting points. Set them to what your local public-health rules require.</p>@endif</div>
<div class="card" style="flex:1;min-width:260px"><h3 style="margin-top:0">Latest notices</h3>
@forelse($recent as $n)<div style="margin-bottom:8px"><span class="chip {{ in_array($n->kind, ['expired', 'rota-block'], true) ? 'bad' : 'warn' }}">{{ $n->kind === 'expired' ? 'Expired' : ($n->kind === 'rota-block' ? 'Rota at risk' : substr($n->kind, 1).' days') }}</span> {{ $names[$n->employee_id] ?? '' }}<br><small class="muted">{{ $n->channel === 'email' ? 'Email to '.$n->recipient : 'In the app' }} · {{ $n->sent_at?->format('j M H:i') }}</small></div>@empty<p class="muted">Nothing has been sent yet.</p>@endforelse</div></div>
<div class="card"><h3 style="margin-top:0">Rota rules</h3>
<p class="sub">Choose which certificates stop someone being put on the rota once they lapse, which job titles must hold them, and how many days of grace a person gets after expiry. In the grace period the rota still allows the shift but warns; after it the shift is blocked. A person with no record of a required certificate is blocked straight away. The date that counts is the day worked.</p>
<table class="nodt"><thead><tr><th>Certificate</th><th>Blocks the rota</th><th class="n">Grace (days)</th><th>Job titles that must hold it</th><th></th></tr></thead><tbody>
@foreach($allKinds->where('is_active', true) as $k)@php($sel = $k->jobTitleIds())
<tr><td>{{ $k->name }}@if($k->is_required) <span class="muted">(everyone)</span>@endif</td>
<td><label class="check"><input type="checkbox" form="rf{{ $k->id }}" name="blocks_rota" value="1" {{ $k->blocks_rota ? 'checked' : '' }} {{ $u->allows('hr.approve') ? '' : 'disabled' }}> Yes</label></td>
<td class="n"><input type="number" form="rf{{ $k->id }}" name="grace_days" min="0" max="365" value="{{ $k->grace_days }}" style="width:80px" {{ $u->allows('hr.approve') ? '' : 'disabled' }}></td>
<td><select form="rf{{ $k->id }}" name="job_title_ids[]" multiple size="3" style="min-width:200px" {{ $u->allows('hr.approve') ? '' : 'disabled' }}>@foreach($jobTitles as $j)<option value="{{ $j->id }}" {{ in_array($j->id, $sel, true) ? 'selected' : '' }}>{{ $j->name }}</option>@endforeach</select></td>
<td>@if($u->allows('hr.approve'))<button class="btn small" form="rf{{ $k->id }}">Save</button>@endif</td></tr>@endforeach</tbody></table>
@foreach($allKinds->where('is_active', true) as $k)<form id="rf{{ $k->id }}" method="post" action="{{ route('hr.compliance.rota', $k) }}">@csrf</form>@endforeach</div>
@endsection