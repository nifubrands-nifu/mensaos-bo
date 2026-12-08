@extends('layouts.app')
@section('title', 'Sold out items')
@section('content')
<h1>Sold out items</h1>
<p class="sub">Switch off what an outlet cannot prepare right now. Guests still see the item, marked <b>Sold out</b>, but cannot order it. Whatever the till has fully run out of is added here automatically, within a minute, and comes back by itself when the till clears it.</p>
<div style="display:flex;gap:6px;flex-wrap:wrap;margin-bottom:14px"><a class="btn sm" href="{{ route('online.index') }}">Websites</a><a class="btn sm primary" href="{{ route('online.stock') }}">Sold out</a></div>
@if(session('ok'))<p class="ok">{{ session('ok') }}</p>@endif
@if($webs->isEmpty())<div class="card"><p class="muted">No ordering website yet. Add one first.</p></div>
@else
<form method="get" class="card" style="display:flex;gap:10px;align-items:end;flex-wrap:wrap"><div><label for="w">Website</label><select id="w" name="w" onchange="this.form.submit()">@foreach($webs as $x)<option value="{{ $x->id }}" @selected($x->id === $w->id)>{{ $x->name }} · {{ $x->site->name }}</option>@endforeach</select></div></form>
@foreach($menu['categories'] as $c)
<div class="card"><h3 style="margin-top:0">{{ $c['name'] }}</h3>
<table class="nodt">@foreach($c['items'] as $i)
@php($set = $rows->get($i['sku'], collect()))
@php($bo = $set->firstWhere('source', 'bo'))
@php($pos = $set->firstWhere('source', 'pos'))
<tr><td><b>{{ $i['name'] }}</b>@if($pos) <span class="badge off">Out at the till</span>@endif @if($bo) <span class="badge off">Sold out</span>@if($bo->note) <span class="muted">{{ $bo->note }}</span>@endif @endif</td>
<td style="text-align:right">
@if($bo)<form method="post" action="{{ route('online.stock.toggle') }}" style="display:inline">@csrf<input type="hidden" name="website" value="{{ $w->id }}"><input type="hidden" name="sku" value="{{ $i['sku'] }}"><input type="hidden" name="back" value="1"><button class="btn sm" type="submit">Back on the menu</button></form>
@elseif(! $pos)<form method="post" action="{{ route('online.stock.toggle') }}" style="display:inline-flex;gap:6px">@csrf<input type="hidden" name="website" value="{{ $w->id }}"><input type="hidden" name="sku" value="{{ $i['sku'] }}"><input name="note" maxlength="120" placeholder="Reason (optional)" style="width:180px"><button class="btn sm" type="submit">Mark sold out</button></form>
@else<span class="muted small">Clear it on the till</span>@endif</td></tr>@endforeach</table></div>
@endforeach
@if($menu['count'] === 0)<div class="card"><p class="muted">This website has no items on its menu.</p></div>@endif
@endif
@endsection
