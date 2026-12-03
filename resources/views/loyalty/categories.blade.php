@extends('layouts.app')
@section('title', 'Guest categories')
@section('content')
<h1>Guest categories</h1>
<p class="sub">Categories group guests (VIP, staff, birthday club, ranks). Campaigns can test them and assign or remove them. A category in an exclusive group replaces the guest's other category in that group. Ended memberships are kept, never deleted.</p>
@if(session('ok'))<div class="card ok">{{ session('ok') }}</div>@endif @if($errors->has('form'))<div class="card err">{{ $errors->first('form') }}</div>@endif
<div class="card"><table class="nodt"><thead><tr><th>Code</th><th>Name</th><th>Exclusive group</th><th class="n">Guests now</th></tr></thead><tbody>@foreach($cats as $c)<tr><td>{{ $c->code }}</td><td>{{ $c->name }}</td><td>{{ $c->exclusive_group }}</td><td class="n">{{ $c->members }}</td></tr>@endforeach</tbody></table>@if($cats->isEmpty())<p class="muted">No categories yet.</p>@endif</div>
@if($can)<div class="row" style="gap:12px;flex-wrap:wrap;align-items:flex-start"><form method="post" action="{{ route('loyalty.categories.save') }}" class="card">@csrf<h3 style="margin-top:0">New category</h3><label>Code</label><input name="code" required maxlength="30"><label>Name</label><input name="name" required><label>Exclusive group (optional)</label><input name="group" placeholder="rank"><p><button class="btn primary">Create</button></p></form>
<form method="post" action="{{ route('loyalty.categories.member') }}" class="card">@csrf<h3 style="margin-top:0">Assign or remove guests</h3><label>Category</label><select name="code">@foreach($cats as $c)<option value="{{ $c->code }}">{{ $c->name }}</option>@endforeach</select><label>Guest numbers</label><textarea name="numbers" rows="3"></textarea><label>Reason</label><input name="reason"><p><button class="btn primary" name="do" value="assign">Assign</button> <button class="btn" name="do" value="exclude">Remove</button></p></form></div>@endif
@endsection
