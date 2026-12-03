@extends('layouts.app')
@section('title','Sync status')
@section('content')
@if(session('ok'))<div class="card" style="border-color:#2e7d32">{{ session('ok') }}</div>@endif
<div class="row" style="align-items:center"><div><h1>Sync status</h1><p class="sub">Tills sync on their own every minute. Force sync asks every till of a site to sync right away.</p></div></div>
@forelse($sites as $s)
<div class="card"><div class="row" style="align-items:center"><div><b>{{ $s->name }}</b> <span class="muted">{{ $s->code }}</span>
@if(! $s->is_active)<span class="badge off">Off</span>@elseif($s->isStale())<span class="badge bad">Offline</span>@else<span class="badge ok">Connected</span>@endif
<div class="muted">Last heard {{ $s->last_seen_at?->diffForHumans() ?? 'never' }} · config {{ $s->active_version ? 'v'.$s->active_version : '—' }}@if($live && $s->active_version !== $live->version) (live v{{ $live->version }})@endif @if($s->force_sync_requested_at)· force sync waiting @endif</div></div>
@if(auth()->user()->allows('sites.manage'))<form method="post" action="{{ route('sync.force', $s) }}">@csrf<button class="btn primary">Force sync</button></form>@endif</div>
<table style="margin-top:10px"><tr><th>Terminal</th><th>Last sync in</th><th>Last sync out</th><th>Queued</th><th>Address</th><th>Version</th><th>Last error</th></tr>
@forelse($s->terminals as $t)<tr><td>{{ $t->code }}</td><td>{{ $t->last_pull_at?->diffForHumans() ?? '—' }}</td><td>{{ $t->last_push_at?->diffForHumans() ?? '—' }}</td><td>{{ $t->pending_events ?? 0 }}</td><td>{{ $t->ip ?? '—' }}</td><td>{{ $t->app_version ?? '—' }}</td><td>@if($t->last_error)<span style="color:#b42318">{{ $t->last_error }}</span>@else<span class="muted">none</span>@endif</td></tr>
@empty<tr><td colspan="7" class="muted">No till has connected yet.</td></tr>@endforelse</table></div>
@empty<div class="card muted">No sites yet.</div>@endforelse
@endsection
