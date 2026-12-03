@extends('layouts.app')
@section('title', $c ? 'Edit customer' : 'New customer')
@section('content')
<h1>{{ $c ? 'Edit '.$c->display_name : 'New customer' }}</h1>
@if($errors->has('form'))<p class="err">{{ $errors->first('form') }}</p>@endif
<form method="post" action="{{ $c ? route('customers.update', $c) : route('customers.create') }}" class="card" style="max-width:720px">@csrf
<div class="row" style="gap:12px;flex-wrap:wrap"><div style="flex:1;min-width:240px"><label>Name</label><input type="text" name="display_name" maxlength="120" value="{{ old('display_name', $c->display_name ?? '') }}" required></div>
<div><label>Type</label><select name="type">@foreach($types as $k => $l)<option value="{{ $k }}" {{ old('type', $c->type ?? 'person') === $k ? 'selected' : '' }}>{{ $l }}</option>@endforeach</select></div></div>
<div class="row" style="gap:12px;flex-wrap:wrap"><div style="flex:1;min-width:240px"><label>Legal name (companies)</label><input type="text" name="legal_name" maxlength="160" value="{{ old('legal_name', $c->legal_name ?? '') }}"></div>
<div><label>Language</label><input type="text" name="language" maxlength="8" size="6" value="{{ old('language', $c->language ?? '') }}" placeholder="en"></div><div><label>Card number</label><input type="text" name="card_number" maxlength="40" value="{{ old('card_number', $c->card_number ?? '') }}"></div></div>
@unless($c)<div class="row" style="gap:12px;flex-wrap:wrap"><div><label>Phone</label><input type="text" name="phone" value="{{ old('phone') }}"></div><div><label>Email</label><input type="email" name="email" value="{{ old('email') }}"></div></div>@endunless
@if($sensitive)<label>Notes (restricted)</label><textarea name="notes" rows="3" maxlength="2000">{{ old('notes', $c->notes ?? '') }}</textarea>@endif
<p><button class="btn primary">Save</button> <a href="{{ $c ? route('customers.show', $c) : route('customers.index') }}">Cancel</a></p></form>
@endsection
