@extends('layouts.app')
@section('title','Compare and copy')
@section('content')
<h1>Compare and copy</h1><p class="sub">Compare two designations or two people. Nothing changes until you copy, and a copy asks for a reason and is audited.</p>
@include('access._nav')
@if(session('ok'))<div class="flash ok">{{ session('ok') }}</div>@endif
@php($ra = request('a'))@php($rb = request('b'))
<div class="card"><form method="get" class="row" style="gap:10px;flex-wrap:wrap;align-items:end">
@foreach(['a' => 'Source (A)', 'b' => 'Target (B)'] as $k => $l)<div><label>{{ $l }}</label><select name="{{ $k }}"><option value="">Choose…</option><optgroup label="Designations">@foreach($designations as $d)<option value="d:{{ $d->id }}" {{ request($k) === 'd:'.$d->id ? 'selected' : '' }}>{{ $d->name }}</option>@endforeach</optgroup><optgroup label="People">@foreach($users as $x)<option value="u:{{ $x->id }}" {{ request($k) === 'u:'.$x->id ? 'selected' : '' }}>{{ $x->name }}</option>@endforeach</optgroup></select></div>@endforeach
<button class="btn primary">Compare</button></div></form></div>
@if($mismatch)<div class="flash bad">Compare two designations, or two people, not one of each.</div>@endif
@if($result)
<div class="card"><h2>{{ $a[1]->name }} ↔ {{ $b[1]->name }}</h2><p>{{ $result['differences'] }} {{ \Illuminate\Support\Str::plural('difference', $result['differences']) }}. @if($kind === 'u')<span class="muted">For people this compares what each can do right now (main designation, extra designations and exceptions together).</span>@endif</p>
<table><tr><th>Permission</th><th>{{ $a[1]->name }}</th><th>{{ $b[1]->name }}</th></tr>
@foreach($result['rows'] as $row)@if(!$row['same'] || request('all'))<tr><td>{{ $row['label'] }}<br><code>{{ $row['code'] }}</code></td><td>{{ $row['a'] }}</td><td>{{ $row['b'] }}</td></tr>@endif @endforeach</table>
<p class="muted"><a href="{{ request()->fullUrlWithQuery(['all' => request('all') ? null : 1]) }}">{{ request('all') ? 'Show only differences' : 'Show all permissions' }}</a></p></div>
@if(auth()->user()->allows('access.manage') && $result['differences'] > 0)
<div class="card"><h2>Copy A onto B</h2>
<form method="post" action="{{ route('access.copy') }}" onsubmit="return confirm('Apply this copy? {{ $result['differences'] }} permission(s) differ.')">@csrf<input type="hidden" name="a" value="{{ $ra }}"><input type="hidden" name="b" value="{{ $rb }}">
@if($kind === 'd')<label>How</label><select name="mode"><option value="replace">Make B exactly like A</option><option value="merge">Only add what B lacks</option></select>@else<p class="muted">B's extra designations and personal exceptions become the same as A's. B's main designation does not change.</p>@endif
<label>Reason</label><input type="text" name="reason" required maxlength="255"><p class="mt"><button class="btn primary">Copy</button></p></form></div>@endif
@endif
@endsection
