@extends('layouts.app')
@section('title', 'House accounts')
@section('content')
@php($m = fn($c) => number_format($c/100, 2))
@php($kinds = ['staff' => 'Staff to pay', 'complimentary' => 'Complimentary', 'other' => 'Other'])
<h1>House accounts</h1><p class="sub">What was settled to house accounts and what has been paid back, from the POS. Set accounts up under <a href="{{ route('config.index', 'house_account') }}">Sale Manager</a>. Staff to pay and Other owe the difference; Complimentary only counts what was given away.</p>
<form class="card" method="get"><div class="row"><div><label>Kind</label><select name="kind"><option value="">All</option>@foreach($kinds as $k => $l)<option value="{{ $k }}" {{ $kind === $k ? 'selected' : '' }}>{{ $l }}</option>@endforeach</select></div>
<div><label>Site</label><select name="site_id"><option value="">All</option>@foreach($sites as $s)<option value="{{ $s->id }}" {{ $siteId == $s->id ? 'selected' : '' }}>{{ $s->name }}</option>@endforeach</select></div><button class="btn primary">Show</button></div></form>
<div class="card" style="overflow-x:auto"><table><tr><th>Account</th><th>Kind</th><th>Employee</th><th class="n">Charged / given</th><th class="n">Repaid</th><th class="n">Owes</th><th class="n">Limit</th><th>Last activity</th><th></th></tr>
@forelse($rows as $a)<tr class="{{ $a['active'] ? '' : 'muted' }}"><td>{{ $a['name'] }} @unless($a['active'])<span class="badge off">Retired</span>@endunless @if($a['unlinked'])<span class="badge warn" title="Made on the POS, not in the Back Office">POS only</span>@endif</td>
<td>{{ $kinds[$a['kind']] ?? $a['kind'] }}</td><td>{{ $a['employee'] }}</td><td class="n">{{ $m($a['charged']) }}</td><td class="n">{{ $a['kind'] === 'complimentary' ? '—' : $m($a['repaid']) }}</td>
<td class="n"><b>{{ $a['kind'] === 'complimentary' ? '—' : $m($a['charged'] - $a['repaid']) }}</b></td><td class="n">{{ $a['limit'] !== null ? number_format($a['limit'], 2) : '—' }}</td>
<td class="muted">{{ $a['last'] ? \Illuminate\Support\Carbon::parse($a['last'])->format('Y-m-d H:i') : '—' }}</td>
<td class="right"><a class="btn sm" href="{{ route('house.statement', ['code' => $a['code'], 'name' => $a['unlinked'] ? $a['name'] : null]) }}">Statement</a></td></tr>
@empty<tr><td colspan="9" class="muted">No house accounts yet.</td></tr>@endforelse</table></div>
@if($canEdit)<div class="card" style="max-width:640px"><h2>Create staff accounts</h2><p class="muted">One name per line, exactly as on the POS. Each becomes a Staff to pay account; names that already have one are skipped.</p>
<form method="post" action="{{ route('house.staff') }}">@csrf<textarea name="names" rows="6" style="width:100%" placeholder="Kerry&#10;James"></textarea><p class="mt"><button class="btn primary">Create accounts</button></p></form></div>@endif
@endsection
