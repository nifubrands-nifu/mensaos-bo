@extends('layouts.app')
@section('title', 'Work in progress')
@section('content')
@php $m = fn ($c) => $c === null ? '—' : number_format($c / 100, 2); @endphp
<div class="hr">
<div class="hr-head"><div><h1>Work in progress</h1><p class="sub">Production orders that are open: what has left stock for them, plus labour and overheads recorded so far. This value sits between raw materials and finished goods until each batch completes.</p></div>
<div class="hr-tools"><form method="get"><select name="site" onchange="this.form.submit()"><option value="">All sites</option>@foreach($sites as $s)<option value="{{ $s->id }}" {{ $site === $s->id ? 'selected' : '' }}>{{ $s->name }}</option>@endforeach</select></form></div></div>
@include('production._nav')
<div class="stats"><div class="stat"><small>Open orders</small><b>{{ $w['rows']->count() }}</b></div><div class="stat"><small>Work in progress value</small><b>{{ $m($w['total_cents']) }}</b></div>
<div class="stat"><small>Cooking now</small><b>{{ $w['rows']->where('status', 'in_progress')->count() }}</b></div><div class="stat"><small>Waiting to start</small><b>{{ $w['rows']->whereIn('status', ['planned', 'requisitioned'])->count() }}</b></div></div>
<div class="rows">
<div class="rowcard head" style="grid-template-columns:1fr 2fr 1fr 1fr 1fr auto"><span>Order</span><span>Product</span><span>Planned</span><span>Status</span><span>WIP value</span><span></span></div>
@forelse($w['rows'] as $b)<div class="rowcard" style="grid-template-columns:1fr 2fr 1fr 1fr 1fr auto"><div class="t"><b>{{ $b->number }}</b><small>{{ $b->started_at ? 'started '.$b->started_at->format('d M H:i') : 'not started' }}</small></div><div>{{ $items[$b->stock_item_id] ?? '' }}</div><div>{{ $b->planned_qty + 0 }}</div>
<div><span class="st {{ $b->status === 'in_progress' ? 'warn' : 'info' }}">{{ ucfirst(str_replace('_', ' ', $b->status)) }}</span></div><div><b>{{ $m($b->wip_cents) }}</b></div><div><a class="btn small" href="{{ route('batches.show', $b) }}">Open</a></div></div>
@empty<div class="card muted">Nothing in progress.</div>@endforelse</div></div>
@endsection
