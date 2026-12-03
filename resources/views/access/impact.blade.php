@extends('layouts.app')
@section('title','Review the change')
@section('content')
<h1>Review the change to {{ $d->name }}</h1>
@include('access._nav')
@php($codes = \App\Services\Access\AccessCatalogue::codes())
<div class="card"><p><strong>{{ $impact['people'] }}</strong> {{ \Illuminate\Support\Str::plural('person', $impact['people']) }} hold this designation and will be affected the moment you save.</p>
@if($impact['self'])<div class="flash bad">You hold this designation yourself, so it cannot be changed by you. Ask another owner.</div>@endif
@foreach(['added' => 'Newly granted', 'changed' => 'Changed', 'removed' => 'Taken away'] as $k => $title)<h3>{{ $title }} ({{ count($impact[$k]) }})</h3>@if($impact[$k])<ul>@foreach($impact[$k] as $c)<li><code>{{ $c }}</code> {{ $codes[$c] ?? '' }}@if($k !== 'removed') — <strong>{{ $grants[$c]['effect'] }}</strong>@php($cd = \App\Services\Access\AccessEngine::describe($grants[$c]['conditions'] ?? null)){{ $cd ? ' ('.$cd.')' : '' }}@endif @if(\App\Services\Access\AccessCatalogue::isCritical($c))<span class="badge off">critical</span>@endif</li>@endforeach</ul>@else<p class="muted">None.</p>@endif @endforeach</div>
@unless($impact['self'])
<div class="card"><form method="post" action="{{ route('access.update', $d) }}">@csrf @method('PUT')<input type="hidden" name="confirmed" value="1">
@foreach(['name','description','version'] as $f)<input type="hidden" name="{{ $f }}" value="{{ $post[$f] ?? '' }}">@endforeach
@foreach((array) ($post['perm'] ?? []) as $c => $v)<input type="hidden" name="perm[{{ $c }}]" value="{{ $v }}">@foreach((array) ($post['days'][$c] ?? []) as $x)<input type="hidden" name="days[{{ $c }}][]" value="{{ $x }}">@endforeach<input type="hidden" name="from[{{ $c }}]" value="{{ $post['from'][$c] ?? '' }}"><input type="hidden" name="to[{{ $c }}]" value="{{ $post['to'][$c] ?? '' }}">@endforeach
<label>Why are you making this change?</label><input type="text" name="reason" required maxlength="255" placeholder="Goes in the audit trail">
<p class="mt"><button class="btn primary">Save the change</button> <a class="btn" href="{{ route('access.designation', $d) }}">Back</a></p></form></div>
@endunless
@endsection
