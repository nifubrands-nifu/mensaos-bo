@extends('layouts.app')
@section('title', 'Retention review')
@section('content')
<h1>Retention review</h1>
<p class="sub">Customers with no activity for {{ $months }} months. Decide, under your privacy policy and local law, whether to keep or erase each one. Nothing here is erased automatically. The period is set in config/backoffice.php.</p>
<div class="card"><table><thead><tr><th>Customer</th><th>Created</th><th>Last activity</th><th>Status</th></tr></thead><tbody>@foreach($rows as $c)<tr><td><a href="{{ route('customers.show', $c) }}">{{ $c->display_name }}</a> <span class="muted">{{ $c->number }}</span></td><td>{{ $c->created_at->toDateString() }}</td><td>{{ $c->last_activity_at?->toDateString() ?? '—' }}</td><td>{{ ucfirst($c->status) }}</td></tr>@endforeach</tbody></table>
@if($rows->isEmpty())<p class="muted">Nobody is past the retention period.</p>@endif</div>
@endsection
