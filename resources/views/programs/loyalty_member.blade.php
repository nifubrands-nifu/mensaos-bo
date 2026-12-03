@extends('layouts.app')
@section('title', 'Loyalty member')
@section('content')
<h1>{{ $customer->display_name ?? '' }} <span class="muted" style="font-size:.6em">{{ $customer->number ?? '' }}</span></h1>
<p class="sub">{{ ucfirst($la->status) }} · member since {{ $la->enrolled_on->toDateString() }} · <strong>{{ $balance }} points</strong>@if($rule) (worth {{ number_format($balance * $rule->redeem_value_cents / 100, 2) }})@endif · tier {{ $tier['name'] ?? 'none' }}</p>
@if($errors->has('form'))<div class="card err">{{ $errors->first('form') }}</div>@endif
@if($can && $la->status !== 'closed')
<div class="row" style="gap:12px;flex-wrap:wrap;align-items:flex-start">
<form method="post" action="{{ route('programs.loyalty.redeem', $la) }}" class="card" style="flex:1;min-width:260px">@csrf<h3 style="margin-top:0">Redeem</h3><input type="hidden" name="key" value="{{ \Illuminate\Support\Str::uuid() }}"><label>Points</label><input type="number" name="points" min="1" required><label>Order reference</label><input type="text" name="order_ref" maxlength="40"><p class="mt"><button class="btn primary">Redeem</button></p></form>
<form method="post" action="{{ route('programs.loyalty.adjust', $la) }}" class="card" style="flex:1;min-width:260px">@csrf<h3 style="margin-top:0">Add or remove points</h3><label>Points (+ or −)</label><input type="text" name="points" required><label>Reason</label><input type="text" name="reason" maxlength="255" required><label><input type="checkbox" name="bonus" value="1"> Count as a bonus</label><p class="mt"><button class="btn">Save</button></p></form>
<form method="post" action="{{ route('programs.loyalty.status', $la) }}" class="card" style="flex:1;min-width:260px">@csrf<h3 style="margin-top:0">Status</h3><select name="status">@foreach($statuses as $k => $v)@if($k !== $la->status)<option value="{{ $k }}">{{ $v }}</option>@endif @endforeach</select><label>Reason</label><input type="text" name="reason" maxlength="255" required><p class="mt"><button class="btn">Change</button></p><p class="muted">Closing needs zero points.</p></form></div>
@endif
<div class="card"><table><thead><tr><th>When</th><th>Type</th><th class="n">Points</th><th>Expires</th><th>Note</th><th></th></tr></thead><tbody>
@foreach($rows as $e)<tr><td>{{ substr((string) $e->created_at, 0, 16) }}</td><td>{{ $e->type }}</td><td class="n">{{ $e->points }}</td><td>{{ $e->expires_on ? substr((string) $e->expires_on, 0, 10) : '' }}</td><td>{{ $e->reason ?? $e->reference }}</td>
<td>@if($can && ! $e->sale_id && ! in_array($e->type, ['reversal', 'expire']) && ! in_array($e->id, $reversed))<form method="post" action="{{ route('programs.loyalty.reverse', $e->id) }}" style="display:flex;gap:4px">@csrf<input type="text" name="reason" placeholder="Reason" required style="width:120px"><button class="btn">Reverse</button></form>@endif</td></tr>@endforeach</tbody></table>
@if($rows->isEmpty())<p class="muted">Nothing yet.</p>@endif</div>
@endsection
