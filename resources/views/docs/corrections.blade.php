@extends('layouts.app')
@section('title', 'Cost corrections')
@section('content')
<h1>Cost corrections</h1>
<p class="sub">Stock that left while the balance was empty or negative went out at a guess. Once a real cost exists, a correction records what those movements should have cost. Stock quantities are not changed; the figures are the extra (or lower) cost of sales to book.</p>
@if($errors->has('form'))<div class="card err">{{ $errors->first('form') }}</div>@endif
<div class="card"><h3 style="margin-top:0">Waiting ({{ count($pending) }})</h3>
@if($pending)<table><thead><tr><th>When</th><th>Site</th><th>Item</th><th class="n">Quantity</th><th class="n">Booked at</th><th class="n">Cost now</th></tr></thead><tbody>
@foreach($pending as $p)@php($l = $p['ledger'])<tr><td>{{ $l->created_at->format('Y-m-d H:i') }}</td><td>{{ $siteNames[$l->site_id] ?? '' }}</td><td>{{ $items[$l->stock_item_id] ?? '?' }}</td><td class="n">{{ abs($l->qty) + 0 }}</td><td class="n">{{ $l->unit_cost_cents === null ? 'no cost' : number_format($l->unit_cost_cents / 100, 2) }}</td><td class="n">{{ $p['now'] === null ? 'waiting for a receipt' : number_format($p['now'] / 100, 2) }}</td></tr>@endforeach</tbody></table>
@if($canRun)<form method="post" action="{{ route('docs.corrections.run') }}" class="mt">@csrf<button class="btn primary">Record corrections now</button></form>@endif
@else<p class="muted">Nothing is waiting.</p>@endif</div>
<div class="card"><h3 style="margin-top:0">Recorded</h3>
@if($history->isNotEmpty())<table><thead><tr><th>When</th><th>Item</th><th class="n">Quantity</th><th class="n">Was</th><th class="n">Now</th><th class="n">Cost of sales</th></tr></thead><tbody>
@foreach($history as $c)<tr><td>{{ $c->created_at->format('Y-m-d H:i') }}</td><td>{{ $items[$c->stock_item_id] ?? '?' }}</td><td class="n">{{ $c->qty + 0 }}</td><td class="n">{{ number_format($c->old_cost_cents / 100, 2) }}</td><td class="n">{{ number_format($c->new_cost_cents / 100, 2) }}</td><td class="n">{{ ($c->delta_cents >= 0 ? '+' : '').number_format($c->delta_cents / 100, 2) }}</td></tr>@endforeach</tbody></table>
@else<p class="muted">No corrections recorded yet.</p>@endif</div>
@endsection
