@extends('layouts.app')
@section('title', 'Go-live')
@section('content')
@php($tone = ['pass' => 'ok', 'warn' => 'warn', 'fail' => 'bad'])
@php($groups = collect($s['items'])->groupBy('group'))
<h1>Go-live readiness</h1>
<p class="sub">Approval needs: no failed automated check, every item below signed (by at least two different people), no open P0 defect and every P1 resolved or accepted by someone else. Approval is withdrawn automatically if a new P0 or P1 is reported.</p>
<div class="card" style="border-left:6px solid var(--{{ $s['approval'] ? 'ok' : ($s['ready'] ? 'warn' : 'bad') }})">
@if($s['approval'])<h2 style="margin:0">Approved by {{ $s['approval']['name'] }} on {{ \Illuminate\Support\Carbon::parse($s['approval']['at'])->format('D j M Y H:i') }} (release {{ $s['approval']['release'] }})</h2>
@if($can)<form method="post" action="{{ route('ops.golive.withdraw') }}" class="mt">@csrf<div class="row"><div><label>Withdraw: why</label><input type="text" name="reason" required maxlength="255"></div><button class="btn danger">Withdraw approval</button></div></form>@endif
@elseif($s['ready'])<h2 style="margin:0">Ready for approval</h2>@if($can)<form method="post" action="{{ route('ops.golive.approve') }}" class="mt" onsubmit="return confirm('Approve go-live for this release?')">@csrf<button class="btn primary">Approve go-live</button></form>@endif
@else<h2 style="margin:0">Not ready</h2><ul style="margin:8px 0 0">@foreach($s['blockers'] as $b)<li>{{ $b }}</li>@endforeach</ul>@endif</div>

<div class="card"><h2>Automated checks</h2><table><thead><tr><th>Check</th><th>Result</th><th>Detail</th></tr></thead><tbody>
@foreach($s['automated'] as $c)<tr><td>{{ $c['title'] }}</td><td><span class="badge {{ $tone[$c['status']] }}">{{ strtoupper($c['status']) }}</span></td><td>{{ $c['detail'] }}</td></tr>@endforeach</tbody></table></div>

@foreach($groups as $g => $its)
<div class="card"><h2>{{ ucfirst($g) }}</h2><table><thead><tr><th>Item</th><th>Signed</th></tr></thead><tbody>
@foreach($its as $k => $it)@php($sg = $s['signoffs'][$k] ?? null)<tr><td><b>{{ $it['title'] }}</b><br><span class="muted">{{ $it['hint'] }}</span></td>
<td style="min-width:260px">@if($sg)<span class="badge ok">signed</span> {{ $users[$sg->signed_by] ?? '—' }}, {{ $sg->signed_at->format('Y-m-d') }}<br><span class="muted">{{ $sg->note }}</span>
@if($can && ! $s['approval'])<form method="post" action="{{ route('ops.golive.unsign') }}" class="inline">@csrf<input type="hidden" name="item" value="{{ $k }}"><input type="text" name="reason" placeholder="why remove" required maxlength="255" style="width:150px"><button class="btn sm">Remove</button></form>@endif
@elseif($can && ! $s['approval'])<form method="post" action="{{ route('ops.golive.sign') }}">@csrf<input type="hidden" name="item" value="{{ $k }}"><input type="text" name="note" placeholder="what was checked" required minlength="8" maxlength="255"><button class="btn sm primary" style="margin-top:4px">Sign</button></form>
@else<span class="badge off">not signed</span>@endif</td></tr>@endforeach</tbody></table></div>
@endforeach

<div class="card"><h2>Defect register</h2><p class="muted">P0 blocks go-live and cannot be accepted. A P1 must be fixed or accepted by someone other than its reporter. P2 and P3 are informational.</p>
<table><thead><tr><th>Sev</th><th>Title</th><th>Status</th><th></th></tr></thead><tbody>
@foreach($s['defects'] as $d)<tr><td><span class="badge {{ in_array($d->severity, ['P0','P1']) ? 'bad' : '' }}">{{ $d->severity }}</span></td><td>{{ $d->title }}<br><span class="muted">{{ $d->detail }}</span></td><td>{{ $d->status }}@if($d->resolution)<br><span class="muted">{{ $d->resolution }}</span>@endif</td>
<td>@if($can && $d->status === 'open')<details><summary class="btn sm">Close</summary><form method="post" action="{{ route('ops.golive.close', $d) }}">@csrf<label>How</label><select name="how"><option value="resolved">Fixed</option>@if($d->severity !== 'P0')<option value="accepted">Accepted as is</option>@endif</select><label>What was done / why accepted</label><input type="text" name="resolution" required minlength="8" maxlength="255"><p><button class="btn sm primary">Save</button></p></form></details>@endif</td></tr>@endforeach</tbody></table>
@if($s['defects']->isEmpty())<p class="muted">No defects recorded.</p>@endif
@if($can)<form method="post" action="{{ route('ops.golive.defect') }}" class="mt">@csrf<div class="row"><div><label>Title</label><input type="text" name="title" required maxlength="160"></div><div style="max-width:110px"><label>Severity</label><select name="severity"><option>P0</option><option>P1</option><option selected>P2</option><option>P3</option></select></div><div><label>Detail</label><input type="text" name="detail" maxlength="2000"></div><button class="btn">Record</button></div></form>@endif</div>
@endsection
