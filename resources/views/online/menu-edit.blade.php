@extends('layouts.app')
@section('title', $menu ? $menu->name : 'Add web menu')
@section('content')
<h1>{{ $menu ? $menu->name : 'Add a web menu' }}</h1>
<p class="sub"><a href="{{ route('online.menus') }}">← Web menus</a></p>
@if($errors->any())<p class="err" role="alert">{{ $errors->first() }}</p>@endif
<form method="post" action="{{ $menu ? route('online.menu.update', $menu) : route('online.menu.store') }}">@csrf
<div class="card" style="max-width:640px"><label>Name</label><input name="name" value="{{ old('name', $menu?->name) }}" required maxlength="100">
<label class="check"><input type="checkbox" name="auto" value="1" id="auto" @checked(old('auto', $menu?->auto))> Auto-generate: show everything the outlet sells (ignore the list below)</label></div>
<div class="card" id="list"><p class="muted">Tick the items to show. A web name, description or price left blank uses the item's own. A price only replaces the item's when it has a single price (no sizes).</p>
<table class="nodt"><tr><th>Show</th><th>Item</th><th>Web name</th><th>Description</th><th>Price</th></tr>
@foreach($items as $i)@php($c = $chosen->get(mb_strtolower($i->code)))<tr><td><input type="checkbox" name="show[{{ $i->code }}]" value="1" @checked($c)></td><td>{{ $i->name }} <span class="muted">{{ strtolower($i->code) }}</span></td>
<td><input name="row[{{ $i->code }}][name]" value="{{ $c['name'] ?? '' }}" maxlength="100"></td><td><input name="row[{{ $i->code }}][description]" value="{{ $c['description'] ?? '' }}" maxlength="300"></td><td><input name="row[{{ $i->code }}][price]" value="{{ $c['price'] ?? '' }}" style="width:90px" inputmode="decimal"></td></tr>@endforeach</table></div>
@if($canEdit)<p class="mt"><button class="btn primary">Save</button></p>@endif</form>
<script>document.getElementById('auto').addEventListener('change',function(){document.getElementById('list').style.opacity=this.checked?.4:1});document.getElementById('list').style.opacity=document.getElementById('auto').checked?.4:1;</script>
@endsection
