@extends('layouts.app')
@section('title', 'Data checks')
@section('content')
@php($tone = ['pass' => 'ok', 'warn' => 'warn', 'fail' => 'bad'])
<h1>Data checks</h1>
<p class="sub">Every derived figure is recomputed from the records it comes from and compared: journals, stock, sales and payments, receipts. Nothing is changed by these checks. A failure means a report may not match its source: find out why before relying on it.</p>
<div class="card"><div class="row"><div>@if($last)Last run {{ \Illuminate\Support\Carbon::parse($last['at'])->format('D j M H:i') }}: <span class="badge {{ $tone[$last['status']] }}">{{ strtoupper($last['status']) }}</span>@else Never run.@endif</div>
@if($can)<form method="post" action="{{ route('ops.data.run') }}" class="inline">@csrf<button class="btn primary">Run the checks now</button></form>@endif</div></div>
@if($result)<div class="card"><table><thead><tr><th>Check</th><th>Result</th><th>Detail</th></tr></thead><tbody>
@foreach($result['checks'] as $c)<tr><td>{{ $c['title'] }}</td><td><span class="badge {{ $tone[$c['status']] }}">{{ strtoupper($c['status']) }}</span></td><td>{{ $c['detail'] }}@if($c['examples'])<br><span class="muted">{{ implode(', ', $c['examples']) }}</span>@endif</td></tr>@endforeach</tbody></table></div>@endif
@endsection
