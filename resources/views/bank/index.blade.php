@extends('layouts.app')
@section('title', 'Bank reconciliation')
@section('content')
@php($m = fn($c) => number_format($c/100, 2))
<h1>Bank reconciliation</h1>
<p class="sub">Import a bank's statement for a bank account and match each line to the entries in the books. Lines the books never recorded (bank charges, interest) can be posted straight from the line.</p>
<div class="card"><table><thead><tr><th>Account</th><th class="n">Book balance</th><th class="n">Matched</th><th class="n">Open lines</th><th class="n">Ignored</th></tr></thead><tbody>
@foreach($accounts as $a)@php($s = $sum[$a->id])<tr><td><a href="{{ route('bank.show', $a) }}">{{ $a->name }}</a> <span class="badge">{{ $a->currency }}</span></td><td class="n">{{ $m($s['book']) }}</td><td class="n">{{ $s['matched'] }}</td><td class="n">{{ $s['unmatched'] }}</td><td class="n">{{ $s['ignored'] }}</td></tr>@endforeach</tbody></table>
@if($accounts->isEmpty())<p class="muted">No bank accounts yet. Create one under Finance, accounts, with the kind "Bank".</p>@endif</div>
@endsection
