@extends('layouts.app')
@section('title', 'Review the changes')
@section('content')
@include('access._nav')
<h1>Review the changes</h1>
<div class="card"><p>Nothing is saved yet. Check who is affected, give a reason and confirm. The changes apply the moment you save, and are all saved together or not at all.</p></div>
@php($blocked = collect($rows)->contains(fn ($x) => $x['impact']['self']))
@foreach($rows as $id => $x)@php($imp = $x['impact'])
<div class="card"><h2 style="margin-top:0">{{ $x['d']->name }}</h2>
<p><strong>{{ $imp['people'] }}</strong> {{ \Illuminate\Support\Str::plural('person', $imp['people']) }} hold this designation.</p>
@if($imp['self'])<div class="flash bad">You hold this designation yourself, so you cannot change what it gives. Ask another owner, or take it off this save.</div>@endif
@foreach(['added' => 'Newly granted', 'changed' => 'Changed', 'removed' => 'Taken away'] as $k => $title)@if($imp[$k])<h3>{{ $title }} ({{ count($imp[$k]) }})</h3><ul>@foreach($imp[$k] as $c)<li><code>{{ $c }}</code> {{ $codes[$c] ?? '' }}@if($k !== 'removed') — <strong>{{ $x['grants'][$c]['effect'] }}</strong>@endif</li>@endforeach</ul>@endif @endforeach</div>
@endforeach
@unless($blocked)
<form method="post" action="{{ route('access.grid.save') }}" class="card">@csrf
@foreach($changes as $d => $cs)@foreach((array) $cs as $c => $st)<input type="hidden" name="changes[{{ $d }}][{{ $c }}]" value="{{ $st }}">@endforeach @endforeach
@foreach($rows as $id => $x)<input type="hidden" name="versions[{{ $id }}]" value="{{ $x['version'] }}">@endforeach
<label>Why are you making these changes?</label><input type="text" name="reason" required maxlength="255" placeholder="Goes in the audit trail">
<p class="mt"><button class="btn primary">Save the changes</button> <a class="btn" href="{{ route('access.grid') }}">Back to the grid</a></p></form>
@else<p><a class="btn" href="{{ route('access.grid') }}">Back to the grid</a></p>@endunless
@endsection
