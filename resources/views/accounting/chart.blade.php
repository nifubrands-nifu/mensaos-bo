@extends('layouts.app')
@section('title', 'Chart of accounts')
@section('content')
@php($m = fn($c) => number_format($c/100, 2))
<h1>Chart of accounts</h1>
<p class="sub">Accounts the business posts to. System accounts are used by the posting rules: they can be renamed and renumbered, not removed. Bank and expense-category accounts appear the first time something is posted to them.</p>
@if($errors->has('form'))<div class="card err">{{ $errors->first('form') }}</div>@endif
@if(auth()->user()->allows('accounting.manage'))
<form method="post" action="{{ route('accounting.chart.save') }}" class="card" style="max-width:900px">@csrf
@if($edit)<input type="hidden" name="id" value="{{ $edit->id }}">@endif
<h3 style="margin-top:0">{{ $edit ? 'Edit '.$edit->code : 'New account' }}</h3>
<div class="row" style="gap:12px;flex-wrap:wrap">
<div style="width:110px"><label>Code</label><input type="text" name="code" value="{{ old('code', $edit->code ?? '') }}" required></div>
<div style="flex:2;min-width:200px"><label>Name</label><input type="text" name="name" value="{{ old('name', $edit->name ?? '') }}" required></div>
<div style="width:140px"><label>Type</label><select name="type">@foreach($types as $k => $v)<option value="{{ $k }}" {{ old('type', $edit->type ?? 'expense') === $k ? 'selected' : '' }}>{{ $v }}</option>@endforeach</select></div>
<div style="width:170px"><label>Group</label><select name="class"><option value="">None</option>@foreach($classes as $k => $v)<option value="{{ $k }}" {{ old('class', $edit->class ?? '') === $k ? 'selected' : '' }}>{{ $v }}</option>@endforeach</select></div>
<div style="width:230px"><label>Cash-flow item</label><select name="cf_item_id"><option value="">None</option>@foreach($cf as $c)<option value="{{ $c->id }}" {{ (string) old('cf_item_id', $edit->cf_item_id ?? '') === (string) $c->id ? 'selected' : '' }}>{{ $c->name }}</option>@endforeach</select></div></div>
<label><input type="checkbox" name="is_active" value="1" {{ old('is_active', $edit->is_active ?? true) ? 'checked' : '' }}> Active</label>
<p class="mt"><button class="btn primary">Save account</button> @if($edit)<a class="btn" href="{{ route('accounting.chart') }}">Cancel</a>@endif</p></form>
@endif
<div class="card"><table><thead><tr><th>Code</th><th>Name</th><th>Type</th><th>Group</th><th class="n">Balance</th><th></th></tr></thead><tbody>
@foreach($accounts as $a)<tr><td>{{ $a->code }}</td><td>{{ $a->name }} @if($a->system_key)<span class="badge">System</span>@endif @unless($a->is_active)<span class="badge off">Off</span>@endunless</td><td>{{ $types[$a->type] }}</td><td>{{ $classes[$a->class] ?? '' }}</td><td class="n">{{ $m($bal[$a->id]) }}</td><td>@if(auth()->user()->allows('accounting.manage'))<a href="{{ route('accounting.chart', ['edit' => $a->id]) }}">Edit</a>@endif <a href="{{ route('accounting.report', ['type' => 'ledger', 'account' => $a->id]) }}">Ledger</a></td></tr>@endforeach</tbody></table></div>
@endsection
