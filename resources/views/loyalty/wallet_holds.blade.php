@extends('layouts.app')
@section('title', 'Holds and exceptions')
@section('content')
<h1>Holds and exceptions</h1>
@if(session('ok'))<div class="card ok">{{ session('ok') }}</div>@endif @if($errors->has('form'))<div class="card err">{{ $errors->first('form') }}</div>@endif
<p class="sub">An offline till is never refused a sale it already made. When a payment taken offline overdraws a wallet, or comes in after the grace period, it shows here for a person to settle.</p>
<div class="card"><h3 style="margin-top:0">Exceptions</h3><table class="nodt"><thead><tr><th>When</th><th>Guest</th><th>What</th><th>Status</th><th></th></tr></thead><tbody>
@foreach($exceptions as $e)<tr><td>{{ \Illuminate\Support\Carbon::parse($e->created_at)->format('d M H:i') }}</td><td><a href="{{ route('loyalty.wallet.account', $e->account) }}">{{ $e->display_name }}</a></td><td>{{ $e->kind }}: {{ $e->detail }}</td><td>{{ ucfirst($e->status) }}</td>
<td>@if($can && $e->status==='open')<form method="post" action="{{ route('loyalty.wallet.exception', $e->id) }}">@csrf<button class="btn">Mark resolved</button></form>@endif</td></tr>@endforeach</tbody></table>@if($exceptions->isEmpty())<p class="muted">None.</p>@endif</div>
<div class="card"><h3 style="margin-top:0">Holds</h3><table class="nodt"><thead><tr><th>Ref</th><th>Guest</th><th>Program</th><th class="n">Amount</th><th>State</th><th>Expires</th><th></th></tr></thead><tbody>
@foreach($holds as $h)<tr><td>{{ $h->hold_ref }}</td><td>{{ $h->display_name }}</td><td>{{ $h->program }}</td><td class="n">{{ number_format($h->amount_cents/100,2) }} {{ $h->currency }}</td><td>{{ ucfirst($h->state) }}</td><td>{{ \Illuminate\Support\Carbon::parse($h->expires_at)->format('d M H:i') }}</td>
<td>@if($can && $h->state==='held')<form method="post" action="{{ route('loyalty.wallet.release', $h->hold_ref) }}">@csrf<button class="btn">Release</button></form>@endif</td></tr>@endforeach</tbody></table>@if($holds->isEmpty())<p class="muted">None.</p>@endif</div>
@endsection
