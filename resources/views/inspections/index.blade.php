@extends('layouts.app')
@section('title', 'Inspections')
@section('content')
<h1>Inspections</h1>
<p class="sub">Spot-check results. A person's average only counts once they have {{ $min }} scored inspections, so one bad day does not decide it.</p>
@if(session('ok'))<p class="ok">{{ session('ok') }}</p>@endif
<form method="get" class="card row" style="gap:12px;align-items:end;flex-wrap:wrap">
<div><label>From</label><input type="date" name="from" value="{{ $from }}"></div><div><label>To</label><input type="date" name="to" value="{{ $to }}"></div>
<div><label>Site</label><select name="site"><option value="">All my sites</option>@foreach($sites as $s)<option value="{{ $s->id }}" {{ $site === $s->id ? 'selected' : '' }}>{{ $s->name }}</option>@endforeach</select></div>
<div><button class="btn">Show</button> <a class="btn primary" href="{{ route('inspections.new') }}">New inspection</a></div></form>
<div class="card"><h3 style="margin-top:0">By person</h3><table class="nodt"><thead><tr><th>Person</th><th class="n">Inspections</th><th class="n">Average</th><th class="n">Failed</th></tr></thead><tbody>
@forelse($by as $id => $b)<tr><td>{{ $names[$id] ?? '' }}</td><td class="n">{{ $b['count'] }}</td><td class="n">@if($b['scored'] >= $min){{ $b['avg'] }}%@else<span class="muted">needs {{ $min - $b['scored'] }} more</span>@endif</td><td class="n">{{ $b['fails'] }}</td></tr>
@empty<tr><td colspan="4" class="muted">No inspections of a person in this period.</td></tr>@endforelse</tbody></table></div>
<div class="card"><h3 style="margin-top:0">All inspections</h3><table class="nodt"><thead><tr><th>When</th><th>Form</th><th>Site</th><th>Whose work</th><th>By</th><th class="n">Score</th><th>Result</th></tr></thead><tbody>
@forelse($rows as $i)<tr><td>{{ $i->inspected_at->format('d M H:i') }}</td><td>{{ $i->name }}@if($i->zone)<div class="muted">{{ $i->zone }}</div>@endif @if($i->notes)<div class="muted">{{ $i->notes }}</div>@endif</td><td>{{ $siteNames[$i->site_id] ?? '' }}</td><td>{{ $i->employee_id ? ($names[$i->employee_id] ?? '') : '' }}</td><td>{{ $inspectors[$i->inspector_id] ?? '' }}</td>
<td class="n">{{ $i->score_pct === null ? 'n/a' : $i->score_pct.'%' }}</td><td><span class="badge {{ $i->passed ? '' : 'off' }}">{{ $i->passed ? 'Passed' : 'Failed' }}</span></td></tr>
@empty<tr><td colspan="7" class="muted">No inspections in this period.</td></tr>@endforelse</tbody></table></div>
@endsection
