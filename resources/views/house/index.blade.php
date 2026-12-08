@extends('layouts.app')
@section('title', 'House accounts')
@section('content')
@php($m = fn($c) => number_format($c/100, 2))
@php($ids = \App\Models\ConfigEntry::where('entity', 'house_account')->pluck('id', 'code')->all())
@php($kinds = ['staff' => 'Staff to pay', 'complimentary' => 'Complimentary', 'other' => 'Other'])
@if($errors->has('form'))<div class="card err">{{ $errors->first('form') }}</div>@endif
@if(session('ok'))<div class="card ok">{{ session('ok') }}</div>@endif
<h1>House accounts</h1><p class="sub">What was settled to house accounts and what has been paid back, from the POS. Set accounts up under <a href="{{ route('config.index', 'house_account') }}">Sale Manager</a>. Staff to pay and Other owe the difference; Complimentary only counts what was given away.</p>
<form class="card" method="get"><div class="row"><div><label>Kind</label><select name="kind"><option value="">All</option>@foreach($kinds as $k => $l)<option value="{{ $k }}" {{ $kind === $k ? 'selected' : '' }}>{{ $l }}</option>@endforeach</select></div>
<div><label>Site</label><select name="site_id"><option value="">All</option>@foreach($sites as $s)<option value="{{ $s->id }}" {{ $siteId == $s->id ? 'selected' : '' }}>{{ $s->name }}</option>@endforeach</select></div><button class="btn primary">Show</button></div></form>
<div class="card" style="overflow-x:auto"><table><tr><th>Account</th><th>Kind</th><th>Employee</th><th class="n">Charged / given</th><th class="n">Repaid</th><th class="n">Owes</th><th class="n">Limit</th><th>Last activity</th><th></th></tr>
@forelse($rows as $a)<tr class="{{ $a['active'] ? '' : 'muted' }}"><td>{{ $a['name'] }} @unless($a['active'])<span class="badge off">Disabled</span>@if(! empty($autoOff[$a['code']] ?? null))<span class="muted" title="Switched off automatically">({{ $autoOff[$a['code']] }})</span>@endif @endunless @if($a['unlinked'])<span class="badge warn" title="Made on the POS, not in the Back Office">POS only</span>@endif</td>
<td>{{ $kinds[$a['kind']] ?? $a['kind'] }}</td><td>{{ $a['employee'] }}</td><td class="n">{{ $m($a['charged']) }}</td><td class="n">{{ $a['kind'] === 'complimentary' ? '—' : $m($a['repaid']) }}</td>
<td class="n"><b>{{ $a['kind'] === 'complimentary' ? '—' : $m($a['charged'] - $a['repaid']) }}</b></td><td class="n">{{ $a['limit'] !== null ? number_format($a['limit'], 2) : '—' }}</td>
<td class="muted">{{ $a['last'] ? \Illuminate\Support\Carbon::parse($a['last'])->format('Y-m-d H:i') : '—' }}</td>
<td class="right" style="white-space:nowrap"><a class="btn sm" href="{{ route('house.statement', ['code' => $a['code'], 'name' => $a['unlinked'] ? $a['name'] : null]) }}">Statement</a>
@if($canEdit && $a['code'] && isset($ids[$a['code']]))<a class="btn sm" href="{{ route('config.edit', ['house_account', $ids[$a['code']]]) }}">Edit</a>
<form method="post" action="{{ route('house.toggle', $a['code']) }}" style="display:inline" onsubmit="return confirm('{{ $a['active'] ? 'Switch this account off? Its balance stays, but the till stops offering it after the next publish.' : 'Switch this account back on?' }}')">@csrf<button class="btn sm">{{ $a['active'] ? 'Disable' : 'Enable' }}</button></form>@endif</td></tr>
@empty<tr><td colspan="9" class="muted">No house accounts yet.</td></tr>@endforelse</table></div>
@if($canEdit)<div class="card" style="max-width:640px"><h2>Create staff accounts</h2><p class="muted">Tick the employees who should have a Staff to pay account. Employees who already have one are skipped.</p>
<form method="post" action="{{ route('house.staff') }}">@csrf<div style="max-height:240px;overflow:auto;border:1px solid var(--line,#ddd);padding:8px">@foreach(\App\Services\ConfigService::employeeNames() as $num => $label)<label style="display:block"><input type="checkbox" name="employees[]" value="{{ $num }}"> {{ $label }}</label>@endforeach</div><p class="mt"><button class="btn primary">Create accounts</button></p></form></div>@endif
@endsection
