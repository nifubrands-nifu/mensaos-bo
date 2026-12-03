@extends('layouts.app')
@section('title', 'Integrations')
@section('content')
@php($tone = ['registered' => 'off', 'configured' => '', 'tested' => 'ok', 'enabled' => 'ok', 'disabled' => 'warn', 'uninstalled' => 'off'])
<h1>Integrations</h1>
<p class="sub">Payment, fiscal, accounting, messaging and other adapters. Register → set up → test → switch on. Credentials are stored encrypted and are never shown again.</p>
<div class="card"><table><thead><tr><th>Name</th><th>Kind</th><th>Environment</th><th>Status</th><th>Last test</th></tr></thead><tbody>
@foreach($rows as $i)<tr><td><a href="{{ route('integrations.show', $i) }}">{{ $i->name }}</a> <span class="muted">{{ $i->code }}</span></td><td>{{ $catalog[$i->adapter]['kind'] ?? $i->adapter }}</td>
<td><span class="badge {{ $i->environment === 'production' ? 'warn' : '' }}">{{ $i->environment }}</span></td>
<td><span class="badge {{ $tone[$i->status] ?? '' }}">{{ $i->status }}</span> @if($svc->needsRetest($i))<span class="badge warn">changed since test</span>@endif</td>
<td>@if($i->last_test_at){{ $i->last_test_at->format('Y-m-d H:i') }} · {{ $i->last_test_ok ? 'passed' : 'FAILED' }}@else<span class="muted">never</span>@endif</td></tr>@endforeach</tbody></table>
@if($rows->isEmpty())<p class="muted">Nothing registered yet.</p>@endif</div>
@if($can)<form method="post" action="{{ route('integrations.register') }}" class="card">@csrf<h2>Register an integration</h2>
<div class="row"><div><label>Adapter</label><select name="adapter" required>@foreach($catalog as $k => $c)<option value="{{ $k }}">{{ $c['kind'] }} — {{ $c['name'] }}</option>@endforeach</select></div>
<div><label>Code</label><input type="text" name="code" required maxlength="40" placeholder="card-main" value="{{ old('code') }}"></div>
<div><label>Name</label><input type="text" name="name" required maxlength="80" value="{{ old('name') }}"></div>
<div><label>Environment</label><select name="environment">@foreach($envs as $e)<option value="{{ $e }}">{{ $e }}</option>@endforeach</select></div>
<div><label>Site (optional)</label><select name="site_id"><option value="">All sites</option>@foreach($sites as $s)<option value="{{ $s->id }}">{{ $s->name }}</option>@endforeach</select></div>
<button class="btn primary">Register</button></div></form>@endif
<div class="card"><h2>What each adapter declares</h2><table><thead><tr><th>Adapter</th><th>Capabilities</th><th>Auth</th><th>Offline</th></tr></thead><tbody>
@foreach($catalog as $k => $c)<tr><td>{{ $c['name'] }} <span class="muted">v{{ $c['version'] }}</span></td><td>{{ implode(', ', $c['capabilities']) }}</td><td>{{ str_replace('_', ' ', $c['auth']) }}</td><td>{{ $c['offline'] }}</td></tr>@endforeach</tbody></table></div>
@endsection
