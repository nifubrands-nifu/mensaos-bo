@extends('layouts.app')
@section('title', 'Settlement #'.$i->id)
@section('content')
@php($m = fn($c) => number_format($c/100, 2))
<h1>Settlement #{{ $i->id }} · {{ $i->provider }}</h1>
<p class="sub">{{ $site->name }} · settles POS payment type "{{ $i->pos_tender }}" · imported {{ $i->created_at?->format('Y-m-d H:i') }}@if($i->file_name) · {{ $i->file_name }}@endif</p>
<div class="grid" style="margin-bottom:14px">
 <div class="card stat"><span>Gross settled (net of refunds and chargebacks)</span><b>{{ $m($totals['gross']) }}</b><span>fees {{ $m($totals['fees']) }}</span></div>
 <div class="card stat"><span>Net to the bank</span><b>{{ $m($totals['net']) }}</b></div>
 <div class="card stat"><span>Matched</span><b>{{ $totals['matched'] }}</b><span>{{ $totals['accepted'] }} accepted by hand</span></div>
 <div class="card stat"><span>Need a look</span><b>{{ $totals['exceptions'] }}</b>@if($totals['exceptions'] && $u->allows('finance.manage'))<form method="post" action="{{ route('settlements.rematch', $i) }}">@csrf<button class="btn">Try matching again</button></form>@endif</div>
</div>
<form method="get" class="card"><label>Show</label><select name="status" onchange="this.form.submit()" style="max-width:220px"><option value="">All lines</option>@foreach(['exception' => 'Need a look', 'matched' => 'Matched', 'accepted' => 'Accepted'] as $k => $v)<option value="{{ $k }}" {{ $status === $k ? 'selected' : '' }}>{{ $v }}</option>@endforeach</select></form>
<div class="card"><table class="nodt"><thead><tr><th>Reference</th><th>Kind</th><th class="n">Gross</th><th class="n">Fee</th><th class="n">Net</th><th>Authorised</th><th>Settled</th><th>Status</th><th>POS payment</th></tr></thead><tbody>
@foreach($rows as $t)<tr><td>{{ $t->provider_ref }}</td><td>{{ $t->kind }}</td><td class="n">{{ $m($t->gross_cents) }}</td><td class="n">{{ $m($t->fee_cents) }}</td><td class="n">{{ $m($t->net_cents) }}</td><td>{{ $t->authorized_at?->format('Y-m-d H:i') }}</td><td>{{ $t->settled_on?->toDateString() }}</td>
<td>@if($t->status === 'matched')<span class="badge ok">Matched</span>@elseif($t->status === 'accepted')<span class="badge">Accepted</span>@else<span class="badge warn">Open</span>@endif</td>
<td>@if($t->sale_payment_id)#{{ $t->sale_payment_id }} ({{ str_replace('_', ' ', $t->match_basis) }})@endif</td></tr>
@if($t->status === 'exception' || $t->resolution_note)<tr><td colspan="9" class="muted" style="padding-left:24px">{{ $t->exception_reason }}{{ $t->resolution_note ? ' Accepted: '.$t->resolution_note : '' }}
@if($t->status === 'exception')
 @if($u->allows('finance.manage'))<form method="post" action="{{ route('settlements.link', $t) }}" class="inline" style="margin-left:10px">@csrf<input type="number" name="payment" placeholder="POS payment #" style="width:130px;display:inline-block"> <button class="btn">Link</button></form>@endif
 @if($u->allows('finance.approve'))<form method="post" action="{{ route('settlements.accept', $t) }}" class="inline" style="margin-left:10px">@csrf<input type="text" name="note" placeholder="Why accept it" required style="width:200px;display:inline-block"> <button class="btn">Accept</button></form>@endif
@endif</td></tr>@endif
@endforeach</tbody></table>
@if($rows->isEmpty())<p class="muted">No lines.</p>@endif</div>
<p><a class="btn" href="{{ route('settlements.index') }}">Back to settlements</a></p>
@endsection
