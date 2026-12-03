@extends('layouts.app')
@section('title', 'Online orders')
@section('content')
<h1>Online orders</h1>
<p class="sub">Orders guests placed on your websites. The till takes each one within seconds and prints it to the kitchen; the status here follows the till.</p>
<div style="display:flex;gap:6px;flex-wrap:wrap;margin-bottom:14px"><a class="btn sm" href="{{ route('online.index') }}">Websites</a><a class="btn sm primary" href="{{ route('online.orders') }}">All</a>@foreach(['new' => 'Waiting for the till', 'accepted' => 'Taken', 'preparing' => 'Preparing', 'ready' => 'Ready', 'out' => 'Out for delivery', 'completed' => 'Done', 'cancelled' => 'Cancelled'] as $k => $l)<a class="btn sm" href="{{ route('online.orders', ['status' => $k]) }}">{{ $l }}</a>@endforeach</div>
@if(session('ok'))<p class="ok">{{ session('ok') }}</p>@endif @if($errors->any())<p class="err">{{ $errors->first() }}</p>@endif
<div class="card">@if($orders->isEmpty())<p class="muted">No orders yet.</p>@else<table class="nodt"><tr><th>Order</th><th>For</th><th>Items</th><th class="n">Total</th><th>Payment</th><th>Status</th><th></th></tr>
@foreach($orders as $o)<tr><td><b>{{ $o->number }}</b><br><span class="muted">{{ $o->created_at->diffForHumans() }} · {{ $o->website->name }}</span></td>
<td>{{ ['delivery' => 'Delivery', 'pickup' => 'Collection', 'dine_in' => 'Table '.$o->table_label][$o->mode] }}<br><span class="muted">{{ data_get($o->customer, 'name') }} {{ data_get($o->customer, 'phone') }}@if($o->mode === 'delivery') · {{ data_get($o->address, 'street') }}@endif</span></td>
<td class="muted">{{ collect($o->lines)->map(fn ($l) => $l['qty'].'× '.$l['name'].($l['size'] ? ' ('.$l['size'].')' : ''))->join(', ') }}</td><td class="n">{{ number_format($o->total_cents / 100, 2) }}@if($o->discount_cents > 0)<br><span class="muted">saved {{ number_format($o->discount_cents / 100, 2) }}@if(data_get($o->loyalty, 'redeem_points')) · {{ data_get($o->loyalty, 'redeem_points') }} pts @endif</span>@endif @if($o->customer_id)<br><a class="muted" href="{{ route('customers.show', $o->customer_id) }}">member</a>@endif</td>
<td>{{ \App\Models\Website::PAYMENTS[$o->payment_method] ? explode(' (', \App\Models\Website::PAYMENTS[$o->payment_method])[0] : $o->payment_method }}<br><span class="badge {{ $o->payment_status === 'paid' ? '' : 'off' }}">{{ $o->payment_status }}</span></td>
<td><span class="badge">{{ $o->status }}</span></td><td>@if($canEdit && ! $o->pos_pulled_at && ! in_array($o->status, ['cancelled', 'completed']))<form method="post" action="{{ route('online.order.status', $o) }}" onsubmit="return confirm('Cancel this order?')">@csrf<input type="hidden" name="status" value="cancelled"><button class="btn sm">Cancel</button></form>@endif</td></tr>@endforeach</table>@endif</div>
@endsection
