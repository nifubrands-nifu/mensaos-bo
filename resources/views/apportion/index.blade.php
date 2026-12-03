@extends('layouts.app')
@section('title', 'Apportionment')
@section('content')
<h1>Apportionment</h1>
<p class="sub">Cutting one item into several, and sharing what it cost across what came out. A cutting plan says what a cut is expected to give. A run takes the item from one storage (say the kitchen) and puts the results into another (the commissary). The cost is shared by weight, by market value or by shares. Main results and by-products carry cost; waste carries none, so the results always add up to the whole input cost. Each run shows its yield and how far every result was from what was expected.</p>
@if($errors->any())<div class="card err">{{ $errors->first() }}</div>@endif
@php($m = fn ($c) => number_format($c / 100, 2))
@php($stockOpts = $stock->map(fn($s) => '<option value="'.$s->id.'">'.e($s->name.' ('.$s->unit.')').'</option>')->implode(''))
@if($canPost)
<div class="card"><h3 style="margin-top:0">Cutting plans</h3>
<table class="nodt"><thead><tr><th>Plan</th><th>Cuts</th><th>Cost shared</th><th>Expected per 1 unit</th><th></th></tr></thead><tbody>
@forelse($templates as $t)<tr><td>{{ $t->name }} @if(! $t->is_active)<span class="badge off">Off</span>@endif</td><td>{{ $items[$t->stock_item_id] ?? '' }}</td><td>{{ $bases[$t->basis] }}</td>
<td>@foreach($t->lines as $l){{ ['main' => '', 'byproduct' => 'by-product ', 'waste' => 'waste '][$l->kind] }}{{ $l->kind === 'waste' ? $l->label : ($items[$l->stock_item_id] ?? '') }} {{ $l->expected_per_unit + 0 }}@if(! $loop->last), @endif @endforeach</td>
<td><a class="btn small" href="{{ route('apportion.index', ['template' => $t->id]) }}#run">Run</a> <form method="post" action="{{ route('apportion.toggle', $t->id) }}" style="display:inline">@csrf<button class="btn small">{{ $t->is_active ? 'Turn off' : 'Turn on' }}</button></form></td></tr>
@empty<tr><td colspan="5" class="muted">No cutting plans yet.</td></tr>@endforelse</tbody></table></div>
<div class="card"><h3 style="margin-top:0">New cutting plan</h3>
<form method="post" action="{{ route('apportion.save') }}">@csrf
<div class="row" style="gap:12px;flex-wrap:wrap;align-items:end"><div><label>Name</label><input name="name" required maxlength="80"></div><div><label>Item that is cut</label><select name="stock_item_id">{!! $stockOpts !!}</select></div>
<div><label>Share the cost</label><select name="basis">@foreach($bases as $k => $l)<option value="{{ $k }}">{{ $l }}</option>@endforeach</select></div><div style="flex:1"><label>Note</label><input name="note" maxlength="255"></div></div>
<table class="nodt mt"><tr><th>Kind</th><th>Result (not for waste)</th><th>Waste name</th><th>Expected per 1 unit cut</th><th>Cost share % (shares)</th><th>Market value per unit (value)</th></tr>
@for($n = 0; $n < 8; $n++)<tr><td><select name="lines[{{ $n }}][kind]"><option value="main">Main</option><option value="byproduct">By-product</option><option value="waste">Waste</option></select></td><td><select name="lines[{{ $n }}][stock_item_id]"><option value="">–</option>{!! $stockOpts !!}</select></td>
<td><input name="lines[{{ $n }}][label]" maxlength="80" size="12"></td><td><input type="number" step="0.0001" min="0" name="lines[{{ $n }}][expected]" size="8"></td><td><input type="number" step="0.01" min="0" max="100" name="lines[{{ $n }}][share]" size="6"></td><td><input type="number" step="0.01" min="0" name="lines[{{ $n }}][value]" size="8"></td></tr>@endfor</table>
<p class="mt"><button class="btn primary">Save plan</button></p></form></div>
@if($pick)
<div class="card" id="run"><h3 style="margin-top:0">Run: {{ $pick->name }}</h3>
<form method="post" action="{{ route('apportion.run', $pick->id) }}">@csrf<input type="hidden" name="token" value="{{ $token }}">
<div class="row" style="gap:12px;flex-wrap:wrap;align-items:end"><div><label>Site</label><select name="site_id">@foreach($sites as $s)<option value="{{ $s->id }}">{{ $s->name }}</option>@endforeach</select></div>
<div><label>Taken from (blank = main store)</label><select name="source_storage_id"><option value="">Main</option>@foreach($storages as $st)<option value="{{ $st->id }}">{{ $st->name }}</option>@endforeach</select></div>
<div><label>Results go into (blank = main store)</label><select name="storage_id"><option value="">Main</option>@foreach($storages as $st)<option value="{{ $st->id }}">{{ $st->name }}</option>@endforeach</select></div>
<div><label>{{ $items[$pick->stock_item_id] ?? '' }} cut ({{ $units[$pick->stock_item_id] ?? '' }})</label><input type="number" step="0.001" min="0.001" name="qty_in" required size="8"></div></div>
<table class="nodt mt"><tr><th>What came out</th><th>Expected per 1 cut</th><th>Actual quantity</th></tr>
@foreach($pick->lines as $l)<tr><td>{{ $l->kind === 'waste' ? 'Waste: '.$l->label : ($l->kind === 'byproduct' ? 'By-product: ' : '').($items[$l->stock_item_id] ?? '') }}</td><td class="n">{{ $l->expected_per_unit + 0 }}</td><td><input type="number" step="0.001" min="0" name="actual[{{ $l->id }}]" size="8"></td></tr>@endforeach</table>
<div class="row mt" style="gap:12px;align-items:end"><div style="flex:1"><label>Note</label><input name="note" maxlength="255"></div><div><button class="btn primary">Post run</button></div></div></form></div>
@endif
@endif
<div class="card"><h3 style="margin-top:0">Recent runs</h3>
<table><thead><tr><th>No.</th><th>When</th><th>Cut</th><th class="n">Yield</th><th>Results against expected</th><th>Status</th></tr></thead><tbody>
@forelse($runs as $o)@php($v = $variance[$o->id])<tr><td>{{ $o->number }}</td><td>{{ $o->created_at->format('j M Y H:i') }}</td><td>{{ $o->lines->where('direction', 'in')->map(fn ($l) => ($items[$l->stock_item_id] ?? '').' '.($l->qty + 0))->implode(', ') }}</td>
<td class="n">{{ $v['yield'] === null ? '–' : $v['yield'].'%' }}</td>
<td>@foreach($v['rows'] as $x){{ $x['kind'] === 'waste' ? 'waste '.$x['label'] : ($items[$x['item_id']] ?? '') }} {{ $x['actual'] + 0 }}@if($x['expected'] !== null) of {{ $x['expected'] + 0 }} @if($x['variance_pct'] !== null)<span class="chip {{ abs($x['variance_pct']) > 10 ? 'st-yellow' : 'st-green' }}">{{ ($x['variance_pct'] > 0 ? '+' : '').$x['variance_pct'] }}%</span>@endif @endif<br>@endforeach</td>
<td>{{ $o->status === 'voided' ? 'Voided: '.$o->void_reason : 'Posted' }}@if($canPost && $o->status === 'posted')<form method="post" action="{{ route('production.void', $o) }}" style="margin-top:4px">@csrf<input name="reason" placeholder="Reason" required size="12"> <button class="btn small">Void</button></form>@endif</td></tr>
@empty<tr><td colspan="6" class="muted">No runs yet.</td></tr>@endforelse</tbody></table></div>
@endsection
