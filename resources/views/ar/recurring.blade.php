@extends('layouts.app')
@section('title', 'Recurring invoices')
@section('content')
@php($can = auth()->user()->allows('accounts.manage'))
<h1>Recurring invoices</h1>
<p class="sub">A schedule issues the same invoice each month, quarter or year. Running it creates every invoice that has come due, once; an invoice that would take the account past its limit waits for credit approval. Run it from here, or from the scheduler (<code>php artisan ar:run</code>).</p>
@if(session('ok'))<p class="ok">{{ session('ok') }}</p>@endif
@if($errors->any())<div class="card err">{{ $errors->first() }}</div>@endif
@if($can)
<form method="post" action="{{ route('ar.recurring.save') }}" class="card">@csrf
<div class="row" style="gap:12px;flex-wrap:wrap;align-items:end">
<div style="min-width:240px"><label>Account</label><select name="account" required><option value=""></option>@foreach($names as $id => $n)<option value="{{ $id }}">{{ $n }}</option>@endforeach</select></div>
<div style="flex:1;min-width:180px"><label>Title</label><input name="title" maxlength="120" required></div>
<div><label>Every</label><select name="frequency"><option value="monthly">Month</option><option value="quarterly">Quarter</option><option value="yearly">Year</option></select></div>
<div><label>First invoice</label><input type="date" name="next_date" value="{{ now()->toDateString() }}" required></div>
<div><label>Ends (optional)</label><input type="date" name="end_date"></div></div>
<div class="mt">@include('ar._lines', ['revenue' => $revenue, 'idp' => 'rc'])</div>
<button class="btn primary">Save schedule</button></form>
<form method="post" action="{{ route('ar.recurring.run') }}">@csrf<button class="btn">Run what is due now</button></form>
@endif
<div class="card"><table><thead><tr><th>Title</th><th>Account</th><th>Every</th><th>Next</th><th>Ends</th><th>Status</th><th></th></tr></thead><tbody>
@foreach($rows as $r)<tr><td>{{ $r->title }}</td><td>{{ $names[$r->corporate_account_id] ?? '' }}</td><td>{{ $r->frequency }}</td><td>{{ $r->next_date->format('Y-m-d') }}</td><td>{{ $r->end_date?->format('Y-m-d') }}</td><td>{{ ucfirst($r->status) }}</td>
<td>@if($can && $r->status !== 'ended')<form method="post" action="{{ route('ar.recurring.status', $r) }}" style="display:flex;gap:4px">@csrf<select name="status"><option value="active" {{ $r->status === 'active' ? 'selected' : '' }}>Active</option><option value="paused" {{ $r->status === 'paused' ? 'selected' : '' }}>Paused</option><option value="ended">Ended</option></select><button class="btn">Save</button></form>@endif</td></tr>@endforeach</tbody></table>
@if($rows->isEmpty())<p class="muted">No schedules.</p>@endif</div>
@endsection
