@extends('layouts.app')
@section('title', 'Cash-flow items')
@section('content')
<h1>Cash-flow items</h1>
<p class="sub">The lines of the cash flow statement. Each ledger account can point to one; cash that moves against an account without one shows as “Not classified”.</p>
@if($errors->has('form'))<div class="card err">{{ $errors->first('form') }}</div>@endif
@if(auth()->user()->allows('accounting.manage'))
<form method="post" action="{{ route('accounting.cf.save') }}" class="card" style="max-width:800px">@csrf
@if($edit)<input type="hidden" name="id" value="{{ $edit->id }}">@endif
<h3 style="margin-top:0">{{ $edit ? 'Edit '.$edit->code : 'New item' }}</h3>
<div class="row" style="gap:12px;flex-wrap:wrap">
<div style="width:140px"><label>Code</label><input type="text" name="code" value="{{ old('code', $edit->code ?? '') }}" required></div>
<div style="flex:2;min-width:220px"><label>Name</label><input type="text" name="name" value="{{ old('name', $edit->name ?? '') }}" required></div>
<div style="width:160px"><label>Section</label><select name="section">@foreach($sections as $k => $v)<option value="{{ $k }}" {{ old('section', $edit->section ?? 'operating') === $k ? 'selected' : '' }}>{{ $v }}</option>@endforeach</select></div></div>
<label><input type="checkbox" name="is_active" value="1" {{ old('is_active', $edit->is_active ?? true) ? 'checked' : '' }}> Active</label>
<p class="mt"><button class="btn primary">Save</button> @if($edit)<a class="btn" href="{{ route('accounting.cf') }}">Cancel</a>@endif</p></form>
@endif
<div class="card"><table><thead><tr><th>Code</th><th>Name</th><th>Section</th><th class="n">Accounts</th><th></th></tr></thead><tbody>
@foreach($items as $i)<tr><td>{{ $i->code }}</td><td>{{ $i->name }} @unless($i->is_active)<span class="badge off">Off</span>@endunless</td><td>{{ $sections[$i->section] }}</td><td class="n">{{ $used[$i->id] ?? 0 }}</td><td>@if(auth()->user()->allows('accounting.manage'))<a href="{{ route('accounting.cf', ['edit' => $i->id]) }}">Edit</a>@endif</td></tr>@endforeach</tbody></table></div>
@endsection
