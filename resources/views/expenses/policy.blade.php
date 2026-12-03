@extends('layouts.app')
@section('title', 'Expense policy')
@section('content')
<h1>Expense policy</h1>
<p class="sub">A limit flags a claim for the approver; it does not block it. A receipt rule stops a claim being submitted without a receipt file. Leave a box empty for no rule.</p>
<form method="post" action="{{ route('expenses.policy.save') }}" class="card">@csrf
<label>Receipt needed above (all categories without their own rule)</label><input type="text" name="default" value="{{ $default !== null && $default !== '' ? number_format($default/100, 2, '.', '') : '' }}" style="max-width:200px">
<table class="nodt" style="margin-top:12px"><tr><th>Category</th><th>Limit per claim</th><th>Receipt needed above</th></tr>
@foreach($cats as $c)<tr><td>{{ $c->name }}</td><td><input type="text" name="cat[{{ $c->id }}][max]" value="{{ $c->max_cents !== null ? number_format($c->max_cents/100, 2, '.', '') : '' }}"></td><td><input type="text" name="cat[{{ $c->id }}][receipt]" value="{{ $c->receipt_over_cents !== null ? number_format($c->receipt_over_cents/100, 2, '.', '') : '' }}"></td></tr>@endforeach</table>
<p><button class="btn primary">Save policy</button> <a class="btn" href="{{ route('expenses.index') }}">Back</a></p></form>
@endsection
