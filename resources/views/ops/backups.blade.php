@extends('layouts.app')
@section('title', 'Backups & recovery')
@section('content')
<h1>Backups &amp; recovery</h1>
<p class="sub">Encrypted copies of the whole database. A backup only counts once it has been <b>restored</b> somewhere: run a restore test regularly.</p>
<div class="card"><div class="row"><div><b>Targets</b><br><span class="muted">Newest good backup at most {{ $cfg['backup_rpo_hours'] }} hours old · kept {{ $cfg['backup_retention_days'] }} days (at least {{ $cfg['backup_keep_min'] }}) · restore test at least every {{ $cfg['restore_drill_days'] }} days · off-site copy: {{ $offsite ? 'on' : 'NOT configured (set BACKUP_OFFSITE_DISK)' }}</span></div>
@if($can)<form method="post" action="{{ route('ops.backups.create') }}" class="inline">@csrf<button class="btn primary">Back up now</button></form>
<form method="post" action="{{ route('ops.backups.prune') }}" class="inline" onsubmit="return confirm('Remove backups past retention? The newest good and newest tested ones are always kept.')">@csrf<button class="btn">Remove old backups</button></form>@endif</div></div>
<div class="card"><table><thead><tr><th>#</th><th>When</th><th>Status</th><th class="n">Size</th><th>Off-site</th><th>Tested</th><th></th></tr></thead><tbody>
@foreach($rows as $b)<tr><td>{{ $b->id }}</td><td>{{ $b->created_at->format('Y-m-d H:i') }}</td>
<td><span class="badge {{ $b->pruned_at ? 'off' : ($b->status === 'ok' ? 'ok' : 'bad') }}">{{ $b->pruned_at ? 'removed' : $b->status }}</span> <span class="muted">{{ $b->message }}</span></td>
<td class="n">{{ $b->bytes ? number_format($b->bytes / 1048576, 2).' MB' : '—' }}</td><td>{{ $b->offsite_ok === null ? '—' : ($b->offsite_ok ? 'yes' : 'NO') }}</td>
<td>@if($b->verified_at)<span class="badge {{ $b->verified_ok ? 'ok' : 'bad' }}">{{ $b->verified_how }} {{ $b->verified_ok ? 'passed' : 'FAILED' }}</span><br><span class="muted">{{ $b->verified_at->format('Y-m-d') }} · {{ $b->verified_message }}</span>@else<span class="muted">never</span>@endif</td>
<td>@if($can && $b->status === 'ok' && ! $b->pruned_at)<form method="post" action="{{ route('ops.backups.verify', $b) }}" class="inline">@csrf<button class="btn sm">Check file</button></form>
<form method="post" action="{{ route('ops.backups.drill', $b) }}" class="inline" onsubmit="return confirm('Restore this backup into a scratch database to prove it works? Live data is not touched. This can take a while.')">@csrf<button class="btn sm">Restore test</button></form>@endif</td></tr>@endforeach</tbody></table>
@if($rows->isEmpty())<p class="muted">No backups yet. Press “Back up now”; the nightly schedule needs <code>php artisan schedule:work</code> or a cron line for <code>schedule:run</code>.</p>@endif</div>
<div class="card"><h2>Recovery in short</h2><ol><li>Keep <code>APP_KEY</code> safe and apart from the backups. Without it a backup cannot be read.</li><li>Install the same release, set <code>.env</code>, run <code>php artisan migrate</code> on an empty database.</li><li>Load the newest tested backup (see docs/RUNBOOKS.md), then check the Service health page and sales totals.</li><li>Tills keep their own journal and re-send what the Back Office is missing; configuration is downloaded again from Publishing.</li></ol></div>
@endsection
