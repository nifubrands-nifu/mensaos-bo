@extends('layouts.app')
@section('title', 'SOPs')
@section('content')
<div class="toolbar"><div><h1>Procedures (SOPs)</h1><p class="sub" style="margin:0">Written procedures staff read in the Staff app. Each change is a new version; when you publish one, the people who must read it are told and have to acknowledge it again.</p></div><a class="btn primary" href="{{ route('sops.create') }}">New procedure</a></div>
@if(session('ok'))<p class="ok">{{ session('ok') }}</p>@endif
<div class="card"><table class="nodt"><thead><tr><th>Procedure</th><th>Department</th><th>Version</th><th>Read by</th><th>Review</th><th></th></tr></thead><tbody>
@forelse($sops as $s)@php $st = $stats[$s->id]; $v = $versions[$s->current_version_id] ?? null; @endphp
<tr><td><a href="{{ route('sops.show', $s) }}"><b>{{ $s->title }}</b></a> @unless($s->is_active)<span class="badge off">Off</span>@endunless @if(isset($drafts[$s->id]))<span class="badge">draft v{{ $drafts[$s->id] }}</span>@endif</td>
<td>{{ $depts[$s->department_id] ?? '' }}</td><td>{{ $v ? 'v'.$v->number : 'not published' }}@if($v)<div class="muted">{{ $v->published_at?->format('d M Y') }}</div>@endif</td>
<td>@if(! $v)<span class="muted">—</span>@elseif(! isset($rules[$s->id]))<span class="muted">open to all</span>@else{{ $st['done'] }} of {{ $st['required'] }}@if($st['required'] > $st['done']) <span class="badge off">{{ $st['required'] - $st['done'] }} to go</span>@endif @endif</td>
<td>@if($s->next_review_on)<span class="{{ $s->next_review_on->isPast() ? 'err' : '' }}">{{ $s->next_review_on->format('d M Y') }}</span>@else<span class="muted">—</span>@endif</td>
<td style="white-space:nowrap"><a class="btn small" href="{{ route('sops.edit', $s) }}">Edit</a>
<form method="post" action="{{ route('sops.toggle', $s) }}" class="inline">@csrf<button class="btn small">{{ $s->is_active ? 'Turn off' : 'Turn on' }}</button></form></td></tr>
@empty<tr><td colspan="6" class="muted">No procedures yet. Add the first one, for example Opening and closing, or Chemical handling.</td></tr>@endforelse</tbody></table></div>
@endsection
