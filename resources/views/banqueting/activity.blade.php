@extends('layouts.app')
@section('title', 'Reservation activity')
@section('content')
@include('banqueting._desk_nav')
@php($label = ['create' => 'Reservation created', 'update' => 'Reservation changed', 'confirmed' => 'Reservation confirmed', 'seated' => 'Guest seated', 'completed' => 'Reservation completed', 'cancelled' => 'Reservation cancelled', 'no_show' => 'Marked no-show'])
<div class="toolbar"><div><h1>Activity</h1><p class="sub" style="margin:0">Who changed what in your reservations, and when. Last 30 days.</p></div>
<form method="get"><select name="site_id" onchange="this.form.submit()"><option value="">All sites</option>@foreach($sites as $s)<option value="{{ $s->id }}" {{ $siteId === $s->id ? 'selected' : '' }}>{{ $s->code }} · {{ $s->name }}</option>@endforeach</select></form></div>
@forelse($rows as $e)
<details class="card" style="padding:12px 18px;margin-bottom:10px"><summary style="cursor:pointer;display:flex;justify-content:space-between;gap:12px;list-style:none">
<span><b>{{ $label[substr($e->action, 12)] ?? $e->action }}</b> @if(isset($resMap[$e->entity_id]))<a href="{{ route('bq.reservation', $e->entity_id) }}"><span class="chip mute">{{ $resMap[$e->entity_id] }}</span></a>@endif<br><small class="muted">{{ $e->actor?->name ?? 'Automatic' }} · {{ $e->created_at?->format('j M Y, H:i') }}</small></span>
<small class="muted">{{ count((array) $e->after_json) }} fields ▾</small></summary>
<table class="nodt" style="margin-top:8px"><thead><tr><th>Field</th><th>Before</th><th>After</th></tr></thead><tbody>
@foreach((array) $e->after_json as $k => $v)<tr><td>{{ $k }}</td><td>{{ is_scalar(($e->before_json ?? [])[$k] ?? null) ? ($e->before_json[$k] ?? '—') : json_encode(($e->before_json ?? [])[$k] ?? null) }}</td><td>{{ is_scalar($v) ? $v : json_encode($v) }}</td></tr>@endforeach</tbody></table>@if($e->reason)<p class="muted" style="margin:6px 0 0">Reason: {{ $e->reason }}</p>@endif</details>
@empty<div class="card"><p class="muted" style="margin:0">Nothing has changed in the last 30 days.</p></div>@endforelse
@endsection
