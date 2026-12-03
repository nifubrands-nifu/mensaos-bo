@extends('layouts.app')
@section('title', 'Smart Ops')
@section('content')
<h1>Smart Ops</h1>
<p class="sub">An Owner app plugin: tables and occupancy, waiters, open bills, guests and the sensitive things people do on the till (voids, reprints, refunds, discounts, no-sales). The tills send it every 30 seconds and when it happens.</p>
@if($errors->any())<div class="flash bad">{{ $errors->first() }}</div>@endif
<form method="post" action="{{ route('smartops.save') }}" class="card">@csrf<h2>Plugin</h2>
<label><input type="checkbox" name="enabled" value="1" @checked($cfg['enabled']) @disabled(!$can)> Show Smart Ops in the Owner app</label>
<div class="row"><div><label>A till counts as not reporting after (minutes)</label><input type="number" name="stale_minutes" value="{{ $cfg['stale_minutes'] }}" min="1" max="60" @disabled(!$can)></div>
<div><label>A bill counts as open too long after (minutes)</label><input type="number" name="long_open_minutes" value="{{ $cfg['long_open_minutes'] }}" min="15" max="1440" @disabled(!$can)></div></div>
<label>Leave these out of the owner's lists</label><div class="row">@foreach($kinds as $k => $l)<label style="font-weight:400"><input type="checkbox" name="hide_kinds[]" value="{{ $k }}" @checked(in_array($k, $cfg['hide_kinds'])) @disabled(!$can)> {{ $l }}</label>@endforeach</div>
@if($can)<p class="mt"><button class="btn primary">Save</button></p>@endif</form>
@foreach($live as $s)<div class="card"><h2>{{ $s['site']['name'] }} <span class="badge {{ $s['available'] && !$s['stale'] ? 'ok' : 'bad' }}">{{ !$s['available'] ? 'nothing received yet' : ($s['stale'] ? 'not reporting' : 'live') }}</span></h2>
@if($s['available'])@php($k = $s['kpis'])<p>{{ $k['open_bills'] }} open bills · {{ $k['guests'] }} guests · {{ $k['tables_occupied'] }}/{{ $k['tables_total'] }} tables ({{ $k['occupancy_pct'] }}%) · {{ $k['waiters_active'] }} waiters · {{ $k['voids_today'] }} voids today · last update {{ $s['age_seconds'] }} s ago</p>@endif</div>@endforeach
<div class="card"><h2>Sensitive operations · last 7 days</h2><table><thead><tr><th>When</th><th>What</th><th>Where</th><th>By</th><th>Authorised by</th><th>Reason</th><th>Amount</th></tr></thead><tbody>
@forelse($ev['events'] as $e)<tr><td>{{ $e['at'] }}</td><td><span class="badge {{ ['high'=>'bad','medium'=>'warn'][$e['severity']] ?? '' }}">{{ $e['title'] }}</span></td><td>{{ $e['place'] }} @if($e['order'])<span class="muted">#{{ $e['order'] }}</span>@endif</td><td>{{ $e['actor'] }}</td><td>{{ $e['authorised_by'] }}</td><td>{{ $e['reason'] }}</td><td>{{ $e['amount_cents'] !== null ? number_format($e['amount_cents']/100, 2) : '' }}</td></tr>
@empty<tr><td colspan="7" class="muted">Nothing yet.</td></tr>@endforelse</tbody></table></div>
@endsection
