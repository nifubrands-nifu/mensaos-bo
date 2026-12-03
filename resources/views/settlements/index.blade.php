@extends('layouts.app')
@section('title', 'Settlements')
@section('content')
@php($m = fn($c) => number_format($c/100, 2))
<h1>Settlements</h1>
<p class="sub">Import a payment provider's statement and match it to the payments the POS recorded. Sale time, authorisation time and settlement date are kept apart. Importing the same statement again is safe: lines already imported are skipped.</p>
@if($can)
<form method="post" action="{{ route('settlements.import') }}" enctype="multipart/form-data" class="card" style="max-width:900px">@csrf
<h3 style="margin-top:0">Import a statement</h3>
<div class="row" style="gap:12px;flex-wrap:wrap">
<div><label>Site</label><select name="site">@foreach($sites as $s)<option value="{{ $s->id }}" {{ (string) old('site') === (string) $s->id ? 'selected' : '' }}>{{ $s->name }}</option>@endforeach</select></div>
<div style="flex:1;min-width:180px"><label>Provider</label><input type="text" name="provider" maxlength="60" value="{{ old('provider') }}" placeholder="e.g. Stripe, M-Pesa" required></div>
<div style="width:200px"><label>POS payment type it settles</label><input type="text" name="pos_tender" maxlength="60" value="{{ old('pos_tender', 'card') }}" required></div></div>
<label>Statement (CSV with a header row) or choose a file</label>
<textarea name="statement" rows="7" style="width:100%;font-family:ui-monospace,Menlo,monospace" placeholder="provider_ref,kind,gross,fee,settled_on,authorized_at,pos_reference&#10;ch_123,sale,25.00,0.80,2026-11-03,2026-11-01 12:30,ORD-77">{{ old('statement') }}</textarea>
<input type="file" name="file" accept=".csv,.txt" style="margin-top:6px">
<p class="muted">Columns: <code>provider_ref</code> and <code>gross</code> are required; <code>kind</code> (sale, refund, chargeback), <code>fee</code>, <code>settled_on</code>, <code>authorized_at</code>, <code>pos_reference</code> and <code>currency</code> are optional.</p>
<p class="mt"><button class="btn" name="do" value="preview">Preview</button> <button class="btn primary" name="do" value="import">Import and match</button></p>
@if($result)
<div class="flash {{ $result['errors'] || $result['conflicts'] ? 'bad' : 'ok' }}"><b>Preview:</b> {{ $result['new'] }} new line(s), {{ $result['duplicates'] }} already imported, {{ count($result['conflicts']) }} changed since, {{ count($result['errors']) }} with errors. Nothing has been saved.
@foreach(array_merge($result['errors'], $result['conflicts']) as $e)<div>Line {{ $e['line'] }}: {{ $e['message'] }}</div>@endforeach</div>
@if($result['preview'])<table class="nodt"><tr><th>Line</th><th>Reference</th><th>Kind</th><th class="n">Gross</th><th class="n">Fee</th><th>Settled</th></tr>@foreach($result['preview'] as $p)<tr><td>{{ $p['line'] }}</td><td>{{ $p['provider_ref'] }}</td><td>{{ $p['kind'] }}</td><td class="n">{{ $m($p['gross']) }}</td><td class="n">{{ $m($p['fee']) }}</td><td>{{ $p['settled_on'] }}</td></tr>@endforeach</table>@endif
@endif
</form>
@endif
<p><a class="btn" href="{{ route('settlements.missing') }}">POS payments the provider has not reported</a></p>
<div class="card"><table><thead><tr><th>Import</th><th>Provider</th><th>Site</th><th>When</th><th class="n">Lines</th><th class="n">Matched</th><th class="n">Open</th><th class="n">Net settled</th></tr></thead><tbody>
@foreach($rows as $i)@php($t = $totals[$i->id])<tr><td><a href="{{ route('settlements.show', $i) }}">#{{ $i->id }}</a> {{ $i->file_name }}</td><td>{{ $i->provider }}</td><td>{{ $siteNames[$i->site_id] ?? '' }}</td><td>{{ $i->created_at?->format('Y-m-d H:i') }}</td><td class="n">{{ $i->rows_imported }}</td><td class="n">{{ $t['matched'] + $t['accepted'] }}</td><td class="n">{{ $t['exceptions'] }}</td><td class="n">{{ $m($t['net']) }}</td></tr>@endforeach</tbody></table>
@if($rows->isEmpty())<p class="muted">No statements imported yet.</p>@endif</div>
@endsection
