@extends('layouts.app')
@section('title', 'Production')
@section('content')
<h1>Production, cooking and cutting</h1>
<p class="sub">For cutting a carcass or fish into several items with templates, yield and cost shares, use <a href="{{ route('apportion.index') }}">Apportionment</a>. Documents that turn stock into other stock. Each posts at once, moves the cost along (ingredients leave at their average cost; what is made comes in at the total cost), and can be voided with a reason while what it made is still there.</p>
@if($errors->has('form'))<div class="card err">{{ $errors->first('form') }}</div>@endif
@if($canPost)
@php($siteOpts = $sites->map(fn($s) => '<option value="'.$s->id.'">'.e($s->name).'</option>')->implode(''))
@php($storOpts = $storages->map(fn($s) => '<option value="'.$s->id.'">'.e($s->name.' ('.$sites->firstWhere('id', $s->site_id)?->code.')').'</option>')->implode(''))
@php($stockOpts = $stock->map(fn($s) => '<option value="'.$s->id.'">'.e($s->name.' ('.$s->code.', '.$s->unit.')').'</option>')->implode(''))
<div class="card"><h3 style="margin-top:0">Make a batch from its recipe</h3>
<form method="post" action="{{ route('production.make') }}">@csrf<input type="hidden" name="token" value="{{ $token }}"><div class="row" style="gap:12px;flex-wrap:wrap;align-items:end">
<div><label>Site</label><select name="site_id">{!! $siteOpts !!}</select></div><div><label>Product goes into (blank = main)</label><select name="storage_id"><option value="">Main</option>{!! $storOpts !!}</select></div><div><label>Ingredients come from (blank = the same)</label><select name="source_storage_id"><option value="">Same storage</option>{!! $storOpts !!}</select></div>
<div><label>Semi-finished item</label><select name="stock_item_id">@foreach($stock->where('item_type', 'semi_finished') as $s)<option value="{{ $s->id }}">{{ $s->name }} ({{ $s->unit }})</option>@endforeach</select></div>
<div><label>Quantity made</label><input type="number" step="0.001" min="0.001" name="qty" required size="8"></div><div style="flex:1;min-width:160px"><label>Note</label><input type="text" name="note" maxlength="255"></div><div><button class="btn primary">Post</button></div></div></form></div>
<div class="card"><h3 style="margin-top:0">Cooking or cutting one item into others</h3>
<form method="post" action="{{ route('production.convert') }}">@csrf<input type="hidden" name="token" value="{{ $token }}">
<div class="row" style="gap:12px;flex-wrap:wrap;align-items:end"><div><label>Kind</label><select name="kind"><option value="cooking">Cooking (one result, measured)</option><option value="apportion">Apportion / butchery (several results)</option></select></div>
<div><label>Site</label><select name="site_id">{!! $siteOpts !!}</select></div><div><label>Storage</label><select name="storage_id"><option value="">Main</option>{!! $storOpts !!}</select></div>
<div><label>Starting item</label><select name="from_item_id">{!! $stockOpts !!}</select></div><div><label>Quantity used</label><input type="number" step="0.001" min="0.001" name="qty_in" required size="8"></div>
<div><label>Split the cost</label><select name="basis"><option value="weight">By quantity</option><option value="share">By the shares below</option></select></div></div>
<table class="nodt mt"><tr><th>Result</th><th>Quantity</th><th>Cost share % (shares only)</th></tr>
@for($n = 0; $n < 5; $n++)<tr><td><select name="out[{{ $n }}][stock_item_id]"><option value="">–</option>{!! $stockOpts !!}</select></td><td><input type="number" step="0.001" min="0" name="out[{{ $n }}][qty]" size="8"></td><td><input type="number" step="0.01" min="0" max="100" name="out[{{ $n }}][share]" size="6"></td></tr>@endfor</table>
<div class="row mt" style="gap:12px;align-items:end"><div style="flex:1"><label>Note</label><input type="text" name="note" maxlength="255"></div><div><button class="btn primary">Post</button></div></div></form></div>
<div class="card"><h3 style="margin-top:0">Substitution</h3><p class="muted">The recipe called for one item; another was used. The replacement leaves stock, and the Usage report shows both.</p>
<form method="post" action="{{ route('production.substitute') }}">@csrf<div class="row" style="gap:12px;flex-wrap:wrap;align-items:end">
<div><label>Site</label><select name="site_id">{!! $siteOpts !!}</select></div><div><label>Storage</label><select name="storage_id"><option value="">Main</option>{!! $storOpts !!}</select></div>
<div><label>Recipe called for</label><select name="original_item_id">{!! $stockOpts !!}</select></div><div><label>Quantity</label><input type="number" step="0.001" min="0.001" name="original_qty" required size="7"></div>
<div><label>Used instead</label><select name="substitute_item_id">{!! $stockOpts !!}</select></div><div><label>Quantity</label><input type="number" step="0.001" min="0.001" name="substitute_qty" required size="7"></div>
<div style="flex:1;min-width:160px"><label>Reason</label><input type="text" name="reason" maxlength="255" required></div><div><button class="btn primary">Record</button></div></div></form></div>
@endif
<div class="card"><form method="get" class="row" style="gap:12px;align-items:end"><div><label>Site</label><select name="site"><option value="">All my sites</option>@foreach($sites as $s)<option value="{{ $s->id }}" {{ $siteId === $s->id ? 'selected' : '' }}>{{ $s->name }}</option>@endforeach</select></div><div><button class="btn">Show</button></div></form>
<table class="mt"><thead><tr><th>No.</th><th>Kind</th><th>When</th><th>Used</th><th>Made</th><th>Status</th><th></th></tr></thead><tbody>
@foreach($docs as $d)<tr><td>{{ $d->number }}</td><td>{{ ucfirst($d->kind) }}</td><td>{{ $d->created_at->format('Y-m-d H:i') }}</td>
<td>{{ $d->lines->where('direction', 'in')->map(fn($l) => ($items[$l->stock_item_id] ?? '?').' '.($l->qty + 0))->implode(', ') }}</td>
<td>{{ $d->lines->where('direction', 'out')->map(fn($l) => ($items[$l->stock_item_id] ?? '?').' '.($l->qty + 0).($l->unit_cost_cents !== null ? ' @ '.number_format($l->unit_cost_cents / 100, 2) : ''))->implode(', ') }}</td>
<td>{{ $d->status === 'voided' ? 'Voided: '.$d->void_reason : 'Posted' }}</td>
<td>@if($canPost && $d->status === 'posted')<form method="post" action="{{ route('production.void', $d) }}" class="row" style="gap:6px">@csrf<input type="text" name="reason" placeholder="Reason" required maxlength="255" size="14"><button class="btn">Void</button></form>@endif</td></tr>@endforeach</tbody></table>
@if($docs->isEmpty())<p class="muted">Nothing posted yet.</p>@endif</div>
@endsection
