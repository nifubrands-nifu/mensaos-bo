@extends('layouts.app')
@section('title', 'Web menus')
@section('content')
<h1>Web menus</h1>
<p class="sub">What a website shows. Leave a website on "auto" to show everything the outlet sells, or make a menu to pick items and give them a web name, description or price.</p>
<div style="display:flex;gap:6px;flex-wrap:wrap;margin-bottom:14px"><a class="btn sm" href="{{ route('online.index') }}">Websites</a><a class="btn sm primary" href="{{ route('online.menus') }}">Web menus</a>@if($canEdit)<a class="btn sm" href="{{ route('online.menu.create') }}">+ Add menu</a>@endif</div>
@if(session('ok'))<p class="ok">{{ session('ok') }}</p>@endif
<div class="card">@if($menus->isEmpty())<p class="muted">No web menus yet. Websites without one show everything the outlet sells.</p>@else<table class="nodt"><tr><th>Menu</th><th>Items</th><th></th></tr>
@foreach($menus as $m)<tr><td><b>{{ $m->name }}</b></td><td>{{ $m->auto ? 'Everything the outlet sells' : count($m->items ?? []).' chosen' }}</td><td><a class="btn sm" href="{{ route('online.menu.edit', $m) }}">Edit</a></td></tr>@endforeach</table>@endif</div>
@endsection
