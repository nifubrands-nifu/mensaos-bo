@extends('layouts.app')
@section('title', 'Reprocess sales')
@section('content')
@php($m = fn($c) => number_format($c/100, 2))
<h1>Reprocess sales by till shift</h1>
<p class="sub">Move closed sales (with their payments) to another till shift of the same site, for example when a bill was rung under the wrong cashier. Amounts never change. Preview first; every move is logged with your reason.</p>
<form method="get" action="{{ route('sales.reprocess') }}" class="card"><div class="row" style="gap:12px;flex-wrap:wrap;align-items:end">
<div><label>Site</label><select name="site" onchange="this.form.submit()">@foreach($sites as $s)<option value="{{ $s->id }}" {{ $s->id === $siteId ? 'selected' : '' }}>{{ $s->name }}</option>@endforeach</select></div>
<div><label>Current shift</label><select name="shift"><option value="">Any</option>@foreach($shifts as $sh)<option value="{{ $sh['id'] }}" {{ (string)($f['shift'] ?? '') === (string)$sh['id'] ? 'selected' : '' }}>{{ $sh['label'] }}</option>@endforeach</select></div>
<div><label>From</label><input type="date" name="from" value="{{ $f['from'] ?? '' }}"></div><div><label>To</label><input type="date" name="to" value="{{ $f['to'] ?? '' }}"></div>
<div><label>Order #</label><input type="text" name="order" value="{{ $f['order'] ?? '' }}" size="8"></div><div><label>Waiter</label><input type="text" name="waiter" value="{{ $f['waiter'] ?? '' }}"></div>
<div><button class="btn">Search</button></div></div></form>
@if($results !== null)
<form method="post" action="{{ route('sales.reprocess') }}" class="card">@csrf
<input type="hidden" name="site" value="{{ $siteId }}"><input type="hidden" name="key" value="{{ $key }}">
@foreach(['shift','from','to','order','waiter'] as $k)<input type="hidden" name="{{ $k }}" value="{{ $f[$k] ?? '' }}">@endforeach
<table class="nodt"><tr><th></th><th>Order</th><th>Closed</th><th>Waiter</th><th>Shift</th><th class="n">Total</th><th></th></tr>
@forelse($results as $s)<tr><td><input type="checkbox" name="sales[]" value="{{ $s['id'] }}" {{ in_array($s['id'], array_map('intval', (array) ($f['sales'] ?? []))) ? 'checked' : '' }}></td><td>#{{ $s['order'] }}</td><td>{{ $s['closed_at'] }}</td><td>{{ $s['waiter'] }}</td><td>#{{ $s['shift'] }}</td><td class="n">{{ $m($s['total_cents']) }}</td><td>@if($s['moved'])<span class="badge warn">Moved before</span>@endif</td></tr>
@empty<tr><td colspan="7" class="muted">No closed sales match. Showing at most {{ \App\Services\ShiftReprocessService::MAX }}.</td></tr>@endforelse</table>
@if($results)
<div class="row mt" style="gap:12px;flex-wrap:wrap;align-items:end"><div><label>Move to shift</label><select name="to_shift">@foreach($shifts as $sh)<option value="{{ $sh['id'] }}" {{ (string)($f['to_shift'] ?? '') === (string)$sh['id'] ? 'selected' : '' }}>{{ $sh['label'] }}</option>@endforeach</select></div>
<div style="flex:1;min-width:240px"><label>Reason</label><input type="text" name="reason" value="{{ $f['reason'] ?? '' }}" style="width:100%" placeholder="Why these sales belong to that shift"></div></div>
@if($preview)
<div class="flash {{ $preview['closed_target'] ? 'bad' : 'ok' }} mt"><b>Preview:</b> {{ $preview['sales'] }} sale(s) would move. @if($preview['closed_target'])The target shift is already closed: its cash figures here change, but the count the cashier made does not. @endif
<table class="nodt mt"><tr><th>Shift</th><th class="n">Sales</th><th class="n">Sales total</th><th class="n">Cash</th><th class="n">Other tenders</th></tr>
@foreach($preview['shifts'] as $p)<tr><td>#{{ $p['shift'] }}</td><td class="n">{{ $p['sales'] > 0 ? '+' : '' }}{{ $p['sales'] }}</td><td class="n">{{ $p['sales_cents'] > 0 ? '+' : '' }}{{ $m($p['sales_cents']) }}</td><td class="n">{{ $p['cash_cents'] > 0 ? '+' : '' }}{{ $m($p['cash_cents']) }}</td><td class="n">{{ $p['other_cents'] > 0 ? '+' : '' }}{{ $m($p['other_cents']) }}</td></tr>@endforeach</table>
@foreach($preview['skipped'] as $sk)<div class="muted">{{ $sk }}</div>@endforeach</div>@endif
<p class="mt"><button class="btn" name="do" value="preview">Preview</button> @if($canApply)<button class="btn primary" formaction="{{ route('sales.reprocess.apply') }}" onclick="return confirm('Move the chosen sales to the selected shift?')">Apply</button>@else<span class="muted">You may preview but not apply.</span>@endif</p>
@endif
</form>@endif
@endsection
