@extends('layouts.app')
@section('title', 'Feedback forms')
@section('content')
<h1>Feedback forms &amp; QR codes</h1>
<p class="sub">One form per outlet, or a single form for everyone. Each has its own QR code, a link for social media and a snippet to embed on your website.</p>
@include('feedback._nav', ['on' => 'forms'])
@if(session('ok'))<p class="ok">{{ session('ok') }}</p>@endif
@if(auth()->user()->allows('customers.manage'))<p><a class="btn sm primary" href="{{ route('fb.form.create') }}">+ New form</a></p>@endif
<div class="card">@if($forms->isEmpty())<p class="muted">No form yet. Create one: choose the outlet and the things guests can rate (food, service…).</p>
@else<table class="nodt"><tr><th>Form</th><th>Outlet</th><th>Answers</th><th></th></tr>
@foreach($forms as $x)<tr><td><b>{{ $x->name }}</b> @unless($x->is_active)<span class="badge off">Off</span>@endunless<br><a class="muted" href="{{ $x->url() }}" target="_blank" rel="noopener">{{ $x->url() }}</a></td><td>{{ $x->site?->name ?? 'All outlets' }}</td><td>{{ $x->responses_count }}</td>
<td><a class="btn sm" href="{{ route('fb.share', $x) }}">QR &amp; links</a> @if(auth()->user()->allows('customers.manage'))<a class="btn sm" href="{{ route('fb.form.edit', $x) }}">Edit</a>@endif</td></tr>@endforeach</table>@endif</div>
@endsection
