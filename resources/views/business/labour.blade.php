@extends('layouts.app')
@section('title', 'Labour overview')
@section('content')
<div class="toolbar"><div><h1>Labour overview</h1><p class="sub" style="margin:0">{{ $from }} to {{ $to }}. Planned hours are published rota shifts with a person, breaks taken off. Worked hours are clock-ins with a clock-out.</p></div>@include('business._bar')</div>
<div class="card"><table class="nodt"><thead><tr><th>Site</th><th class="n">Planned h</th><th class="n">Worked h</th><th class="n">Over / under</th><th class="n">Sales</th><th class="n">Sales per hour</th></tr></thead><tbody>
@forelse($rows as $x)
<tr><td><b>{{ $x['site']->name }}</b></td><td class="n">{{ $x['planned'] }}</td><td class="n">{{ $x['worked'] }}</td>
<td class="n" style="color:var(--{{ $x['diff'] > 0 ? 'bad' : 'ok' }})">{{ $x['diff'] > 0 ? '+' : '' }}{{ $x['diff'] }}</td>
<td class="n">{{ number_format($x['cents'] / 100, 2) }}</td><td class="n">{{ $x['perHour'] ? number_format($x['perHour'] / 100, 2) : '—' }}</td></tr>
@empty<tr><td colspan="6" class="muted">No sites.</td></tr>@endforelse
</tbody></table></div>
<p><a href="{{ route('roster.calendar') }}">Rota calendar</a> · <a href="{{ route('time.attendance') }}">Time and attendance</a></p>
@endsection
