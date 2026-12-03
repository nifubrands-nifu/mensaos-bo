@extends('layouts.app')
@section('title', $i->name)
@section('content')
@php($live = $i->status === 'enabled')
@php($gone = $i->status === 'uninstalled')
<p><a href="{{ route('integrations.index') }}">← Integrations</a></p>
<h1>{{ $i->name }} <span class="badge {{ $live ? 'ok' : 'off' }}">{{ $i->status }}</span> <span class="badge {{ $i->environment === 'production' ? 'warn' : '' }}">{{ $i->environment }}</span></h1>
<p class="sub">{{ $cat['kind'] }} · {{ $cat['name'] }} v{{ $cat['version'] }} · auth: {{ str_replace('_', ' ', $cat['auth']) }} · {{ $cat['offline'] }}</p>
@if($svc->needsRetest($i))<div class="flash warn">Settings or credentials changed since the last successful test. Test it again.</div>@endif
<div class="card"><h2>What it can do</h2><p>@foreach($cat['operations'] as $op => $idem)<span class="badge">{{ $op }}{{ $idem ? '' : ' · never retried blindly' }}</span> @endforeach</p></div>

<div class="card"><h2>Lifecycle</h2>
<p>Last test: @if($i->last_test_at){{ $i->last_test_at->format('Y-m-d H:i') }} — <b>{{ $i->last_test_ok ? 'passed' : 'failed' }}</b>: {{ $i->last_test_message }}@else never @endif</p>
<div class="row" style="align-items:start">
@if($can && ! $gone)<form method="post" action="{{ route('integrations.test', $i) }}" class="inline">@csrf<button class="btn">Test connection</button></form>@endif
@if($canEnable && ! $live && ! $gone)<form method="post" action="{{ route('integrations.enable', $i) }}" class="inline">@csrf<button class="btn primary">Switch on</button></form>@endif
</div>
@if($can && $live)<form method="post" action="{{ route('integrations.disable', $i) }}" class="mt">@csrf<div class="row"><div><label>Why switch it off</label><input type="text" name="reason" required maxlength="255"></div><button class="btn danger">Switch off</button></div></form>@endif
@if($can && ! $live && ! $gone)<form method="post" action="{{ route('integrations.environment', $i) }}" class="mt">@csrf<div class="row"><div><label>Environment</label><select name="environment">@foreach($envs as $e)<option value="{{ $e }}" {{ $e === $i->environment ? 'selected' : '' }}>{{ $e }}</option>@endforeach</select></div><div><label>Why</label><input type="text" name="reason" required maxlength="255"></div><button class="btn">Change</button></div>
<p class="muted">Sandbox and production calls are kept apart in the log. Changing the environment means testing again.</p></form>
<form method="post" action="{{ route('integrations.uninstall', $i) }}" class="mt" onsubmit="return confirm('Uninstall? The stored credentials are erased. The history stays.')">@csrf<div class="row"><div><label>Uninstall: why</label><input type="text" name="reason" required maxlength="255"></div><button class="btn danger">Uninstall</button></div></form>@endif</div>

@if(! $gone)
<form method="post" action="{{ route('integrations.configure', $i) }}" class="card">@csrf<h2>Settings</h2>
@if($live)<p class="muted">Switch it off to change settings. Credentials can be rotated while it runs.</p>@endif
<div class="row">@foreach($cat['settings'] as $k => $label)<div><label>{{ $label }}</label><input type="text" name="settings[{{ $k }}]" value="{{ $i->settings[$k] ?? '' }}" maxlength="200" {{ $live || ! $can ? 'disabled' : '' }}></div>@endforeach
<div><label>Timeout (seconds)</label><input type="number" name="timeout_seconds" min="1" max="60" value="{{ $i->timeout_seconds }}" {{ $live || ! $can ? 'disabled' : '' }}></div>
<div><label>Retries</label><input type="number" name="max_retries" min="0" max="6" value="{{ $i->max_retries }}" {{ $live || ! $can ? 'disabled' : '' }}></div></div>
@if($can && ! $live)<p><button class="btn primary">Save settings</button></p>@endif</form>

<div class="card"><h2>Credentials</h2><p class="muted">Write-only. Entering a new value adds a version and retires the old one; calls already made keep pointing at the version they used.</p>
<table><thead><tr><th>Credential</th><th>Version</th><th>Ends in</th><th>State</th><th>Set</th></tr></thead><tbody>
@foreach($secrets as $s)<tr><td>{{ $cat['secrets'][$s->name] ?? $s->name }}</td><td>v{{ $s->version }}</td><td>…{{ $s->hint }}</td><td>{{ $s->ciphertext === null ? 'erased' : ($s->active ? 'in use' : 'retired') }}</td><td>{{ $s->created_at->format('Y-m-d H:i') }}</td></tr>@endforeach</tbody></table>
@if($secrets->isEmpty())<p class="muted">None entered yet.</p>@endif
@if($canSecrets)<form method="post" action="{{ route('integrations.secret', $i) }}" class="mt" autocomplete="off">@csrf<div class="row"><div><label>Credential</label><select name="name">@foreach($cat['secrets'] as $k => $label)<option value="{{ $k }}">{{ $label }}</option>@endforeach</select></div>
<div><label>New value</label><input type="password" name="value" required maxlength="500" autocomplete="new-password"></div><button class="btn primary">Save credential</button></div></form>@endif</div>
@endif

<div class="card"><h2>Call log</h2><p class="muted">Each line carries a correlation id. Failed calls that are safe to repeat can be retried; calls whose result is unknown must be checked with the provider and reconciled.</p>
<table><thead><tr><th>When</th><th>Action</th><th>Status</th><th>Env</th><th>Reference</th><th class="n">Tries</th><th>Correlation</th><th>Message</th><th></th></tr></thead><tbody>
@foreach($events as $e)<tr><td>{{ $e->created_at->format('m-d H:i:s') }}</td><td>{{ $e->action }}</td><td><span class="badge {{ ['ok' => 'ok', 'reconciled' => 'ok', 'failed' => 'bad', 'unknown' => 'warn', 'pending' => ''][$e->status] ?? '' }}">{{ $e->status }}</span></td><td>{{ $e->environment }}</td><td>{{ $e->external_ref }}</td><td class="n">{{ $e->attempts }}</td>
<td><a href="{{ route('ops.diagnostics', ['correlation' => $e->correlation_id]) }}">{{ $e->correlation_id }}</a></td><td>{{ $e->message }}@if($e->next_attempt_at && $e->retryable)<br><span class="muted">next try after {{ $e->next_attempt_at->format('H:i:s') }}</span>@endif</td>
<td>@if($can && $e->status === 'failed' && $e->retryable)<form method="post" action="{{ route('integrations.retry', $e) }}" class="inline">@csrf<button class="btn sm">Retry</button></form>@endif
@if($can && in_array($e->status, ['unknown', 'failed', 'pending']) && $e->action !== 'test')<details><summary class="btn sm">Reconcile</summary><form method="post" action="{{ route('integrations.reconcile', $e) }}">@csrf
<label>Did the provider process it?</label><select name="outcome"><option value="ok">Yes, processed</option><option value="failed">No, not processed</option></select>
<label>Provider reference</label><input type="text" name="ref" maxlength="100"><label>Note</label><input type="text" name="reason" required maxlength="255"><p><button class="btn sm primary">Save</button></p></form></details>@endif</td></tr>@endforeach</tbody></table>
@if($events->isEmpty())<p class="muted">No calls yet.</p>@endif</div>
@endsection
