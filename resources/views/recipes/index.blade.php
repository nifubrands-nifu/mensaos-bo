@extends('layouts.app')
@section('title', 'Recipes')
@section('content')
<h1>Recipes</h1>
<p class="sub">What each menu item uses from stock, and what each house-made (semi-finished) item is made of. Recipes have start dates: a change takes effect from its date and older sales keep the recipe that applied then. The Usage report multiplies recipes by what was sold.</p>
<div class="card"><h3 style="margin-top:0">Menu items</h3><table><thead><tr><th>Code</th><th>Item</th><th class="n">Ingredients</th><th>Next change</th><th></th></tr></thead><tbody>
@foreach($items as $i)@php($c = $counts['menu:'.mb_strtolower($i->code)] ?? ['n' => 0, 'next' => null])<tr><td>{{ $i->code }}</td><td>{{ $i->name }}</td><td class="n">{{ $c['n'] }}</td><td>{{ $c['next'] ?? '' }}</td><td><a href="{{ route('recipes.edit', $i->code) }}">{{ $c['n'] ? 'Edit' : 'Set up' }}</a></td></tr>@endforeach</tbody></table>
@if($items->isEmpty())<p class="muted">No menu items yet.</p>@endif</div>
<div class="card"><h3 style="margin-top:0">Semi-finished items</h3>
@if($semis->isEmpty())<p class="muted">None yet. Set an item's type to "Semi-finished product" on its stock item page and it appears here.</p>@else
<table><thead><tr><th>Code</th><th>Item</th><th class="n">Ingredients</th><th>Next change</th><th></th></tr></thead><tbody>
@foreach($semis as $s)@php($c = $counts['stock:'.$s->id] ?? ['n' => 0, 'next' => null])<tr><td>{{ $s->code }}</td><td>{{ $s->name }}</td><td class="n">{{ $c['n'] }}</td><td>{{ $c['next'] ?? '' }}</td><td><a href="{{ route('recipes.stock', $s) }}">{{ $c['n'] ? 'Edit' : 'Set up' }}</a></td></tr>@endforeach</tbody></table>@endif</div>
@endsection
