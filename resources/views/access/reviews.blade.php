@extends('layouts.app')
@section('title','Access reviews')
@section('content')
<h1>Access reviews</h1><p class="sub">Periodically confirm that everyone who can sign in still needs what they have. A review freezes a snapshot of each person; you keep or revoke each one.</p>
@include('access._nav')
@if(session('ok'))<div class="flash ok">{{ session('ok') }}</div>@endif
@if(auth()->user()->allows('access.manage'))<div class="card"><form method="post" action="{{ route('access.review.start') }}" class="row" style="gap:8px;align-items:end">@csrf<div><label>New review</label><input type="text" name="name" required maxlength="120" placeholder="e.g. Q4 {{ now()->year }} access review"></div><button class="btn primary">Start review</button></form></div>@endif
<div class="card"><table><tr><th>Review</th><th>Started</th><th>People</th><th>Undecided</th><th>Status</th><th></th></tr>@forelse($reviews as $r)<tr><td>{{ $r->name }}</td><td>{{ $r->created_at->format('d M Y') }}</td><td>{{ $r->items_count }}</td><td>{{ $r->pending_count }}</td><td><span class="badge {{ $r->status === 'open' ? '' : 'ok' }}">{{ $r->status }}</span></td><td class="right"><a class="btn sm" href="{{ route('access.review', $r) }}">Open</a></td></tr>@empty<tr><td colspan="6" class="muted">No reviews yet.</td></tr>@endforelse</table></div>
@endsection
