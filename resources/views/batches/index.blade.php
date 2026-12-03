@extends('layouts.app')
@section('title', 'Batches and expiry')
@section('content')
<h1>Batches and expiry</h1>
<p class="sub">Items kept in batches go out oldest expiry first. A batch that arrived too warm is held until someone releases it, and held stock is the last to be used. Items warn {{ $warn }} days before they expire (setting <code>expiry_warning_days</code>).</p>
@if($errors->any())<div class="card err">{{ $errors->first() }}</div>@endif
<form method="get" class="card row" style="gap:12px;align-items:end"><div><label>Show</label><select name="show">@foreach(['expiring' => 'Expiring soon or expired', 'expired' => 'Expired', 'held' => 'Held', 'all' => 'All batches'] as $k => $l)<option value="{{ $k }}" {{ $show === $k ? 'selected' : '' }}>{{ $l }}</option>@endforeach</select></div>
<div><label>Site</label><select name="site"><option value="">All</option>@foreach($sites as $s)<option value="{{ $s->id }}" {{ $siteId === $s->id ? 'selected' : '' }}>{{ $s->name }}</option>@endforeach</select></div><div><button class="btn">Show</button></div></form>
<div class="card"><table><thead><tr><th>Item</th><th>Storage</th><th>Batch</th><th>Expires</th><th class="n">Left</th><th>Status</th><th></th></tr></thead><tbody>
@forelse($batches as $b)@php($days = $b->expiry_date ? (int) now()->startOfDay()->diffInDays($b->expiry_date->startOfDay(), false) : null)<tr>
<td>{{ $items[$b->stock_item_id]->name ?? '' }}</td><td>{{ $storageNames[$b->storage_id] ?? '' }} <small class="muted">{{ $siteNames[$b->site_id] ?? '' }}</small></td><td>{{ $b->batch_no }}@if($b->temperature_c !== null)<br><small class="muted">arrived at {{ $b->temperature_c + 0 }} °C</small>@endif</td>
<td>@if($b->expiry_date){{ $b->expiry_date->format('j M Y') }} <span class="chip {{ $days < 0 ? 'st-red' : ($days <= $warn ? 'st-yellow' : 'st-green') }}">{{ $days < 0 ? 'expired '.abs($days).' d ago' : ($days === 0 ? 'today' : $days.' d') }}</span>@else<span class="muted">none</span>@endif</td>
<td class="n">{{ $b->qty_left + 0 }} {{ $items[$b->stock_item_id]->unit ?? '' }}</td><td>{{ $b->status === 'quarantined' ? 'Held' : 'Ok' }}@if($b->note)<br><small class="muted">{{ $b->note }}</small>@endif</td>
<td>@foreach([$b->status === 'quarantined' ? 'release' : 'hold'] + ($canAdjust ? [1 => 'writeoff'] : []) as $a)<form method="post" action="{{ route('batches.act', [$b->id, $a]) }}" style="display:inline-block;margin:2px 0">@csrf<input name="reason" placeholder="Reason" required size="12"> <button class="btn small">{{ ['release' => 'Release', 'hold' => 'Hold', 'writeoff' => 'Write off'][$a] }}</button></form><br>@endforeach</td></tr>
@empty<tr><td colspan="7" class="muted">Nothing here.</td></tr>@endforelse</tbody></table></div>
@endsection
