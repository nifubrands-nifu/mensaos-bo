@extends('layouts.app')
@section('title', $a->name.' bank reconciliation')
@section('content')
@php($m = fn($c) => number_format($c/100, 2))
<h1>{{ $a->name }} <span class="badge">{{ $a->currency }}</span></h1>
<p class="sub">Statement lines against the books. A line matches an entry of the same amount posted within {{ \App\Services\BankReconciliationService::WINDOW_DAYS }} days.</p>
<div class="card"><table class="nodt">
<tr><td>Book balance</td><td class="n">{{ $m($sum['book']) }}</td></tr>
<tr><td>Bank balance on the last statement line @if($sum['bank_on'])({{ $sum['bank_on'] }})@endif</td><td class="n">{{ $sum['bank'] === null ? 'not given' : $m($sum['bank']) }}</td></tr>
<tr><td>In the books, not on the statement</td><td class="n">{{ $m($sum['entries_not_on_statement']) }}</td></tr>
<tr><td>On the statement, not in the books (open or ignored)</td><td class="n">{{ $m($sum['lines_not_in_books']) }}</td></tr>
<tr><td><b>Unexplained difference</b></td><td class="n"><b>{{ $sum['unexplained'] === null ? 'n/a' : $m($sum['unexplained']) }}</b></td></tr></table>
<p class="muted">The difference is zero when the statements cover everything since the account was opened and the last line's balance is the bank's own.</p></div>
@if($u->allows('finance.manage') && $a->is_active)
<form method="post" action="{{ route('bank.import', $a) }}" enctype="multipart/form-data" class="card" style="max-width:900px">@csrf
<h3 style="margin-top:0">Import a statement</h3>
<textarea name="statement" rows="6" style="width:100%;font-family:ui-monospace,Menlo,monospace" placeholder="date,description,reference,amount,balance&#10;2026-11-03,Card settlement,STL-9,1250.00,5250.00&#10;2026-11-04,Bank charges,,-15.00,5235.00">{{ old('statement') }}</textarea>
<input type="file" name="file" accept=".csv,.txt" style="margin-top:6px">
<p class="muted">Needs <code>date</code> (2026-12-31) and <code>amount</code> (money in positive) or <code>credit</code> and <code>debit</code>. Optional: <code>description</code>, <code>reference</code>, <code>balance</code>. Importing the same lines again is safe.</p>
<p class="mt"><button class="btn" name="do" value="preview">Preview</button> <button class="btn primary" name="do" value="import">Import and match</button></p>
@if($result)
<div class="flash {{ $result['errors'] ? 'bad' : 'ok' }}"><b>Preview:</b> {{ $result['new'] }} new line(s), {{ $result['duplicates'] }} already imported, {{ count($result['errors']) }} with errors. Nothing has been saved.
@foreach($result['errors'] as $e)<div>Line {{ $e['line'] }}: {{ $e['message'] }}</div>@endforeach</div>
@if($result['preview'])<table class="nodt"><tr><th>Line</th><th>Date</th><th>Reference</th><th>Description</th><th class="n">Amount</th></tr>@foreach($result['preview'] as $p)<tr><td>{{ $p['line'] }}</td><td>{{ $p['posted_on'] }}</td><td>{{ $p['reference'] }}</td><td>{{ $p['description'] }}</td><td class="n">{{ $m($p['amount_cents']) }}</td></tr>@endforeach</table>@endif
@endif
</form>
<form method="post" action="{{ route('bank.match', $a) }}">@csrf<p><button class="btn">Match open lines again</button></p></form>
@endif
<p>@foreach(['unmatched' => 'Open', 'matched' => 'Matched', 'created' => 'Posted from a line', 'ignored' => 'Ignored', 'all' => 'All'] as $k => $label)<a class="btn {{ $status === $k ? 'primary' : '' }}" href="{{ route('bank.show', [$a, 'status' => $k]) }}">{{ $label }}</a> @endforeach</p>
<div class="card"><h3 style="margin-top:0">Statement lines</h3><table class="nodt"><tr><th>Date</th><th>Description</th><th>Reference</th><th class="n">Amount</th><th>Status</th><th>What to do</th></tr>
@foreach($lines as $l)
<tr><td>{{ $l->posted_on?->format('Y-m-d') }}</td><td>{{ $l->description }}</td><td>{{ $l->reference }}</td><td class="n">{{ ($l->amount_cents > 0 ? '+' : '').$m($l->amount_cents) }}</td><td>{{ $l->status }}@if($l->note)<div class="muted">{{ $l->note }}</div>@endif</td>
<td>
@if($l->status === 'unmatched')
@if($u->allows('finance.manage'))
@php($opts = $unlisted->where('amount_cents', $l->amount_cents))
@if($opts->isNotEmpty())<form method="post" action="{{ route('bank.link', $l) }}" class="inline">@csrf<select name="entry" style="width:auto">@foreach($opts as $e)<option value="{{ $e->id }}">#{{ $e->id }} {{ $e->created_at?->format('Y-m-d') }} {{ $e->reference }} {{ str_replace('_',' ',$e->type) }}</option>@endforeach</select> <button class="btn">Match</button></form>@endif
<form method="post" action="{{ route('bank.post', $l) }}" class="inline">@csrf<input type="text" name="reason" placeholder="What is this? (post to books)" maxlength="255" style="width:200px;display:inline-block"> <button class="btn">Post to books</button></form>
@endif
@if($u->allows('finance.approve'))<form method="post" action="{{ route('bank.ignore', $l) }}" class="inline">@csrf<input type="text" name="reason" placeholder="Reason to ignore" maxlength="255" style="width:160px;display:inline-block"> <button class="btn">Ignore</button></form>@endif
@elseif(in_array($l->status, ['matched', 'ignored']) && $u->allows('finance.approve'))
@if($l->account_entry_id)<span class="muted">entry #{{ $l->account_entry_id }}</span> @endif<form method="post" action="{{ route('bank.reopen', $l) }}" class="inline">@csrf<input type="text" name="reason" placeholder="Reason" maxlength="255" style="width:140px;display:inline-block"> <button class="btn">Undo</button></form>
@elseif($l->account_entry_id)<span class="muted">entry #{{ $l->account_entry_id }}</span>@endif
</td></tr>@endforeach</table>
@if($lines->isEmpty())<p class="muted">No lines here.</p>@endif</div>
<div class="card"><h3 style="margin-top:0">In the books, not on the statement</h3><table class="nodt"><tr><th>Entry</th><th>When</th><th>Type</th><th class="n">Amount</th><th>Reference</th><th>Reason</th></tr>
@foreach($unlisted as $e)<tr><td>#{{ $e->id }}</td><td>{{ $e->created_at?->format('Y-m-d') }}</td><td>{{ str_replace('_', ' ', $e->type) }}</td><td class="n">{{ ($e->amount_cents > 0 ? '+' : '').$m($e->amount_cents) }}</td><td>{{ $e->reference }}</td><td>{{ $e->reason }}</td></tr>@endforeach</table>
@if($unlisted->isEmpty())<p class="muted">Every entry is on a statement.</p>@endif</div>
<p><a class="btn" href="{{ route('bank.index') }}">Back</a> <a class="btn" href="{{ route('finance.account', $a) }}">Account entries</a></p>
@endsection
