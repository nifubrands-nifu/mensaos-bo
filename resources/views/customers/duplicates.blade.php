@extends('layouts.app')
@section('title', 'Possible duplicates')
@section('content')
<h1>Possible duplicates</h1>
<p class="sub">Matched on phone, email or an identical name. Merging keeps the old profile (marked merged) so past records still point somewhere, and it can be undone.</p>
@if(session('ok'))<p class="ok">{{ session('ok') }}</p>@endif
@if($errors->has('form'))<p class="err">{{ $errors->first('form') }}</p>@endif
@foreach($pairs as $p)<div class="card"><div class="row" style="gap:24px;flex-wrap:wrap"><div><a href="{{ route('customers.show', $p['a']) }}">{{ $p['a']->display_name }}</a> <span class="muted">{{ $p['a']->number }}</span></div><div><a href="{{ route('customers.show', $p['b']) }}">{{ $p['b']->display_name }}</a> <span class="muted">{{ $p['b']->number }}</span></div><div class="muted">{{ implode(', ', $p['reasons']) }}</div></div>
@if($canMerge)<form method="post" action="{{ route('customers.merge') }}" class="row" style="gap:8px;align-items:end;flex-wrap:wrap;margin-top:8px">@csrf
<div><label>Keep</label><select name="survivor"><option value="{{ $p['a']->id }}">{{ $p['a']->number }}</option><option value="{{ $p['b']->id }}">{{ $p['b']->number }}</option></select></div>
<div><label>Merge in</label><select name="merged"><option value="{{ $p['b']->id }}">{{ $p['b']->number }}</option><option value="{{ $p['a']->id }}">{{ $p['a']->number }}</option></select></div>
<div style="flex:1;min-width:200px"><label>Reason</label><input type="text" name="reason" maxlength="255" required></div><div><button class="btn primary">Merge</button></div></form>
<form method="post" action="{{ route('customers.dismiss') }}" style="margin-top:6px">@csrf<input type="hidden" name="a" value="{{ $p['a']->id }}"><input type="hidden" name="b" value="{{ $p['b']->id }}"><button class="btn small">Not a duplicate</button></form>@endif</div>@endforeach
@if(empty($pairs))<p class="muted">No likely duplicates.</p>@endif
@endsection
