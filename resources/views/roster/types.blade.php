@extends('layouts.app')
@section('title', 'Shift types')
@section('content')
<div class="toolbar"><div><h1>Shift types</h1><p class="sub" style="margin:0">Name the shifts you use, such as Morning or Evening. Pick one when you add a shift to the rota and the times fill in.</p></div><a class="btn" href="{{ route('roster.week') }}">Back to the rota</a></div>
@if(session('ok'))<div class="flash ok">{{ session('ok') }}</div>@endif
@if($errors->any())<div class="flash bad" role="alert">{{ $errors->first() }}</div>@endif
@foreach($types as $t)
<form method="post" action="{{ route('roster.type.update', $t) }}" class="card">@csrf
<h3 style="margin-top:0">{{ $t->name }} <span class="muted" style="font-weight:400">· {{ $t->hours() }} paid hours of {{ $t->lengthHours() }}</span>@unless($t->is_active) <span class="chip mute">off</span>@endunless</h3>
<div class="row"><div><label>Name</label><input name="name" value="{{ $t->name }}" maxlength="40" @disabled(! $mgr)></div>
<div><label>Site</label><select name="site_id" @disabled(! $mgr)><option value="">All sites</option>@foreach($sites as $s)<option value="{{ $s->id }}" @selected($t->site_id === $s->id)>{{ $s->name }}</option>@endforeach</select></div>
<div><label>Starts</label><input type="time" name="start_time" value="{{ $t->start_time }}" @disabled(! $mgr)></div>
<div><label>Ends</label><input type="time" name="end_time" value="{{ $t->end_time }}" @disabled(! $mgr)></div>
<div><label>Break (min)</label><input type="number" name="break_minutes" min="0" value="{{ $t->break_minutes }}" @disabled(! $mgr)></div>
<div><label>Colour</label><input type="color" name="color" value="{{ $t->color ?? '#4a7c59' }}" @disabled(! $mgr)></div></div>
@if($mgr)<label class="check"><input type="checkbox" name="is_active" value="1" @checked($t->is_active)> In use</label>
<button class="btn cta">Save</button>
<button class="btn" type="submit" formaction="{{ route('roster.type.delete', $t) }}" onclick="return confirm('Remove {{ addslashes($t->name) }}? Shifts already on the rota keep their times.')">Remove</button>@endif
</form>
@endforeach
@if(! $types->count())<div class="card"><p class="muted" style="margin:0">No shifts yet. Add the first one below.</p></div>@endif
@if($mgr)
<form method="post" action="{{ route('roster.type.create') }}" class="card" id="newType">@csrf
<h3 style="margin-top:0">Add a shift</h3>
<div class="row"><div><label>Name</label><input name="name" required maxlength="40" placeholder="Morning"></div>
<div><label>Site</label><select name="site_id"><option value="">All sites</option>@foreach($sites as $s)<option value="{{ $s->id }}">{{ $s->name }}</option>@endforeach</select></div>
<div><label>Starts</label><input type="time" name="start_time" required></div>
<div><label>Ends</label><input type="time" name="end_time" required></div>
<div><label>Break (min)</label><input type="number" name="break_minutes" min="0" value="0"></div>
<div><label>Colour</label><input type="color" name="color" value="#4a7c59"></div></div>
<p>Paid hours: <b id="dur">—</b></p>
<button class="btn cta">Add shift</button>
</form>
<script>
(function(){var f=document.getElementById('newType');function calc(){var s=f.start_time.value,e=f.end_time.value;if(!s||!e){return}
var a=s.split(':'),b=e.split(':'),m=(+b[0]*60+ +b[1])-(+a[0]*60+ +a[1]);if(m<=0)m+=1440;m-=(+f.break_minutes.value||0);
document.getElementById('dur').textContent=(Math.max(0,m)/60).toFixed(2)+' h'}
['start_time','end_time','break_minutes'].forEach(function(n){f[n].addEventListener('input',calc)})})();
</script>
@endif
@endsection
