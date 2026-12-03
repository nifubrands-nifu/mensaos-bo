@extends('layouts.app')
@section('title', 'Loyalty campaigns')
@section('content')
<h1>Loyalty campaigns</h1>
<p class="sub">A campaign says: when these conditions hold, do these actions. Every edit makes a new version that never changes, so an order is always judged by the version it was quoted on. Nothing here changes a sale until a campaign is switched on and a guest is identified at the till.</p>
@if($errors->has('form'))<div class="card err">{{ $errors->first('form') }}</div>@endif
<p><a class="btn" href="{{ route('loyalty.brand') }}">Store look in the guest app</a> <a class="btn" href="{{ route('loyalty.options') }}">Programme options</a> @if($can)<a class="btn primary" href="{{ route('loyalty.campaigns.new') }}">New campaign</a>@endif</p>
<div class="card"><table class="nodt"><thead><tr><th>Code</th><th>Name</th><th>Status</th><th class="n">Priority</th><th>When</th><th class="n">Used</th><th class="n">Discount given</th><th class="n">Points given</th><th></th></tr></thead><tbody>
@foreach($campaigns as $c)@php($r = $runs[$c->id] ?? null)<tr><td>{{ $c->code }}</td><td>{{ $c->name }} <span class="muted">v{{ $c->version }}</span>@if($c->exclusive) <span class="muted">· exclusive</span>@endif @if($c->stack_group)<span class="muted">· group {{ $c->stack_group }}</span>@endif</td><td>{{ ucfirst($c->status) }}</td><td class="n">{{ $c->priority }}</td>
<td>{{ $c->starts_on?->toDateString() ?: 'now' }} → {{ $c->ends_on?->toDateString() ?: 'open' }}</td><td class="n">{{ $r->n ?? 0 }}</td><td class="n">{{ number_format(($r->disc ?? 0) / 100, 2) }}</td><td class="n">{{ $r->pts ?? 0 }}</td>
<td>@if($can)<a href="{{ route('loyalty.campaigns.edit', $c) }}">Edit</a> <form method="post" action="{{ route('loyalty.campaigns.status', $c) }}" style="display:inline">@csrf
@if($c->status === 'active')<button class="btn" name="status" value="paused">Pause</button>@elseif($c->status !== 'archived')<button class="btn" name="status" value="active">Switch on</button>@endif
@if($c->status !== 'archived')<button class="btn" name="status" value="archived" onclick="return confirm('Archive this campaign? It stops applying.')">Archive</button>@endif</form>@endif</td></tr>@endforeach</tbody></table>
@if($campaigns->isEmpty())<p class="muted">No campaigns yet.</p>@endif</div>
<form method="post" action="{{ route('loyalty.simulate') }}" class="card" style="max-width:900px">@csrf<h3 style="margin-top:0">Try an order</h3>
<p class="muted">See what the active campaigns would do for an order, and why each one did or did not apply. Nothing is saved.</p>
<div class="row" style="gap:12px;flex-wrap:wrap"><div><label>Store</label><select name="site_id">@foreach(\App\Models\Site::visibleTo(auth()->user())->orderBy('name')->get() as $s)<option value="{{ $s->id }}">{{ $s->name }}</option>@endforeach</select></div>
<div><label>Guest number (optional)</label><input type="text" name="guest"></div><div><label>Order type</label><input type="text" name="order_type" placeholder="dine_in" style="width:110px"></div>
<div><label>Order total</label><input type="text" name="total" required style="width:110px"></div><div><label>Date and time (optional)</label><input type="datetime-local" name="at"></div></div>
<label>Items (one per line: code, category, quantity)</label><textarea name="lines" rows="3" placeholder="BEER01,Drinks,2"></textarea>
<label><input type="checkbox" name="include_inactive" value="1"> Include drafts and paused campaigns</label><p class="mt"><button class="btn">Try it</button></p>
@if($sim)<hr><p><strong>@if($sim['guest']){{ $sim['guest'] }}: @endif discount {{ number_format($sim['discount_cents'] / 100, 2) }} {{ $sim['currency'] }}, bonus points {{ $sim['bonus_points'] }}</strong>@foreach($sim['gifts'] as $g) · gift: {{ $g }}@endforeach @foreach($sim['messages'] as $m) · “{{ $m }}”@endforeach</p>
<table class="nodt"><thead><tr><th>Campaign</th><th>Result</th><th>Why</th></tr></thead><tbody>@foreach($sim['trace'] as $t)<tr><td>{{ $t['campaign'] }}</td><td>{{ $t['applied'] ? 'Applied' : 'Not applied' }}</td><td>{{ $t['why'] }}</td></tr>@endforeach</tbody></table>@endif</form>
@endsection
