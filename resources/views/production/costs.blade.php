@extends('layouts.app')
@section('title', 'Batch costs')
@section('content')
@php $m = fn ($c) => $c === null ? '—' : number_format($c / 100, 2); $tot = collect($rows)->sum(fn ($r) => (float) $r['batch']->total_cents); $var = collect($rows)->sum(fn ($r) => (float) ($r['variance_cents'] ?? 0)); $poor = collect($rows)->where('poor_yield', true)->count(); @endphp
<div class="hr">
<div class="hr-head"><div><h1>Batch costs</h1><p class="sub">The actual cost of every completed batch: materials, labour and overheads over the good units, against what the recipe says it should cost, with yield.</p></div>
<div class="hr-tools"><form method="get"><input type="date" name="from" value="{{ $from }}"><input type="date" name="to" value="{{ $to }}"><select name="site"><option value="">All sites</option>@foreach($sites as $s)<option value="{{ $s->id }}" {{ $site === $s->id ? 'selected' : '' }}>{{ $s->name }}</option>@endforeach</select><button class="btn">Show</button></form></div></div>
@include('production._nav')
<div class="stats"><div class="stat"><small>Batches</small><b>{{ count($rows) }}</b></div><div class="stat"><small>Total actual cost</small><b>{{ $m($tot) }}</b></div>
<div class="stat {{ $var > 0 ? 'bad' : '' }}"><small>Against standard</small><b>{{ ($var > 0 ? '+' : '').$m($var) }}</b><em>{{ $var > 0 ? 'over' : 'under' }} what the recipe says</em></div><div class="stat {{ $poor ? 'warn' : '' }}"><small>Poor yield</small><b>{{ $poor }}</b><em>below the tolerance</em></div></div>
<div class="rows">
<div class="rowcard head" style="grid-template-columns:1fr 1.6fr .8fr .8fr .8fr .8fr .9fr .9fr auto"><span>Batch</span><span>Product</span><span>Made</span><span>Yield</span><span>Materials</span><span>Labour + overhead</span><span>Unit cost</span><span>Vs standard</span><span></span></div>
@forelse($rows as $r)@php $b = $r['batch']; @endphp
<div class="rowcard {{ $r['poor_yield'] ? 'warn' : '' }}" style="grid-template-columns:1fr 1.6fr .8fr .8fr .8fr .8fr .9fr .9fr auto"><div class="t"><b>{{ $b->number }}</b><small>{{ $b->completed_at->format('d M Y') }}</small></div><div>{{ $r['item'] }}</div><div>{{ $b->actual_qty + 0 }}</div>
<div>@if($r['yield_pct'] !== null)<span class="st {{ $r['poor_yield'] ? 'warn' : 'ok' }}">{{ $r['yield_pct'] }}%</span>@endif</div><div>{{ $m($b->material_cents) }}</div><div>{{ $m($b->labour_cents + $b->overhead_cents) }}</div><div><b>{{ $m($r['unit_cost']) }}</b></div>
<div>@if($r['variance_pct'] !== null)<span class="st {{ $r['variance_pct'] > 0 ? 'bad' : 'ok' }}">{{ $r['variance_pct'] > 0 ? '+' : '' }}{{ $r['variance_pct'] }}%</span>@endif</div><div><a class="btn small" href="{{ route('batches.show', $b) }}">Open</a></div></div>
@empty<div class="card muted">No completed batches in this period.</div>@endforelse</div></div>
@endsection
