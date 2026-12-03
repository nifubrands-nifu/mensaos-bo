@extends('layouts.app')
@section('title', 'Requisitions')
@section('content')
<h1>Requisitions</h1>
<p class="sub">A site asks another site for stock. The supplying site approves, then sends it as a stock transfer that the asking site books when it arrives.</p>
@if(session('ok'))<div class="card ok">{{ session('ok') }}</div>@endif
<form method="get" class="card"><div class="row" style="gap:12px;align-items:end"><div><label>Status</label><select name="status"><option value="">All</option>@foreach($statuses as $k => $v)<option value="{{ $k }}" {{ request('status') === $k ? 'selected' : '' }}>{{ $v }}</option>@endforeach</select></div>
<div><button class="btn">Filter</button> @if($can)<a class="btn primary" href="{{ route('req.new') }}">New requisition</a>@endif</div></div></form>
@include('partials.date-range', ['dr' => $dr, 'action' => route('req.index'), 'keep' => ['status' => request('status')]])
<div class="card"><table><thead><tr><th>Number</th><th>Asking site</th><th>Supplying site</th><th>Needed by</th><th>Status</th><th>Created</th><th></th></tr></thead><tbody>
@foreach($rows as $x)<tr><td><a href="{{ route('req.show', $x) }}">{{ $x->number }}</a></td><td>{{ $siteNames[$x->requesting_site_id] ?? '' }}</td><td>{{ $siteNames[$x->supplying_site_id] ?? '' }}</td><td>{{ $x->needed_by?->toDateString() }}</td>
<td><span class="badge {{ in_array($x->status, ['approved', 'fulfilled']) ? 'ok' : ($x->status === 'submitted' ? 'warn' : 'off') }}">{{ $statuses[$x->status] }}</span></td><td>{{ $x->created_at?->toDateString() }}</td><td style="white-space:nowrap">@if($can && $x->status === 'draft')<a class="btn" href="{{ route('req.show', $x) }}">Edit</a> @endif @include('partials.txn-delete', ['type' => 'requisition', 'm' => $x])</td></tr>@endforeach</tbody></table>
@if($rows->isEmpty())<p class="muted">No requisitions.</p>@endif</div>
@endsection
