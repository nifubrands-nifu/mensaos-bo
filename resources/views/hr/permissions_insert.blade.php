@extends('layouts.app')
@section('title', 'Insert permissions')
@section('content')
@include('access._nav')
<h1>Insert permissions</h1>
@include('hr._perm_style')
<p>Inserting <b>{{ $from->name }}</b> onto <b>{{ $to->name }}</b>. Default cells take the incoming colour without asking. {{ $preview['same'] }} permission(s) already match.</p>
@if($errors->any())<div class="flash bad">{{ $errors->first() }}</div>@endif
@if($to->is_system)<div class="flash bad">The Owner role cannot be changed.</div>@endif
<form method="post" action="{{ route('hr.perms.insert.apply') }}">@csrf<input type="hidden" name="from" value="{{ $from->id }}"><input type="hidden" name="to" value="{{ $to->id }}">
@php($conf = collect($preview['changes'])->where('conflict', true))
@php($plain = collect($preview['changes'])->where('conflict', false))
@if($conf->isNotEmpty())<div class="card"><h3 style="margin-top:0">Conflicts ({{ $conf->count() }})</h3><p class="muted">The target already holds the opposite. Choose per permission.</p>
<table class="nodt"><tr><th>Permission</th><th>Current</th><th>Incoming</th><th>Result</th></tr>
@foreach($conf as $ch)<tr><td><code>{{ $ch['code'] }}</code> <span class="muted">{{ $ch['label'] }}</span></td><td><span class="pm-{{ $ch['current'] }}" style="padding:2px 8px;border-radius:5px">{{ $ch['current'] === 'allow' ? 'Permitted' : 'Forbidden' }}</span></td><td><span class="pm-{{ $ch['incoming'] }}" style="padding:2px 8px;border-radius:5px">{{ $ch['incoming'] === 'allow' ? 'Permitted' : 'Forbidden' }}</span></td>
<td><label><input type="radio" name="resolve[{{ $ch['code'] }}]" value="take" checked> Take incoming</label> <label><input type="radio" name="resolve[{{ $ch['code'] }}]" value="keep"> Keep current</label></td></tr>@endforeach</table></div>@endif
<div class="card"><h3 style="margin-top:0">Applied without conflict ({{ $plain->count() }})</h3>
@if($plain->isEmpty())<p class="muted">Nothing else changes.</p>@else<div class="muted">@foreach($plain as $ch)<span class="pm-{{ $ch['incoming'] }}" style="padding:1px 7px;border-radius:5px;margin:2px;display:inline-block;font-size:12px">{{ $ch['code'] }}</span>@endforeach</div>@endif</div>
@if($can && ! $to->is_system)<button class="btn primary">Insert</button> @endif<a class="btn" href="{{ route('hr.perms') }}">Cancel</a>
</form>
@endsection
