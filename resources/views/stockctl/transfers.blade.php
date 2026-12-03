@extends('layouts.app')
@section('title', 'Transfers')
@section('content')
<h1>Stock transfers</h1>
<p class="sub">Move stock from one site to another. It leaves the sender when sent and is added at the receiver only when they confirm what arrived.</p>
@if($can)<p><a class="btn primary" href="{{ route('stockctl.transfer.new') }}">New transfer</a></p>@endif
@include('partials.date-range', ['dr' => $dr, 'action' => route('stockctl.transfers')])
<div class="card"><table><thead><tr><th>Number</th><th>From</th><th>To</th><th>Status</th><th>Created</th><th class="n">Lines</th><th></th></tr></thead><tbody>
@foreach($rows as $t)<tr><td><a href="{{ route('stockctl.transfer', $t) }}">{{ $t->number }}</a></td><td>{{ $siteNames[$t->from_site_id] ?? '' }}</td><td>{{ $siteNames[$t->to_site_id] ?? '' }}</td><td>{{ ucfirst($t->status) }}</td><td class="n">{{ $t->created_at?->toDateString() }}</td><td class="n">{{ $t->lines()->count() }}</td><td style="white-space:nowrap">@if($can && $t->status === 'draft')<a class="btn" href="{{ route('stockctl.transfer.edit', $t) }}">Edit</a> @endif @include('partials.txn-delete', ['type' => 'stock_transfer', 'm' => $t])</td></tr>@endforeach</tbody></table>
@if($rows->isEmpty())<p class="muted">No transfers yet.</p>@endif</div>
@endsection
