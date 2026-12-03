@extends('layouts.app')
@section('title', 'Gift cards')
@section('content')
<h1>Gift cards</h1>
<p class="sub">Money held on cards is owed to the holders: <strong>{{ number_format($owed / 100, 2) }}</strong> in total. A card sold here (or at a till through activation) must not also be rung up as a sale item.</p>
@if($errors->has('form'))<div class="card err">{{ $errors->first('form') }}</div>@endif
@if($can)
<form method="post" action="{{ route('programs.card.activate') }}" class="card" style="max-width:900px">@csrf<h3 style="margin-top:0">Sell a card</h3>
<div class="row" style="gap:12px;flex-wrap:wrap"><div style="width:130px"><label>Amount</label><input type="text" name="amount" required value="{{ old('amount') }}"></div>
<div style="width:160px"><label>Paid by</label><input type="text" name="tender" required maxlength="30" value="{{ old('tender', 'cash') }}"></div>
<div style="width:200px"><label>Card number (blank = new)</label><input type="text" name="number" value="{{ old('number') }}"></div>
<div style="width:110px"><label>PIN (optional)</label><input type="text" name="pin" maxlength="8"></div>
<div style="width:160px"><label>Expires on</label><input type="date" name="expires_on" value="{{ old('expires_on') }}"></div></div>
<p class="mt"><button class="btn primary">Activate</button></p></form>
<form method="post" action="{{ route('programs.card.expire') }}" class="card">@csrf<button class="btn">Expire cards past their date</button></form>
@endif
<form method="get" class="card"><div class="row" style="gap:8px;align-items:end"><div><label>Number</label><input type="text" name="q" value="{{ request('q') }}"></div><button class="btn">Find</button></div></form>
<div class="card"><table><thead><tr><th>Number</th><th>Status</th><th>Expires</th><th class="n">Balance</th></tr></thead><tbody>
@foreach($rows as $c)<tr><td><a href="{{ route('programs.card', $c) }}">{{ $c->number }}</a></td><td>{{ ucfirst($c->status) }}</td><td>{{ $c->expires_on?->toDateString() }}</td><td class="n">{{ number_format(($bal[$c->id] ?? 0) / 100, 2) }}</td></tr>@endforeach</tbody></table>
@if($rows->isEmpty())<p class="muted">No cards.</p>@endif</div>
@endsection
