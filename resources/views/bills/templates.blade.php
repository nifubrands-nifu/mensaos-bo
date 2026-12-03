@extends('layouts.app')
@section('title', 'Standing payments')
@section('content')
<h1>Standing payments</h1>
<p class="sub">Rent, internet, water, electricity, insurance and anything else paid every month or so. The system makes the bill by itself ahead of each due date and shows it in the <a href="{{ route('bills.index') }}">payment schedule</a>.</p>
@if($errors->any())<div class="card err">{{ $errors->first() }}</div>@endif
@if($canManage)<p><a class="btn primary" href="{{ route('bills.template.new') }}">New standing payment</a></p>@endif
<div class="card"><table><thead><tr><th>Payment</th><th>Pay to</th><th>Site</th><th>How often</th><th>Day</th><th>Method</th><th class="n">Usual amount</th><th>Status</th><th></th></tr></thead><tbody>
@foreach($rows as $p)<tr><td>{{ $p->name }}@if($p->is_variable) <span class="muted">(metered)</span>@endif<br><span class="muted">{{ $p->category->name }}</span></td><td>{{ $p->payee }}@if($p->payee_account)<br><span class="muted">{{ $p->payee_account }}</span>@endif</td><td>{{ $p->site_id ? ($siteNames[$p->site_id] ?? '') : 'Head office' }}</td>
<td>{{ $freq[$p->frequency][0] }}</td><td>{{ $p->due_day }}</td><td>{{ $methods[$p->method] }}</td><td class="n">{{ $p->currency }} {{ number_format($p->amount_cents/100, 2) }}</td><td>{!! $p->is_active ? 'Active' : '<span class="badge off">Stopped</span>' !!}</td>
<td style="white-space:nowrap">@if($canManage)<a class="btn" href="{{ route('bills.template.edit', $p) }}">Edit</a> <form method="post" action="{{ route('bills.template.toggle', $p) }}" style="display:inline">@csrf<button class="btn">{{ $p->is_active ? 'Stop' : 'Resume' }}</button></form>@endif</td></tr>@endforeach</tbody></table>
@if($rows->isEmpty())<p class="muted">No standing payments yet. Add your rent first.</p>@endif</div>
@endsection
