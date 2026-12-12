@extends('layouts.app')
@section('title', 'Marketing audience')
@section('content')
<h1>Marketing audience</h1>
<p class="sub">Members who have said yes to marketing on a channel, narrowed to the group you want to reach. Nobody who has not opted in, or who has opted out, is ever listed.</p>
<form method="get" class="card" style="max-width:900px">
<div class="row" style="gap:12px;flex-wrap:wrap;align-items:end">
<div><label>Channel</label><select name="channel">@foreach($channels as $k => $l)<option value="{{ $k }}" @selected(($q['channel'] ?? 'email') === $k)>{{ $l }}</option>@endforeach</select></div>
<div><label>Tier</label><select name="tier"><option value="">Any</option>@foreach($tiers as $t)<option @selected(($q['tier'] ?? '') === $t)>{{ $t }}</option>@endforeach</select></div>
<div><label>Guest category</label><select name="category"><option value="">Any</option>@foreach($cats as $c)<option value="{{ $c->code }}" @selected(($q['category'] ?? '') === $c->code)>{{ $c->name }}</option>@endforeach</select></div>
<div><label>Interest</label><select name="interest"><option value="">Any</option>@foreach($topics as $t)<option @selected(($q['interest'] ?? '') === $t)>{{ $t }}</option>@endforeach</select></div>
<div><label>Has bought at</label><select name="site_id"><option value="">Any place</option>@foreach($sites as $s)<option value="{{ $s->id }}" @selected((string)($q['site_id'] ?? '') === (string)$s->id)>{{ $s->name }}</option>@endforeach</select></div>
<div><label>Bought in the last (days)</label><input type="number" name="active_days" min="1" max="3650" value="{{ $q['active_days'] ?? '' }}" style="width:110px"></div>
<div><label>Not seen for (days)</label><input type="number" name="quiet_days" min="1" max="3650" value="{{ $q['quiet_days'] ?? '' }}" style="width:110px"></div>
</div>
<p style="margin-bottom:0"><button class="btn primary">Show audience</button> <a class="btn" href="{{ route('loyalty.audience.csv', $q) }}">Download CSV</a></p>
</form>
<div class="stats"><div class="stat"><b>{{ number_format($res['total']) }}</b><span>members you may contact</span></div></div>
@if($res['capped'])<div class="card err">Showing the first 5,000 members only. Narrow the filters.</div>@endif
<table class="nodt"><thead><tr><th>Member</th><th>Name</th><th>Tier</th><th>Contact</th></tr></thead><tbody>
@forelse($rows as $x)<tr><td>{{ $x['number'] }}</td><td>{{ $x['name'] }}</td><td>{{ $x['tier'] ?? '-' }}</td><td>{{ $x['contact'] }}</td></tr>@empty<tr><td colspan="4" class="muted">No members match.</td></tr>@endforelse
</tbody></table>
@if($res['total'] > 100)<p class="muted">The first 100 are shown. The CSV has everyone.</p>@endif
@endsection
