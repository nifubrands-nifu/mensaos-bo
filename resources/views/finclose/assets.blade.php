@extends('layouts.app')
@section('title', 'Fixed assets')
@section('content')
<h1>Fixed assets</h1>
<p class="sub">Straight-line depreciation from the month of purchase to the residual value. The month's run (on the Month-end Close page) posts one journal per asset and cannot post the same asset and month twice.</p>
@if(session('ok'))<p class="ok">{{ session('ok') }}</p>@endif
@if($errors->any())<div class="card err">{{ $errors->first() }}</div>@endif
@if(auth()->user()->allows('accounting.manage'))
<form method="post" action="{{ route('finclose.assets.save') }}" class="card">@csrf
<div class="row" style="gap:12px;flex-wrap:wrap;align-items:end">
<div><label>Tag</label><input name="tag" maxlength="30" value="{{ old('tag') }}" required style="width:110px"></div>
<div style="flex:1;min-width:180px"><label>Name</label><input name="name" value="{{ old('name') }}" required></div>
<div><label>Branch</label><select name="site_id"><option value="">Head office</option>@foreach($sites as $s)<option value="{{ $s->id }}">{{ $s->name }}</option>@endforeach</select></div>
<div><label>Bought on</label><input type="date" name="acquired_on" value="{{ old('acquired_on') }}" required></div>
<div><label>Cost</label><input name="cost" value="{{ old('cost') }}" required style="width:110px"></div>
<div><label>Residual value</label><input name="residual" value="{{ old('residual', '0') }}" style="width:100px"></div>
<div><label>Life (months)</label><input type="number" name="life_months" min="1" max="600" value="{{ old('life_months', 60) }}" style="width:90px"></div></div>
<div class="row mt" style="gap:12px;flex-wrap:wrap;align-items:end">
@foreach(['asset_account_id' => 'Asset account', 'accum_account_id' => 'Accumulated depreciation account', 'expense_account_id' => 'Depreciation expense account'] as $f => $l)
<div><label>{{ $l }}</label><select name="{{ $f }}" required><option value=""></option>@foreach($accounts as $a)<option value="{{ $a->id }}" {{ (string) old($f) === (string) $a->id ? 'selected' : '' }}>{{ $a->code }} {{ $a->name }}</option>@endforeach</select></div>@endforeach
<div><button class="btn primary">Add asset</button></div></div></form>
@endif
<div class="card"><table><thead><tr><th>Tag</th><th>Asset</th><th>Bought</th><th class="r">Cost</th><th class="r">Depreciated</th><th class="r">Book value</th><th>Status</th><th></th></tr></thead><tbody>
@foreach($assets as $a)@php($done = (int) \DB::table('depreciation_runs')->where('fixed_asset_id', $a->id)->sum('amount_cents'))<tr><td>{{ $a->tag }}</td><td>{{ $a->name }}</td><td>{{ substr((string) $a->acquired_on, 0, 10) }}</td><td class="r">{{ number_format($a->cost_cents / 100, 2) }}</td><td class="r">{{ number_format($done / 100, 2) }}</td><td class="r">{{ number_format(($a->cost_cents - $done) / 100, 2) }}</td><td>{{ ucfirst($a->status) }}</td>
<td>@if($a->status === 'active' && auth()->user()->allows('accounting.manage'))<form method="post" action="{{ route('finclose.assets.dispose', $a) }}" onsubmit="return confirm('Stop depreciating this asset?')">@csrf<input type="hidden" name="date" value="{{ now()->toDateString() }}"><button class="btn">Dispose</button></form>@endif</td></tr>@endforeach</tbody></table>
@if($assets->isEmpty())<p class="muted">No assets yet.</p>@endif</div>
@endsection
