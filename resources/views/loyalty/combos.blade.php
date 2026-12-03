@extends('layouts.app')
@section('title', 'Combos')
@section('content')
<h1>Combos</h1>
<p class="sub">A combo sells a set of items for one package price. At the till the engine finds how many combos an order holds without using the same item twice, filling each group with the dearest matching items so the guest saves the most. A combo that would not save money is skipped. Each edit is a new version.</p>
@if(session('ok'))<div class="card ok">{{ session('ok') }}</div>@endif @if($errors->has('form'))<div class="card err">{{ $errors->first('form') }}</div>@endif
<div class="card"><table class="nodt"><thead><tr><th>Code</th><th>Name</th><th>Status</th><th class="n">Price</th><th>Groups</th><th class="n">Sold</th><th class="n">Saved</th><th></th></tr></thead><tbody>
@foreach($combos as $c)@php($g = json_decode($c->groups, true))<tr><td>{{ $c->code }}</td><td>{{ $c->name }} <span class="muted">v{{ $c->version }}</span>@if($c->auto) <span class="muted">· automatic</span>@endif</td><td>{{ ucfirst($c->status) }}</td><td class="n">{{ number_format($c->price_cents/100,2) }}</td>
<td>{{ collect($g)->map(fn($x) => $x['qty'].' × '.$x['name'])->implode(' + ') }}</td><td class="n">{{ $runs[$c->id]->n ?? 0 }}</td><td class="n">{{ number_format(($runs[$c->id]->saved ?? 0)/100,2) }}</td>
<td>@if($can)<form method="post" action="{{ route('loyalty.combos.status', $c->id) }}">@csrf @if($c->status==='active')<button class="btn" name="status" value="paused">Pause</button>@else<button class="btn" name="status" value="active">Switch on</button>@endif <button class="btn" name="status" value="archived">Archive</button></form>@endif</td></tr>@endforeach</tbody></table>
@if($combos->isEmpty())<p class="muted">No combos yet.</p>@endif</div>
@if($can)<form method="post" action="{{ route('loyalty.combos.save') }}" class="card" style="max-width:900px">@csrf<h3 style="margin-top:0">New combo</h3>
<div class="row" style="gap:12px;flex-wrap:wrap"><div><label>Code</label><input name="code" required maxlength="30" style="width:130px"></div><div style="flex:1"><label>Name</label><input name="name" required maxlength="100"></div><div><label>Package price</label><input name="price" required style="width:110px"></div><div><label>Most per order</label><input name="max_per_order" value="1" style="width:80px"></div><div><label>Priority</label><input name="priority" value="100" style="width:80px"></div></div>
<p class="muted">Groups: each group is "this many items from this list". Leave unused groups empty.</p>
@for($i = 0; $i < 4; $i++)<div class="row" style="gap:8px;flex-wrap:wrap;margin:4px 0"><input name="groups[{{ $i }}][name]" placeholder="Group name (e.g. Burger)" style="width:170px"><input name="groups[{{ $i }}][skus]" placeholder="Item codes (comma)" style="flex:1"><input name="groups[{{ $i }}][categories]" placeholder="Menu categories (comma)" style="flex:1"><input name="groups[{{ $i }}][qty]" value="1" style="width:60px"></div>@endfor
<div class="row" style="gap:12px;flex-wrap:wrap"><div><label>Starts on</label><input type="date" name="starts_on"></div><div><label>Ends on</label><input type="date" name="ends_on"></div><div><label>Order types (comma, empty = all)</label><input name="order_types"></div>
<div><label>Chain</label><select name="chain_id"><option value="">Whole business</option>@foreach($chains as $id => $n)<option value="{{ $id }}">{{ $n }}</option>@endforeach</select></div></div>
<label>Stores (none ticked = all)</label><div>@foreach($sites as $s)<label style="margin-right:14px"><input type="checkbox" name="site_ids[]" value="{{ $s->id }}"> {{ $s->name }}</label>@endforeach</div>
<p><label><input type="checkbox" name="auto" value="1"> Automatic: the till may apply it without identifying a guest</label></p><button class="btn primary">Save as draft</button></form>@endif
@endsection
