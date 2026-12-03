@extends('layouts.app')
@section('title', 'Journal')
@section('content')
@php($m = fn($c) => number_format($c/100, 2))
<h1>Journal</h1>
<p class="sub">Every posting in the general ledger. Entries are never edited: a mistake is reversed by another entry.</p>
@if($errors->has('form'))<div class="card err">{{ $errors->first('form') }}</div>@endif
@if($pending)<div class="card">{{ $pending }} manual journal(s) waiting for approval. <a href="{{ route('accounting.index', ['status' => 'pending']) }}">Show them</a></div>@endif
@if(auth()->user()->allows('accounting.post'))
<form method="post" action="{{ route('accounting.sync') }}" class="card">@csrf
<h3 style="margin-top:0">Post business documents to the ledger</h3>
<p class="muted">Waiting: {{ $backlog['stock'] }} stock movements, {{ $backlog['bank'] }} cash and bank entries, {{ $backlog['corrections'] }} cost corrections, {{ $backlog['invoices'] }} approved invoices. Payroll runs and sales are checked every time. Running it twice never posts anything twice.</p>
<div class="row" style="gap:12px;flex-wrap:wrap;align-items:end">
<div><label>Post sales from</label><input type="date" name="sales_from" value="{{ now()->subDays(62)->toDateString() }}"></div>
<div><label>Up to</label><input type="date" name="to" value="{{ now()->toDateString() }}"></div>
<div><button class="btn primary">Post now</button> <a class="btn" href="{{ route('accounting.new') }}">New journal</a></div></div></form>
@endif
<form method="get" class="card"><div class="row" style="gap:12px;flex-wrap:wrap;align-items:end">
<div><label>Search</label><input type="text" name="q" value="{{ request('q') }}" placeholder="Number or description"></div>
<div><label>Status</label><select name="status"><option value="">All</option>@foreach(['draft', 'pending', 'approved', 'posted', 'rejected'] as $s)<option value="{{ $s }}" {{ request('status') === $s ? 'selected' : '' }}>{{ \App\Models\JournalEntry::STATES[$s] }}</option>@endforeach</select></div>
<div><label>Source</label><select name="source"><option value="">All</option>@foreach($sources as $k => $v)<option value="{{ $k }}" {{ request('source') === $k ? 'selected' : '' }}>{{ $v }}</option>@endforeach</select></div>
<div><label>From</label><input type="date" name="from" value="{{ request('from') }}"></div>
<div><label>To</label><input type="date" name="to" value="{{ request('to') }}"></div>
<div><button class="btn">Filter</button></div></div></form>
<div class="card"><table><thead><tr><th>Entry</th><th>Date</th><th>Description</th><th>Source</th><th>Status</th></tr></thead><tbody>
@foreach($entries as $e)<tr><td><a href="{{ route('accounting.show', $e) }}">{{ $e->number }}</a></td><td>{{ $e->entry_date->format('Y-m-d') }}</td><td>{{ $e->description }}</td><td>{{ $e->source_type ? ($sources[$e->source_type] ?? $e->source_type) : 'Manual' }}</td><td>{{ $e->stateLabel() }}@if($e->reverses_id) <span class="muted">(reversal)</span>@endif</td></tr>@endforeach</tbody></table>
@if($entries->isEmpty())<p class="muted">No entries match. Use “Post now” above to bring in what the business has done so far.</p>@endif
{{ $entries->links() }}
<p class="muted mt">Debits in the entries listed: {{ $m($total) }}</p></div>
@endsection
