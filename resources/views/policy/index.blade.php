@extends('layouts.app')
@section('title', 'Consumption policy')
@section('content')
<h1>Consumption policy</h1>
<p class="sub">What happens when stock is issued to a storage. By default it stays in stock there until it is used or sold. For a storage whose stock is used up as it arrives (a cleaning cupboard, a staff canteen, a bar that is not counted), choose Expensed when issued: the stock leaves the main store and its cost goes straight to the expense account you pick. A policy for one stock group beats the storage's general one.</p>
@if($errors->any())<div class="card err">{{ $errors->first() }}</div>@endif
<form method="post" action="{{ route('policy.save') }}" class="card">@csrf<h3 style="margin-top:0">New policy</h3>
<div class="row" style="gap:12px;flex-wrap:wrap;align-items:end"><div><label>Issued to</label><select name="storage_id" required>@foreach($storages as $st)<option value="{{ $st->id }}">{{ $siteNames[$st->site_id] ?? '' }} · {{ $st->name }}</option>@endforeach</select></div>
<div><label>Stock group</label><select name="stock_group_id"><option value="">Every group</option>@foreach($groups as $id => $n)<option value="{{ $id }}">{{ $n }}</option>@endforeach</select></div>
<div><label>Treatment</label><select name="treatment">@foreach($treatments as $k => $l)<option value="{{ $k }}">{{ $l }}</option>@endforeach</select></div>
<div><label>Expense account (if expensed)</label><select name="expense_account_id"><option value="">–</option>@foreach($accounts as $a)<option value="{{ $a->id }}">{{ $a->code }} {{ $a->name }}</option>@endforeach</select></div></div>
<p class="mt"><button class="btn primary">Add policy</button></p></form>
<div class="card"><table><thead><tr><th>Storage</th><th>Group</th><th>Treatment</th><th></th></tr></thead><tbody>
@forelse($policies as $p)<tr><td>{{ $storageNames[$p->storage_id] ?? '' }} <small class="muted">{{ $siteNames[$p->site_id] ?? '' }}</small> @if(! $p->is_active)<span class="badge off">Off</span>@endif</td><td>{{ $p->stock_group_id ? ($groups[$p->stock_group_id] ?? '') : 'Every group' }}</td>
<td>{{ $treatments[$p->treatment] }}@if($p->expense_account_id): {{ $accountNames[$p->expense_account_id] ?? '' }}@endif</td>
<td><form method="post" action="{{ route('policy.toggle', $p->id) }}">@csrf<button class="btn small">{{ $p->is_active ? 'Turn off' : 'Turn on' }}</button></form></td></tr>
@empty<tr><td colspan="4" class="muted">No policies. All issued stock stays in stock at the storage it goes to.</td></tr>@endforelse</tbody></table></div>
@endsection
