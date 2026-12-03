@extends('layouts.app')
@section('title', 'Loyalty reports')
@section('content')
<h1>Loyalty reports</h1>
<p>@foreach($reports as $k => $l)<a class="btn {{ $report === $k ? 'primary' : '' }}" href="{{ route('loyalty.reports.show', $k) }}">{{ $l }}</a> @endforeach</p>
@if($data)
<form method="get" class="row" style="gap:8px;margin:10px 0;flex-wrap:wrap"><label>From</label><input type="date" name="from" value="{{ $from->toDateString() }}"><label>To</label><input type="date" name="to" value="{{ $to->toDateString() }}">
@if($report === 'statement')<input name="guest" value="{{ request('guest') }}" placeholder="Guest number">@endif<button class="btn">Show</button> <button class="btn" name="csv" value="1">Download CSV</button></form>
<h2>{{ $data['title'] }}</h2>
@if($data['kpis'])<div class="row" style="gap:12px;flex-wrap:wrap">@foreach($data['kpis'] as $k => $v)<div class="card" style="min-width:150px"><div class="muted">{{ $k }}</div><div style="font-size:24px;font-weight:600">{{ $v }}</div></div>@endforeach</div>@endif
<div class="card"><table class="nodt"><thead><tr>@foreach($data['columns'] as $c)<th>{{ $c }}</th>@endforeach</tr></thead><tbody>@foreach($data['rows'] as $row)<tr>@foreach($row as $v)<td>{{ $v }}</td>@endforeach</tr>@endforeach</tbody></table>@if(! $data['rows'])<p class="muted">No data for this period.</p>@endif</div>
@if(! empty($data['note']))<p class="muted">{{ $data['note'] }}</p>@endif
@else<p class="sub">Choose a report. Every figure adds up lines you can open: ledger entries, campaign runs, combo sales, messages.</p>@endif
@endsection
