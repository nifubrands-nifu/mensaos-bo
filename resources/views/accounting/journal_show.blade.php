@extends('layouts.app')
@section('title', $e->number)
@section('content')
@php($m = fn($c) => $c ? number_format($c/100, 2) : '')
<h1>{{ $e->number }} <span class="muted" style="font-size:.6em">{{ $e->stateLabel() }}</span></h1>
<p class="no-print" style="margin:0 0 8px">@include('documents._print', ['type' => 'journal_voucher', 'id' => $e->id])</p>
<p class="sub">{{ $e->entry_date->format('Y-m-d') }} · {{ $e->description }}</p>
@if($errors->has('form'))<div class="card err">{{ $errors->first('form') }}</div>@endif
<div class="card"><table><thead><tr><th>Account</th><th>Site</th><th>Memo</th><th>Dimensions</th><th class="n">Debit</th><th class="n">Credit</th></tr></thead><tbody>
@foreach($e->lines as $l)<tr><td>{{ $accounts[$l->gl_account_id]->code ?? '' }} {{ $accounts[$l->gl_account_id]->name ?? '' }}</td><td>{{ $l->site_id ? ($sites[$l->site_id] ?? '') : 'Head office' }}</td><td>{{ $l->memo }}</td><td class="muted">{{ collect(\App\Models\JournalLine::DIMENSIONS)->map(fn ($lb, $c) => $l->$c ? $lb.' '.($dimNames[$c === 'department_id' ? 'd' : 'x'][$l->$c] ?? $l->$c) : null)->filter()->implode(' · ') }}</td><td class="n">{{ $m($l->debit_cents) }}</td><td class="n">{{ $m($l->credit_cents) }}</td></tr>@endforeach
<tr><th colspan="4">Total</th><th class="n">{{ number_format($e->lines->sum('debit_cents')/100, 2) }}</th><th class="n">{{ number_format($e->lines->sum('credit_cents')/100, 2) }}</th></tr></tbody></table>
<p class="muted mt">
@if($e->source_type)Posted from {{ str_replace('_', ' ', $e->source_type) }} #{{ $e->source_id }} ({{ $e->source_event }}).@else Manual journal by {{ $users[$e->prepared_by] ?? 'unknown' }}.@endif
@if($e->reason) Reason: {{ $e->reason }}.@endif
@if($e->submitted_at) Submitted {{ $e->submitted_at->format('Y-m-d H:i') }} by {{ $users[$e->submitted_by] ?? '' }}.@endif
@if($e->decided_by) {{ in_array($e->status, ['posted', 'approved']) ? 'Approved' : 'Rejected' }} by {{ $users[$e->decided_by] ?? '' }}.@endif
@if($e->posted_at) Posted {{ $e->posted_at->format('Y-m-d H:i') }}@if($e->posted_by) by {{ $users[$e->posted_by] ?? '' }}@endif.@endif
@if($e->replaces_id) Replaces <a href="{{ route('accounting.show', $e->replaces_id) }}">an earlier journal</a>.@endif
@if($original) Reverses <a href="{{ route('accounting.show', $original) }}">{{ $original->number }}</a>.@endif
@if($reversal) Reversed by <a href="{{ route('accounting.show', $reversal) }}">{{ $reversal->number }}</a>.@endif</p></div>
@if(auth()->user()->allows('accounting.post'))
@if($e->status === 'draft')
<div class="card"><h3 style="margin-top:0">This is a draft</h3><p class="muted">It does not count in the books. Edit it, submit it, or discard it.</p>
<a class="btn" href="{{ route('accounting.edit', $e) }}">Edit</a>
<form method="post" action="{{ route('accounting.submit', $e) }}" style="display:inline">@csrf<button class="btn primary">Submit</button></form>
<form method="post" action="{{ route('accounting.discard', $e) }}" style="display:inline" onsubmit="return confirm('Discard this draft?')">@csrf<button class="btn">Discard</button></form></div>
@endif
@if($e->status === 'approved')
<form method="post" action="{{ route('accounting.postapproved', $e) }}" class="card">@csrf<h3 style="margin-top:0">Approved, not yet posted</h3><button class="btn primary">Post to the books</button></form>
@endif
@if($e->status === 'pending' && $e->prepared_by !== auth()->id())
<form method="post" action="{{ route('accounting.decide', $e) }}" class="card">@csrf<h3 style="margin-top:0">Decide</h3>
<input type="text" name="reason" maxlength="255" placeholder="Reason (needed to reject)"><p class="mt"><button class="btn primary" name="action" value="approve">Approve</button> <button class="btn" name="action" value="reject">Reject</button></p></form>
@endif
@if($e->status === 'posted' && ! $e->reverses_id && ! $reversal)
<form method="post" action="{{ route('accounting.reverse', $e) }}" class="card">@csrf<h3 style="margin-top:0">Reverse this entry</h3>
<p class="muted">Posts a mirror entry dated today. The original stays as it is. To correct it, use <a href="{{ route('accounting.edit', $e) }}">Replace</a>, which reverses it and enters the corrected version in one step.</p>
<input type="text" name="reason" maxlength="255" placeholder="Reason" required><p class="mt"><button class="btn">Reverse</button></p></form>
@endif
@endif
@endsection
