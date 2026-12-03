@extends('layouts.app')
@section('title', 'Production orders')
@section('content')
@php $m = fn ($c) => $c === null ? '—' : number_format($c / 100, 2); $open = $batches->whereIn('status', ['planned', 'requisitioned', 'in_progress']); @endphp
<div class="hr">
<div class="hr-head"><div><h1>Production orders</h1>
<p class="sub">Plan a batch from a recipe, requisition the ingredients, add labour and overheads while it runs, record losses, and finish it: the goods enter stock at what the batch really cost.</p></div>
<div class="hr-tools"><form method="get"><select name="site" onchange="this.form.submit()"><option value="">All sites</option>@foreach($sites as $s)<option value="{{ $s->id }}" {{ $site === $s->id ? 'selected' : '' }}>{{ $s->name }}</option>@endforeach</select>
<select name="status" onchange="this.form.submit()"><option value="">Any status</option>@foreach(['planned', 'requisitioned', 'in_progress', 'completed', 'cancelled'] as $x)<option value="{{ $x }}" {{ $status === $x ? 'selected' : '' }}>{{ ucfirst(str_replace('_', ' ', $x)) }}</option>@endforeach</select></form>
@if($canMake)<a class="btn cta" href="#new">+ New production order</a>@endif</div></div>
@if(session('ok'))<p class="ok">{{ session('ok') }}</p>@endif
@if($errors->has('form'))<div class="card err">{{ $errors->first('form') }}</div>@endif
@include('production._nav')
<div class="stats">
<div class="stat"><small>Open orders</small><b>{{ $wip['rows']->count() }}</b><em>planned, issued or cooking</em></div>
<div class="stat"><small>Work in progress</small><b>{{ $m($wip['total_cents']) }}</b><em>materials, labour and overhead so far</em></div>
<div class="stat"><small>Completed (shown)</small><b>{{ $batches->where('status', 'completed')->count() }}</b></div>
<div class="stat"><small>Made, value</small><b>{{ $m($batches->where('status', 'completed')->sum('total_cents')) }}</b><em>actual cost</em></div></div>
<div class="rows">
<div class="rowcard head" style="grid-template-columns:1fr 2fr 1fr 1fr 1fr 1fr auto"><span>Order</span><span>Product</span><span>Planned</span><span>Made</span><span>Unit cost</span><span>Status</span><span></span></div>
@forelse($batches as $b)
@php $pill = ['planned' => 'draft', 'requisitioned' => 'info', 'in_progress' => 'warn', 'completed' => 'ok', 'cancelled' => 'bad'][$b->status]; @endphp
<div class="rowcard" style="grid-template-columns:1fr 2fr 1fr 1fr 1fr 1fr auto">
<div class="t"><b>{{ $b->number }}</b><small>{{ $siteNames[$b->site_id] ?? '' }}{{ $b->planned_for ? ' · '.$b->planned_for->format('d M') : '' }}</small></div>
<div>{{ $items[$b->stock_item_id] ?? '' }}</div><div>{{ $b->planned_qty + 0 }}</div><div>{{ $b->actual_qty === null ? '—' : $b->actual_qty + 0 }}</div><div>{{ $b->unit_cost_cents === null ? '—' : $m($b->unit_cost_cents) }}</div>
<div><span class="st {{ $pill }}">{{ ucfirst(str_replace('_', ' ', $b->status)) }}</span></div><div><a class="btn small" href="{{ route('batches.show', $b) }}">Open</a></div></div>
@empty<div class="card muted">No production orders yet.</div>@endforelse
</div>

@if($canMake)
<div class="card" id="new"><h3 style="margin-top:0">New production order</h3>
@if($semis->isEmpty())<p class="muted">No semi-finished item has a production recipe yet. Mark an item "Semi-finished product" and give it a recipe under Recipes.</p>@else
<form method="post" action="{{ route('batches.create') }}"><div class="grid2">@csrf
<div><label>Site</label><select name="site_id" id="bsite">@foreach($sites as $s)<option value="{{ $s->id }}">{{ $s->name }}</option>@endforeach</select></div>
<div><label>Product</label><select name="stock_item_id">@foreach($semis as $i)<option value="{{ $i->id }}">{{ $i->name }} ({{ $i->unit }})</option>@endforeach</select></div>
<div><label>Quantity to make</label><input type="number" step="0.001" min="0.001" name="planned_qty" required></div>
<div><label>Planned for</label><input type="date" name="planned_for"></div>
<div><label>Ingredients come from</label><select name="storage_id"><option value="">Site's default storage</option>@foreach($storages as $st)<option value="{{ $st->id }}" data-site="{{ $st->site_id }}">{{ $st->name }}</option>@endforeach</select></div>
<div><label>Finished goods go to</label><select name="target_storage_id"><option value="">Site's default storage</option>@foreach($storages as $st)<option value="{{ $st->id }}" data-site="{{ $st->site_id }}">{{ $st->name }}</option>@endforeach</select></div>
<div class="full"><label>Note</label><input type="text" name="note" maxlength="255"></div></div>
<p class="mt"><button class="btn primary">Plan the batch</button></p></form>@endif</div>
@endif

@if($canRates)
<div class="card"><h3 style="margin-top:0">Standing rates</h3><p class="muted">Used when a batch completes: labour entries without a rate take the hourly rate, and the overheads below are added to every batch. Amounts in cents.</p>
<form method="post" action="{{ route('batches.rates') }}" class="row" style="gap:10px;flex-wrap:wrap;align-items:flex-end">@csrf
<div><label>Labour per hour</label><input type="number" step="0.01" min="0" name="labour" value="{{ $rates['labour'] + 0 }}"></div>
<div><label>Overhead (% of materials)</label><input type="number" step="0.01" min="0" name="overhead_pct" value="{{ $rates['overhead_pct'] + 0 }}"></div>
<div><label>Overhead per labour hour</label><input type="number" step="0.01" min="0" name="overhead_per_hour" value="{{ $rates['overhead_per_hour'] + 0 }}"></div>
<div><label>Yield tolerance (%)</label><input type="number" step="0.1" min="0" max="100" name="tolerance" value="{{ $rates['tolerance'] + 0 }}"></div>
<div><button class="btn">Save</button></div></form></div>
@endif
</div>
<script>
(function () {
  var site = document.getElementById('bsite'); if (!site) return;
  function f() { document.querySelectorAll('select[name=storage_id] option[data-site], select[name=target_storage_id] option[data-site]').forEach(function (o) { var ok = o.dataset.site === site.value; o.hidden = !ok; o.disabled = !ok; }); document.querySelectorAll('select[name=storage_id], select[name=target_storage_id]').forEach(function (s) { s.value = ''; }); }
  site.addEventListener('change', f); f();
})();
</script>
@endsection
