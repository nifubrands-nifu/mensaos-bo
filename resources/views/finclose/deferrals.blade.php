@extends('layouts.app')
@section('title', 'Accruals and prepayments')
@section('content')
<h1>Accruals and prepayments</h1>
<p class="sub">A prepayment (rent paid ahead, insurance) is charged to expense evenly over its months. An accrual (a cost incurred but not yet invoiced) is booked in its month and reversed automatically the month after. They post when you run them on the Month-end Close page.</p>
@if(session('ok'))<p class="ok">{{ session('ok') }}</p>@endif
@if($errors->any())<div class="card err">{{ $errors->first() }}</div>@endif
@if(auth()->user()->allows('accounting.post'))
<form method="post" action="{{ route('finclose.deferrals.save') }}" class="card">@csrf
<div class="row" style="gap:12px;flex-wrap:wrap;align-items:end">
<div><label>Kind</label><select name="kind"><option value="prepayment">Prepayment</option><option value="accrual">Accrual</option></select></div>
<div style="flex:1;min-width:200px"><label>Description</label><input name="description" maxlength="160" value="{{ old('description') }}" required></div>
<div><label>Amount</label><input name="total" value="{{ old('total') }}" required style="width:110px"></div>
<div><label>First month</label><input type="month" name="start_period" value="{{ old('start_period', now()->format('Y-m')) }}" required></div>
<div><label>Months (prepayments)</label><input type="number" name="months" min="1" max="120" value="{{ old('months', 12) }}" style="width:90px"></div>
<div><label>Branch</label><select name="site_id"><option value="">Head office</option>@foreach($sites as $s)<option value="{{ $s->id }}">{{ $s->name }}</option>@endforeach</select></div></div>
<div class="row mt" style="gap:12px;flex-wrap:wrap;align-items:end">
@foreach(['expense_account_id' => 'Expense account', 'balance_account_id' => 'Prepaid asset or accrued liability account'] as $f => $l)
<div><label>{{ $l }}</label><select name="{{ $f }}" required><option value=""></option>@foreach($accounts as $a)<option value="{{ $a->id }}" {{ (string) old($f) === (string) $a->id ? 'selected' : '' }}>{{ $a->code }} {{ $a->name }}</option>@endforeach</select></div>@endforeach
<div><button class="btn primary">Add schedule</button></div></div></form>
@endif
<div class="card"><table><thead><tr><th>Kind</th><th>Description</th><th class="r">Amount</th><th>From</th><th>Months</th><th>Status</th><th></th></tr></thead><tbody>
@foreach($rows as $d)<tr><td>{{ ucfirst($d->kind) }}</td><td>{{ $d->description }}</td><td class="r">{{ number_format($d->total_cents / 100, 2) }}</td><td>{{ $d->start_period }}</td><td>{{ $d->months }}</td><td>{{ ucfirst($d->status) }}</td>
<td>@if($d->status === 'active' && auth()->user()->allows('accounting.post'))<form method="post" action="{{ route('finclose.deferrals.cancel', $d) }}">@csrf<button class="btn">Cancel</button></form>@endif</td></tr>@endforeach</tbody></table>
@if($rows->isEmpty())<p class="muted">None yet.</p>@endif</div>
@endsection
