@extends('layouts.app')
@section('title', 'Kitchen routing')
@section('content')
<h1>Kitchen routing</h1>
<p class="sub">Where each item is made. The place decides the kitchen order ticket (KOT) printer, the station on the kitchen display, and the store its stock comes out of.</p>
@if($errors->any())<div class="alert err">{{ $errors->first() }}</div>@endif
@if(session('ok'))<div class="alert ok">{{ session('ok') }}</div>@endif
<div class="card"><h2>Production places</h2>
<table class="mt"><thead><tr><th>Code</th><th>Name</th><th class="right">Items</th><th></th></tr></thead><tbody>
@forelse($places as $p)<tr><td>{{ $p->code }}</td><td>{{ $p->name }}</td><td class="right">{{ $counts[$p->code] ?? 0 }}</td><td class="right"><a class="btn sm" href="{{ route('kitchen.routing', ['place' => $p->code]) }}">Show items</a></td></tr>
@empty<tr><td colspan="4" class="muted">No production place yet. Add one under configuration first.</td></tr>@endforelse
<tr><td>—</td><td>No place set</td><td class="right">{{ $counts['-'] ?? 0 }}</td><td class="right"><a class="btn sm" href="{{ route('kitchen.routing', ['place' => '-']) }}">Show items</a></td></tr></tbody></table>
@if(auth()->user()->allows('config.edit'))<p class="muted"><a href="{{ route('config.create', 'production_place') }}">New production place</a></p>@endif</div>
<div class="card"><form method="get" class="row" style="gap:8px"><input name="q" value="{{ $q }}" placeholder="Search items"><select name="place"><option value="">All places</option>@foreach($places as $p)<option value="{{ $p->code }}" @selected($only === $p->code)>{{ $p->name }}</option>@endforeach<option value="-" @selected($only === '-')>No place set</option></select><button class="btn">Filter</button></form></div>
<form method="post" action="{{ route('kitchen.routing.save') }}" class="card">@csrf
<p class="muted">{{ $total }} item{{ $total === 1 ? '' : 's' }}{{ $total > 400 ? ', first 400 shown. Narrow the search.' : '' }}</p>
@if(auth()->user()->allows('config.edit'))<div class="row" style="gap:8px;align-items:center;margin-bottom:8px"><span>Move ticked items to</span><select name="bulk_place"><option value="">—</option>@foreach($places as $p)<option value="{{ $p->code }}">{{ $p->name }}</option>@endforeach</select><button class="btn primary">Save</button></div>@endif
<table class="mt"><thead><tr><th></th><th>Item</th><th>Code</th><th>Place</th></tr></thead><tbody>
@foreach($items as $i)<tr><td><input type="checkbox" name="pick[]" value="{{ $i->code }}"></td><td>{{ $i->name }}</td><td>{{ $i->code }}</td><td><select name="place[{{ $i->code }}]">@if(empty($i->data['production_place']))<option value="">—</option>@endif @foreach($places as $p)<option value="{{ $p->code }}" @selected(($i->data['production_place'] ?? '') === $p->code)>{{ $p->name }}</option>@endforeach</select></td></tr>@endforeach</tbody></table>
</form>
@endsection
