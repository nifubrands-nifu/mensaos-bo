@extends('layouts.app')
@section('title', 'Chains')
@section('content')
<h1>Chains</h1>
<p class="sub">A chain groups stores that share loyalty. A program, campaign or combo set to a chain works only in that chain's stores (and only where the currency matches). Guests belong to the whole business. Moving a store changes what its guests can use, so it asks for the store code and a reason.</p>
@if(session('ok'))<div class="card ok">{{ session('ok') }}</div>@endif @if($errors->has('form'))<div class="card err">{{ $errors->first('form') }}</div>@endif
<div class="card"><table class="nodt"><thead><tr><th>Store</th><th>Currency</th><th>Chain</th><th></th></tr></thead><tbody>@foreach($sites as $s)<tr><td>{{ $s->name }} <span class="muted">{{ $s->code }}</span></td><td>{{ $s->currency }}</td><td>{{ $names[$s->chain_id] ?? 'None' }}</td><td>@if($can)<a href="?site={{ $s->id }}">Move…</a>@endif</td></tr>@endforeach</tbody></table></div>
@if($pick)<form method="post" action="{{ route('loyalty.chains.move') }}" class="card" style="max-width:640px">@csrf<h3 style="margin-top:0">Move {{ $pick->name }}</h3><input type="hidden" name="site_id" value="{{ $pick->id }}">
<p>Now leaving: {{ $names[$pick->chain_id] ?? 'no chain' }}. Chain-wide things that stop applying here: {{ $impact['campaigns'] }} campaign(s), {{ $impact['combos'] }} combo(s), {{ $impact['programs'] }} wallet program(s) ({{ $impact['wallet_accounts'] }} accounts). Open holds here: {{ $impact['open_holds'] }}. Unresolved wallet exceptions: {{ $impact['open_exceptions'] }}.</p>
<label>Move to</label><select name="chain_id"><option value="">No chain</option>@foreach($names as $id => $n)<option value="{{ $id }}">{{ $n }}</option>@endforeach</select><label>Type the store code ({{ $pick->code }}) to confirm</label><input name="code" required><label>Reason</label><input name="reason" required><p><button class="btn primary">Move store</button></p></form>@endif
@if($can)<form method="post" action="{{ route('loyalty.chains.create') }}" class="card" style="max-width:520px">@csrf<h3 style="margin-top:0">New chain</h3><input name="name" required maxlength="80" placeholder="Name"><label>Notes</label><input name="notes"><p><button class="btn primary">Create</button></p></form>@endif
@endsection
