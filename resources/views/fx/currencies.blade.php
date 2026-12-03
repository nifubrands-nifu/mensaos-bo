@extends('layouts.app')
@section('title', 'Currencies')
@section('content')
<h1>Currencies and conversion rules</h1>
<p class="sub">These decide how sales are converted into the reporting currency. They are separate from the currency the tills sell in, which is set in the Sale Manager.</p>
@if(session('ok'))<div class="card ok">{{ session('ok') }}</div>@endif
@if($errors->has('form'))<div class="card err">{{ $errors->first('form') }}</div>@endif
<div class="card"><table><thead><tr><th>Code</th><th>Name</th><th>Symbol</th><th class="n">Decimals</th><th>Status</th></tr></thead><tbody>
@foreach($rows as $c)<tr><td>{{ $c->code }}@if($c->code === $reporting) <span class="badge ok">reporting</span>@endif</td><td>{{ $c->name }}</td><td>{{ $c->symbol }}</td><td class="n">{{ $c->minor_units }}</td><td>{{ $c->is_active ? 'Active' : 'Inactive' }}</td></tr>@endforeach</tbody></table>
@if($rows->isEmpty())<p class="muted">No currencies yet.</p>@endif</div>
@if($can)
<form method="post" action="{{ route('fx.currencies.save') }}" class="card">@csrf<h3 style="margin-top:0">Add or change a currency</h3>
<div class="row" style="gap:12px;flex-wrap:wrap;align-items:end">
<div><label>Code</label><input type="text" name="code" maxlength="3" required style="width:80px" value="{{ old('code') }}"></div>
<div><label>Name</label><input type="text" name="name" maxlength="60" required value="{{ old('name') }}"></div>
<div><label>Symbol</label><input type="text" name="symbol" maxlength="6" required style="width:80px" value="{{ old('symbol') }}"></div>
<div><label>Decimals</label><input type="number" name="minor_units" min="0" max="4" required style="width:80px" value="{{ old('minor_units', 2) }}"></div>
<div><label><input type="checkbox" name="is_active" value="1" checked> Active</label></div>
<div><button class="btn primary">Save</button></div></div></form>
@endif
@if($canApprove)
<form method="post" action="{{ route('fx.reporting') }}" class="card">@csrf<h3 style="margin-top:0">Reporting currency</h3>
<p class="muted">Sales are converted into this currency as they arrive. Changing it affects only sales converted from then on; earlier sales keep the currency they were converted into.</p>
<div class="row" style="gap:12px;flex-wrap:wrap;align-items:end"><div><label>Currency</label><select name="code">@foreach($rows->where('is_active', true) as $c)<option value="{{ $c->code }}" {{ $c->code === $reporting ? 'selected' : '' }}>{{ $c->code }}</option>@endforeach</select></div>
<div style="min-width:280px"><label>Why</label><input type="text" name="reason" maxlength="255" required></div><div><button class="btn">Set</button></div></div></form>
<form method="post" action="{{ route('fx.settings') }}" class="card">@csrf<h3 style="margin-top:0">Rules</h3>
<div class="row" style="gap:12px;flex-wrap:wrap;align-items:end">
<div><label>Rounding</label><select name="fx_rounding">@foreach($rounding as $k => $v)<option value="{{ $k }}" {{ $settings['fx_rounding'] === $k ? 'selected' : '' }}>{{ $v }}</option>@endforeach</select></div>
<div><label>Sales use this kind of rate</label><select name="fx_rate_kind">@foreach($kinds as $k => $v)<option value="{{ $k }}" {{ $settings['fx_rate_kind'] === $k ? 'selected' : '' }}>{{ $v }}</option>@endforeach</select></div>
<div><label>Move needing a note (%)</label><input type="number" name="fx_max_move_pct" min="1" max="100" style="width:90px" value="{{ $settings['fx_max_move_pct'] }}"></div>
<div><label>Time zone for rate times</label><input type="text" name="fx_timezone" value="{{ $settings['fx_timezone'] }}"></div>
<div><button class="btn">Save rules</button></div></div></form>
@endif
@endsection
