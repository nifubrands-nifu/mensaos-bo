@extends('layouts.app')
@section('title',$r->name)
@section('content')
<h1>{{ $r->name }}</h1><p class="sub">{{ $r->status === 'open' ? 'Open' : 'Closed '.$r->closed_at?->format('d M Y') }}. Snapshot taken when the review started.</p>
@include('access._nav')
@if(session('ok'))<div class="flash ok">{{ session('ok') }}</div>@endif
@php($can = auth()->user()->allows('access.manage') && $r->status === 'open')
<div class="card"><table><tr><th>Person</th><th>Main role</th><th>Extra</th><th>Exceptions</th><th>Perms</th><th>Critical</th><th>Sites</th><th>Decision</th></tr>
@foreach($items as $i)@php($s = $i->snapshot ?? [])<tr><td>{{ $i->user->name }}<br><span class="muted">{{ $i->user->email }}</span><br><a href="{{ route('access.user', $i->user) }}">Open access</a></td><td>{{ $s['role'] ?? '' }}</td><td>{{ collect($s['extra'] ?? [])->join(', ') ?: '—' }}</td><td style="font-size:12px">{{ collect($s['overrides'] ?? [])->join(', ') ?: '—' }}</td><td>{{ $s['permissions'] ?? '' }}</td><td style="font-size:12px">{{ collect($s['critical'] ?? [])->join(', ') ?: '—' }}</td><td>{{ !empty($s['all_sites']) ? 'All' : (collect($s['sites'] ?? [])->join(', ') ?: 'none') }}</td>
<td>@if($i->decision !== 'pending')<span class="badge {{ $i->decision === 'keep' ? 'ok' : 'off' }}">{{ $i->decision }}</span> <span class="muted">{{ $i->note }}</span>@elseif($can)<form method="post" action="{{ route('access.review.item', $i) }}" class="row" style="gap:4px">@csrf<input type="text" name="note" placeholder="Note" style="width:120px"><button class="btn sm primary" name="decision" value="keep">Keep</button><button class="btn sm" name="decision" value="revoke" onclick="return confirm('Remove Back Office sign-in for this person?')">Revoke</button></form>@else<span class="muted">undecided</span>@endif</td></tr>@endforeach</table>
@if($can)<form method="post" action="{{ route('access.review.close', $r) }}" class="mt">@csrf<button class="btn primary">Close review</button> <span class="muted">Every person needs a decision first.</span></form>@endif</div>
@endsection
