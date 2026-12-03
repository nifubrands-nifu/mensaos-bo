@extends('layouts.app')
@section('title', $r->number)
@section('content')
@php($local = $r->starts_at->copy()->setTimezone($tz))
<h1>{{ $r->number }} · {{ $r->guest_name }}</h1>
<p class="sub"><span class="badge {{ in_array($r->status, ['confirmed', 'seated', 'completed']) ? 'ok' : ($r->status === 'requested' ? 'warn' : 'off') }}">{{ \App\Services\BookingService::STATUSES[$r->status] }}</span> · {{ $r->party_size }} guests · {{ $local->format('D d M Y H:i') }} ({{ $tz }}) · {{ $r->duration_min }} min · {{ $site->name }}@if($r->table_label) · table {{ $r->table_label }}@endif @if($customer) · <a href="{{ route('customers.show', $customer) }}">{{ $customer->display_name }}</a>@endif</p>
@if(session('ok'))<div class="card ok">{{ session('ok') }}</div>@endif
@if($errors->has('form'))<div class="card err">{{ $errors->first('form') }}</div>@endif
@if($r->cancel_reason)<div class="card">Cancelled: {{ $r->cancel_reason }}</div>@endif
@if($can && count($next))
<div class="card"><h3 style="margin-top:0">Move it on</h3>@foreach($next as $to)
<form method="post" action="{{ route('bq.reservation.move', $r) }}" class="row" style="gap:8px;flex-wrap:wrap;align-items:end;margin-bottom:8px">@csrf<input type="hidden" name="to" value="{{ $to }}">
@if($to === 'seated')@if($tables->isNotEmpty())<select name="table_id" style="width:auto"><option value="">Table…</option>@foreach($tables as $t)<option value="{{ $t->id }}" {{ $r->table_id === $t->id ? 'selected' : '' }}>{{ $t->label }} ({{ $t->seats }})</option>@endforeach</select><label class="check" style="width:auto"><input type="checkbox" name="force" value="1" style="width:auto"> push together</label>@else<input type="text" name="table" placeholder="Table" maxlength="30">@endif @endif
@if($to === 'cancelled')<input type="text" name="reason" placeholder="Reason" required maxlength="255">@endif
<button class="btn {{ $to === 'cancelled' ? '' : 'primary' }}">{{ ['confirmed' => 'Approve', 'seated' => 'Seat', 'completed' => 'Complete', 'cancelled' => 'Cancel', 'no_show' => 'No-show'][$to] }}</button></form>@endforeach</div>
@endif
@if($can && $tables->isNotEmpty() && in_array($r->status, ['requested', 'confirmed', 'seated']))
<div class="card"><h3 style="margin-top:0">Table</h3><form method="post" action="{{ route('bq.reservation.table', $r) }}" class="row" style="gap:8px;flex-wrap:wrap;align-items:end">@csrf
<select name="table_id" style="width:auto"><option value="">No table</option>@foreach($tables as $t)<option value="{{ $t->id }}" {{ $r->table_id === $t->id ? 'selected' : '' }}>{{ $t->label }} ({{ $t->seats }} seats)</option>@endforeach</select>
<label class="check" style="width:auto"><input type="checkbox" name="force" value="1" style="width:auto"> Push tables together</label><button class="btn">Save table</button></form></div>
@endif
@if($can && in_array($r->status, ['requested', 'confirmed']))
<form method="post" action="{{ route('bq.reservation.update', $r) }}" class="card" style="max-width:1000px">@csrf<h3 style="margin-top:0">Change</h3>
<div class="row" style="gap:12px;flex-wrap:wrap">
<div style="width:200px"><label>Venue</label><select name="venue_id"><option value="">No venue</option>@foreach($venues as $v)<option value="{{ $v->id }}" {{ $r->venue_id === $v->id ? 'selected' : '' }}>{{ $v->name }} ({{ $v->seated_capacity }})</option>@endforeach</select></div>
<div style="width:200px"><label>Guest name</label><input type="text" name="guest_name" value="{{ $r->guest_name }}" maxlength="100"></div>
<div style="width:150px"><label>Phone</label><input type="text" name="phone" value="{{ $r->phone }}"></div>
<div style="width:170px"><label>Customer number</label><input type="text" name="customer" value="{{ $customer?->number }}"></div>
<div style="width:80px"><label>Guests</label><input type="number" name="party_size" value="{{ $r->party_size }}" min="1"></div>
<div style="width:150px"><label>Date</label><input type="date" name="date" value="{{ $local->format('Y-m-d') }}"></div>
<div style="width:110px"><label>Time</label><input type="time" name="time" value="{{ $local->format('H:i') }}"></div>
<div style="width:100px"><label>Minutes</label><input type="number" name="duration_min" value="{{ $r->duration_min }}"></div>
<div style="flex:1;min-width:220px"><label>Notes</label><input type="text" name="notes" value="{{ $r->notes }}" maxlength="255"></div></div>
<input type="hidden" name="site_id" value="{{ $r->site_id }}"><p class="mt"><button class="btn">Save</button></p></form>
@else
<div class="card"><p>{{ $r->notes }}</p>@if($r->phone)<p class="muted">{{ $r->phone }}</p>@endif</div>
@endif
@if($r->deposit_status !== 'none' || $ledger->count())
<div class="card" style="max-width:1000px"><h3 style="margin-top:0">Deposit</h3>
<p><span class="badge {{ in_array($r->deposit_status, ['paid', 'refunded', 'waived']) ? 'ok' : ($r->deposit_status === 'due' || $r->deposit_status === 'refund_due' ? 'warn' : 'off') }}">{{ \App\Services\ReservationDeposits::STATUSES[$r->deposit_status] ?? $r->deposit_status }}</span>
 Asked {{ number_format($r->deposit_cents / 100, 2) }} · held {{ number_format($held / 100, 2) }}@if($r->deposit_due_at && $r->deposit_status === 'due') · pay by {{ $r->deposit_due_at->copy()->setTimezone($tz)->format('D d M H:i') }}@endif</p>
@if($r->deposit_terms)<p class="muted">Rule "{{ $r->deposit_terms['rule'] ?? '' }}": @if(($r->deposit_terms['policy'] ?? '') === 'always')always refundable @elseif(($r->deposit_terms['policy'] ?? '') === 'never')not refundable @else refundable until {{ \Illuminate\Support\Carbon::parse($r->deposit_terms['refund_by'])->setTimezone($tz)->format('D d M H:i') }}@endif</p>@endif
@if($ledger->count())<table><thead><tr><th>When</th><th>Entry</th><th>Amount</th><th>How</th><th>Note</th></tr></thead><tbody>@foreach($ledger as $l)<tr><td>{{ $l->created_at->setTimezone($tz)->format('d M H:i') }}</td><td>{{ ucfirst($l->type) }}</td><td>{{ number_format($l->amount_cents / 100, 2) }}</td><td>{{ \App\Services\ReservationDeposits::METHODS[$l->method] ?? '' }} {{ $l->reference }}</td><td>{{ $l->reason }}</td></tr>@endforeach</tbody></table>@endif
@if($canMoney)
@if(in_array($r->status, ['requested', 'confirmed', 'seated']) && in_array($r->deposit_status, ['due', 'paid']))
<form method="post" action="{{ route('bq.deposit.act', [$r, 'receive']) }}" class="row" style="gap:8px;flex-wrap:wrap;align-items:end;margin-top:8px">@csrf<input type="hidden" name="request_key" value="{{ \Illuminate\Support\Str::uuid() }}">
<input type="text" name="amount" placeholder="Amount received" required style="width:130px"><select name="method">@foreach(\App\Services\ReservationDeposits::METHODS as $k => $l)<option value="{{ $k }}">{{ $l }}</option>@endforeach</select><input type="text" name="reference" placeholder="Reference (not for cash)" maxlength="100"><button class="btn primary">Record payment</button></form>@endif
@if($r->deposit_status === 'due' && in_array($r->status, ['requested', 'confirmed']))
<form method="post" action="{{ route('bq.deposit.act', [$r, 'waive']) }}" class="row" style="gap:8px;margin-top:8px">@csrf<input type="text" name="reason" placeholder="Why no deposit is needed" required maxlength="255"><button class="btn">Waive</button></form>@endif
@if($held > 0 && in_array($r->deposit_status, ['paid', 'refund_due', 'forfeited']))
<form method="post" action="{{ route('bq.deposit.act', [$r, 'refund']) }}" class="row" style="gap:8px;flex-wrap:wrap;align-items:end;margin-top:8px">@csrf<input type="hidden" name="request_key" value="{{ \Illuminate\Support\Str::uuid() }}">
<input type="text" name="amount" placeholder="Refund (blank = all {{ number_format($held / 100, 2) }})" style="width:190px"><select name="method">@foreach(\App\Services\ReservationDeposits::METHODS as $k => $l)<option value="{{ $k }}">{{ $l }}</option>@endforeach</select><input type="text" name="reference" placeholder="Reference (not for cash)"><input type="text" name="reason" placeholder="Reason" required><button class="btn">Record refund</button></form>@endif
@if($held > 0 && in_array($r->deposit_status, ['paid', 'refund_due']))
<form method="post" action="{{ route('bq.deposit.act', [$r, 'forfeit']) }}" class="row" style="gap:8px;margin-top:8px">@csrf<input type="text" name="reason" placeholder="Why the house keeps it" required><button class="btn">Keep deposit</button></form>@endif
@endif</div>
@endif
@if($can && $r->source === 'online' || $messages->count())
<div class="card" style="max-width:1000px"><h3 style="margin-top:0">Guest messages</h3>
@if($can)<form method="post" action="{{ route('bq.message.send', $r) }}" class="row" style="gap:8px;flex-wrap:wrap;align-items:end">@csrf<select name="kind">@foreach(\App\Services\GuestMessageService::KINDS as $k => $l)<option value="{{ $k }}">{{ $l }}</option>@endforeach</select>@foreach(\App\Services\GuestMessageService::CHANNELS as $k => $l)<label class="check" style="width:auto"><input type="checkbox" name="channels[]" value="{{ $k }}"> {{ $l }}</label>@endforeach<button class="btn">Send</button></form>@endif
@if($messages->count())<table style="margin-top:8px"><tbody>@foreach($messages as $m)<tr><td>{{ $m->created_at->setTimezone($tz)->format('d M H:i') }}</td><td>{{ \App\Services\GuestMessageService::CHANNELS[$m->channel] ?? $m->channel }}</td><td>{{ \App\Services\GuestMessageService::KINDS[$m->kind] ?? ucfirst($m->kind) }}</td><td>{{ $m->status }}</td></tr>@endforeach</tbody></table>@endif</div>
@endif
<p><a href="{{ route('bq.reservations') }}">‹ All reservations</a></p>
@endsection
