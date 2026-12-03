@extends('layouts.app')
@section('title', 'Tolerance rules')
@section('content')
<h1>Tolerance rules</h1>
<p class="sub">How much stock loss is allowed in a month before it is a problem. A rule allows a percentage of what was used, a percentage of what was bought, or a fixed amount. The allowance is cumulative through the month. Loss over it is amber up to the multiple you set and red beyond. A charge-back to someone who has not been told the rule is refused.</p>
@if($errors->any())<div class="card err">{{ $errors->first() }}</div>@endif
<form method="post" action="{{ route('tolerance.save') }}" class="card">@csrf<h3 style="margin-top:0">New rule</h3>
<div class="row" style="gap:12px;flex-wrap:wrap;align-items:end"><div><label>Name</label><input name="name" required maxlength="80"></div>
<div><label>Site</label><select name="site_id">@foreach($sites as $s)<option value="{{ $s->id }}">{{ $s->name }}</option>@endforeach</select></div>
<div><label>Applies to</label><select name="scope"><option value="site">Every storage of the site</option><option value="storage">One storage</option></select></div>
<div><label>Storage (if one)</label><select name="storage_id"><option value="">–</option>@foreach($storages as $st)<option value="{{ $st->id }}">{{ $siteNames[$st->site_id] ?? '' }} · {{ $st->name }}</option>@endforeach</select></div>
<div><label>Allowance based on</label><select name="basis">@foreach($bases as $k => $l)<option value="{{ $k }}">{{ $l }}</option>@endforeach</select></div>
<div><label>Allowed (% or amount)</label><input type="number" name="allowed" step="0.01" min="0" required size="8"></div>
<div><label>Amber up to (x allowance)</label><input type="number" name="amber_multiple" step="0.1" min="1" value="2" size="6"></div>
<div><label>From</label><input type="date" name="effective_from" value="{{ now()->toDateString() }}"></div></div>
<p class="mt"><button class="btn primary">Add rule</button></p></form>
<div class="card"><table><thead><tr><th>Rule</th><th>Applies to</th><th>Allowance</th><th>From</th><th>Told the rule</th><th></th></tr></thead><tbody>
@forelse($rules as $x)<tr><td>{{ $x->name }} @if(! $x->is_active)<span class="badge off">Off</span>@endif<br><small class="muted">{{ $siteNames[$x->site_id] ?? '' }}</small></td><td>{{ $x->scope === 'storage' ? ($storageNames[$x->storage_id] ?? '') : 'Every storage' }}</td>
<td>{{ $bases[$x->basis] }}: {{ $x->allowed + 0 }}{{ $x->basis === 'value_cap' ? '' : '%' }}<br><small class="muted">amber up to {{ $x->amber_multiple + 0 }}x</small></td><td>{{ $x->effective_from->format('j M Y') }}</td>
<td>{{ ($acks[$x->id] ?? collect())->map(fn ($a) => $names[$a->employee_id] ?? '')->implode(', ') ?: 'Nobody yet' }}
<details><summary class="btn small">Record</summary><form method="post" action="{{ route('tolerance.ack', $x->id) }}" style="margin-top:6px;min-width:220px">@csrf<select name="employee_ids[]" multiple size="5">@foreach($employees as $e)<option value="{{ $e->id }}">{{ $e->display_name }}</option>@endforeach</select><div style="margin-top:6px"><button class="btn">They have been told</button></div></form></details></td>
<td><form method="post" action="{{ route('tolerance.toggle', $x->id) }}">@csrf<button class="btn small">{{ $x->is_active ? 'Turn off' : 'Turn on' }}</button></form></td></tr>
@empty<tr><td colspan="6" class="muted">No rules yet. Without one, every shortage in a storage that has custodians must be decided.</td></tr>@endforelse</tbody></table></div>
@endsection
