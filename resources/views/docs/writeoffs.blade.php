@extends('layouts.app')
@section('title', 'Write-offs')
@section('content')
<h1>Write-offs</h1>
<p class="sub">Stock thrown away or lost, with a reason code. A draft is posted (by a second person when that is required); posting takes the stock out at its average cost and counts as waste in the reports.</p>
@if($errors->has('form'))<div class="card err">{{ $errors->first('form') }}</div>@endif
@if($can)<form method="post" action="{{ route('docs.writeoffs.create') }}" class="card">@csrf<h3 style="margin-top:0">New write-off</h3>
<div class="row" style="gap:12px;flex-wrap:wrap;align-items:end"><div><label>Site</label><select name="site_id">@foreach($sites as $s)<option value="{{ $s->id }}">{{ $s->name }}</option>@endforeach</select></div>
<div><label>Storage</label><select name="storage_id"><option value="">Main</option>@foreach($storages as $st)<option value="{{ $st->id }}">{{ $siteNames[$st->site_id] ?? '' }} · {{ $st->name }}</option>@endforeach</select></div>
<div><label>Reason</label><select name="reason_code">@foreach($reasons as $k => $l)<option value="{{ $k }}">{{ $l }}</option>@endforeach</select></div>
<div style="flex:1;min-width:220px"><label>Note</label><input type="text" name="note" maxlength="255"></div></div>
@include('docs._lines', ['existing' => collect(), 'credit' => false, 'n' => 5])
<p class="mt"><button class="btn primary">Save as draft</button></p></form>@endif
<div class="card"><table><thead><tr><th>No.</th><th>Site</th><th>Reason</th><th>Status</th><th class="n">Value</th></tr></thead><tbody>
@foreach($rows as $x)<tr><td><a href="{{ route('docs.writeoffs.show', $x) }}">{{ $x->number }}</a></td><td>{{ $siteNames[$x->site_id] ?? '' }}</td><td>{{ $reasons[$x->reason_code] ?? $x->reason_code }}</td><td>{{ ucfirst($x->status) }}</td><td class="n">{{ $x->status === 'posted' ? number_format($x->value_cents / 100, 2) : '' }}</td></tr>@endforeach</tbody></table>
@if($rows->isEmpty())<p class="muted">No write-offs yet.</p>@endif</div>
@endsection
