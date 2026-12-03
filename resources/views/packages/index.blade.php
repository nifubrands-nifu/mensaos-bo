@extends('layouts.app')
@section('title','Publishing')
@section('content')
<h1>Publishing</h1><p class="sub">The POS never sees a draft. A package is a numbered snapshot: prepared, approved (by a second person when that policy is on), then published. Rolling back publishes an older snapshot as a new version.</p>
@if(auth()->user()->allows('config.edit'))<div class="card"><h2>Prepare a package from the current configuration</h2>
<form method="post" action="{{ route('packages.store') }}">@csrf<div class="row"><div><label>Notes (what changed, why)</label><input type="text" name="notes" maxlength="255"></div><button class="btn primary">Prepare package</button></div></form></div>@endif
<div class="card"><h2>Live on each site</h2><table><tr><th>Site</th><th>Last heard</th><th>Running</th><th>Live is</th><th></th></tr>
@foreach($sites as $s)<tr><td>{{ $s->name }}</td><td>{{ $s->last_seen_at?->diffForHumans() ?? 'never' }}</td><td>{{ $s->active_version ? 'v'.$s->active_version : '—' }}</td><td>{{ $live ? 'v'.$live->version : '—' }}</td>
<td>@php($a = ($acks[$s->id] ?? collect()))@if($a->where('result','failed')->isNotEmpty())<span class="badge bad">Failed: {{ $a->where('result','failed')->first()->error }}</span>@elseif($live && $s->active_version === $live->version)<span class="badge ok">Applied</span>@elseif($live)<span class="badge warn">Waiting for site</span>@endif</td></tr>@endforeach</table></div>
<div class="card"><h2>Versions</h2><table><tr><th>Version</th><th>Status</th><th>Notes</th><th>Prepared</th><th>Approved</th><th>Published</th></tr>
@foreach($packages as $p)<tr><td><a href="{{ route('packages.show', $p) }}">v{{ $p->version }}</a></td><td><span class="badge {{ ['published'=>'ok','approved'=>'warn','draft'=>'','superseded'=>'off'][$p->status] ?? '' }}">{{ $p->status }}</span></td><td>{{ $p->notes }}</td>
<td>{{ $p->created_at->format('Y-m-d H:i') }}</td><td>{{ $p->approved_at?->format('Y-m-d H:i') }}</td><td>{{ $p->published_at?->format('Y-m-d H:i') }}</td></tr>@endforeach</table></div>
@endsection
