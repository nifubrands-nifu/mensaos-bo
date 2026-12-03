@extends('layouts.app')
@section('title', 'Periods')
@section('content')
<h1>Accounting periods</h1>
<p class="sub">Closing a month stops anyone posting into it. Only a month that has ended can be closed, and only the latest closed month can be reopened (with a reason). Late documents for a closed month post into the current month.</p>
@if($errors->has('form'))<div class="card err">{{ $errors->first('form') }}</div>@endif
<div class="card"><table><thead><tr><th>Month</th><th>Status</th><th>Changed</th><th>Reason</th><th></th></tr></thead><tbody>
@foreach($months as $p)@php($c = $closed[$p] ?? null)<tr><td>{{ $p }}</td><td>{{ $c && $c->status === 'closed' ? 'Closed' : 'Open' }}</td><td>{{ $c?->changed_at?->format('Y-m-d H:i') }}</td><td>{{ $c?->reason }}</td><td>
@if(auth()->user()->allows('accounting.close'))
@if($c && $c->status === 'closed')@if($p === $latest)<form method="post" action="{{ route('accounting.periods.reopen') }}" style="display:flex;gap:6px">@csrf<input type="hidden" name="period" value="{{ $p }}"><input type="text" name="reason" placeholder="Reason" required><button class="btn">Reopen</button></form>@endif
@else<form method="post" action="{{ route('accounting.periods.close') }}" style="display:flex;gap:6px">@csrf<input type="hidden" name="period" value="{{ $p }}"><input type="text" name="reason" placeholder="Note (optional)"><button class="btn">Close</button></form>@endif
@endif</td></tr>@endforeach</tbody></table></div>
@endsection
