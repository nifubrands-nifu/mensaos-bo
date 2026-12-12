@extends('layouts.app')
@section('title', 'Waiter teams')
@section('content')
<div class="toolbar"><div><h1>Waiter teams</h1><p class="sub" style="margin:0">Teams of waiters who help each other and compete. A waiter in a team sees only the team's orders on All Tables, By Waiter and Tabs, and teammates can pick up each other's orders. The floor plan shows everyone. A waiter sees their team on the POS menu screen.</p></div>
<form method="get"><select name="period" onchange="this.form.submit()" aria-label="Period"><option value="week" @selected($period === 'week')>This week</option><option value="month" @selected($period === 'month')>This month</option><option value="quarter" @selected($period === 'quarter')>Last 90 days</option></select></form></div>
@if(session('ok'))<div class="flash ok">{{ session('ok') }}</div>@endif
@if($errors->any())<div class="flash bad" role="alert">{{ $errors->first() }}</div>@endif
@if(count($board))<div class="card"><h3 style="margin-top:0">How the teams are doing</h3><p class="muted">{{ $from }} to {{ $to }}. Sales are closed orders served by the team's members.</p>
<table class="nodt"><thead><tr><th>#</th><th>Team</th><th>Site</th><th class="n">Members</th><th class="n">Sales</th><th class="n">Orders</th><th class="n">Average order</th><th class="n">Hours worked</th></tr></thead><tbody>
@foreach($board as $i => $b)<tr><td>{{ $i + 1 }}</td><td><b>{{ $b['team']->name }}</b>@unless($b['team']->is_active) <span class="chip mute">off</span>@endunless</td><td>{{ $b['team']->site?->name }}</td><td class="n">{{ count($b['members']) }}</td>
<td class="n">{{ $currency }} {{ number_format($b['cents'] / 100, 2) }}</td><td class="n">{{ $b['orders'] }}</td><td class="n">{{ number_format($b['avg_cents'] / 100, 2) }}</td><td class="n">{{ $b['hours'] }}</td></tr>
@foreach($b['members'] as $m)<tr class="muted"><td></td><td colspan="3">&nbsp;&nbsp;{{ $m['name'] }}</td><td class="n">{{ number_format($m['cents'] / 100, 2) }}</td><td class="n">{{ $m['orders'] }}</td><td></td><td class="n">{{ $m['hours'] }}</td></tr>@endforeach
@endforeach</tbody></table></div>@else<div class="card"><p class="muted" style="margin:0">No teams yet. Add one below.</p></div>@endif
@if($can)
@foreach(array_merge(array_map(fn ($b) => $b['team'], $board), [null]) as $t)
<form method="post" action="{{ $t ? route('hr.teams.save', $t) : route('hr.teams.create') }}" class="card"><h3 style="margin-top:0">{{ $t ? $t->name : 'New team' }}</h3>@csrf
<div class="row">@unless($t)<div><label>Site</label><select name="site_id" required>@foreach($sites as $s)<option value="{{ $s->id }}">{{ $s->name }}</option>@endforeach</select></div>@endunless<div><label>Team name</label><input name="name" maxlength="60" required value="{{ $t?->name }}" placeholder="e.g. Team Lions"></div></div>
<label class="check"><input type="checkbox" name="is_active" value="1" @checked($t ? $t->is_active : true)> Team is active</label>
<label>Members <span class="muted">(each waiter can be in one team; choosing someone here moves them from their old team)</span></label>
<div style="display:grid;grid-template-columns:repeat(auto-fill,minmax(220px,1fr));gap:4px">
@php($pool = $t ? ($staff[$t->site_id] ?? collect()) : collect($staff)->flatten(1)->unique('employee_id'))
@foreach($pool->pluck('employee_id')->unique() as $eid)@if(isset($emps[$eid]))<label class="check"><input type="checkbox" name="members[]" value="{{ $eid }}" @checked($t && ($memberIds[$t->id] ?? collect())->contains($eid))> {{ $emps[$eid]->display_name }}@if(isset($teamOf[$eid]) && (! $t || $teamOf[$eid] !== $t->id)) <span class="muted">(in another team)</span>@endif</label>@endif @endforeach</div>
<p class="mt"><button class="btn primary">Save</button></p></form>
@if($t)<form method="post" action="{{ route('hr.teams.delete', $t) }}" onsubmit="return confirm('Delete this team? Its members stay as waiters.')">@csrf @method('DELETE')<button class="btn">Delete {{ $t->name }}</button></form>@endif
@endforeach
@endif
@endsection
