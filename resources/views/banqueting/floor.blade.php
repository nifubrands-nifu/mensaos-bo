@extends('layouts.app')
@section('title', 'Floor plan')
@section('content')
@include('banqueting._desk_nav')
@php($q = ['site_id' => $site?->id, 'venue_id' => $venue?->id, 'date' => $date, 'time' => $time])
<div class="toolbar"><div><h1>Floor plan</h1><p class="sub" style="margin:0">@if($edit)Drag the tables to match your room, then save names and seats below.@else Click an empty table to book it, or a taken table to open its reservation.@endif</p></div>
<div class="pills">@if($canSetup && ! ($locked ?? false))<span class="seg"><a class="{{ ! $edit ? 'on' : '' }}" href="{{ route('bq.floor', $q) }}">Live</a><a class="{{ $edit ? 'on' : '' }}" href="{{ route('bq.floor', $q + ['mode' => 'edit']) }}">Edit</a></span>@endif</div></div>
@if(session('ok'))<div class="flash ok">{{ session('ok') }}</div>@endif
@if($errors->has('form'))<div class="flash bad">{{ $errors->first('form') }}</div>@endif
@if(($locked ?? false) && $venue)<div class="card" style="margin-bottom:10px"><p class="muted" style="margin:0">This is the restaurant's POS floor plan: the tables, seats and layout below are exactly what the POS shows, and they update when the POS floor plan changes. Lay the tables out on the POS.</p></div>@endif
@if(! $site)<div class="card"><p class="muted" style="margin:0">No site available to you.</p></div>
@elseif(! $venue)<div class="card"><p class="muted" style="margin:0">This site has no venues yet. Add one under Setup, then lay out its tables here.</p></div>
@else
<form method="get" class="toolbar"><input type="hidden" name="mode" value="{{ $edit ? 'edit' : '' }}">
<select name="site_id" onchange="this.form.submit()">@foreach($sites as $s)<option value="{{ $s->id }}" {{ $s->id === $site->id ? 'selected' : '' }}>{{ $s->code }} · {{ $s->name }}</option>@endforeach</select>
<select name="venue_id" onchange="this.form.submit()">@foreach($venues as $v)<option value="{{ $v->id }}" {{ $v->id === $venue->id ? 'selected' : '' }}>{{ $v->name }}</option>@endforeach</select>
@unless($edit)<input type="date" name="date" value="{{ $date }}" onchange="this.form.submit()"><span style="color:var(--muted)">Time</span><select name="time" onchange="this.form.submit()">@foreach($times as $tm)<option {{ $tm === $time ? 'selected' : '' }}>{{ $tm }}</option>@endforeach</select>@endunless
<div class="legend" style="margin:0 0 0 auto"><span><i style="background:#2f9e6b"></i>Free</span><span><i style="background:#e0a21b"></i>Reserved</span><span><i style="background:#d2483c"></i>Occupied</span></div></form>
<div class="plan" id="plan" data-edit="{{ $edit ? 1 : 0 }}">
@if($edit)
@foreach($all as $t)<div class="tbl {{ $t->shape }} {{ $t->is_active ? 'free' : 'off' }}" data-id="{{ $t->id }}" data-url="{{ route('bq.table.move', $t) }}" style="left:{{ $t->x }}%;top:{{ $t->y }}%"><b>{{ $t->label }}</b><small>{{ $t->seats }}</small></div>@endforeach
@else
@foreach($tables as $row)@php($t = $row['table'])@php($r = $row['reservation'])
<a class="tbl {{ $t->shape }} {{ $row['state'] }}" style="left:{{ $t->x }}%;top:{{ $t->y }}%" title="{{ $r ? $r->number.' · '.$r->guest_name.' · '.$r->party_size.' guests' : $t->label.' is free' }}"
 href="{{ $r ? route('bq.reservation', $r) : ($can ? route('bq.reservations', ['new' => 1, 'site_id' => $site->id, 'venue_id' => $venue->id, 'table_id' => $t->id, 'date' => $date, 'time' => $time]) : '#') }}"><b>{{ $t->label }}</b><small>{{ $r ? \Illuminate\Support\Str::limit($r->guest_name, 9, '…') : $t->seats }}</small></a>@endforeach
@if(empty($tables))<p class="muted" style="position:absolute;inset:0;display:grid;place-items:center;margin:0">No tables yet. @if($canSetup)Switch to Edit and add some.@endif</p>@endif
@endif</div>
@if($edit)
<div class="card mt"><h3 style="margin-top:0">Tables in {{ $venue->name }}</h3>
<table class="nodt"><thead><tr><th>Name</th><th>Seats</th><th>Shape</th><th>In use</th><th></th></tr></thead><tbody>
@foreach($all as $t)@php($f = 'tf'.$t->id)<tr><td><form id="{{ $f }}" method="post" action="{{ route('bq.table.save') }}">@csrf<input type="hidden" name="id" value="{{ $t->id }}"></form><input form="{{ $f }}" type="text" name="label" value="{{ $t->label }}" maxlength="30" style="width:110px"></td><td><input form="{{ $f }}" type="number" name="seats" value="{{ $t->seats }}" min="1" max="60" style="width:80px"></td>
<td><select form="{{ $f }}" name="shape">@foreach($shapes as $k => $l)<option value="{{ $k }}" {{ $t->shape === $k ? 'selected' : '' }}>{{ $l }}</option>@endforeach</select></td><td><select form="{{ $f }}" name="is_active"><option value="1" {{ $t->is_active ? 'selected' : '' }}>On</option><option value="0" {{ ! $t->is_active ? 'selected' : '' }}>Off</option></select></td><td><button form="{{ $f }}" class="btn">Save</button>
<form method="post" action="{{ route('bq.table.delete', $t) }}" class="inline" onsubmit="return confirm('Remove {{ $t->label }}?')">@csrf<button class="btn">Remove</button></form></td></tr>@endforeach</tbody></table>
<form method="post" action="{{ route('bq.table.save') }}" class="row" style="gap:8px;flex-wrap:wrap;align-items:flex-end;margin-top:10px">@csrf<input type="hidden" name="venue_id" value="{{ $venue->id }}">
<div><label>New table</label><input type="text" name="label" maxlength="30" required placeholder="T1"></div><div><label>Seats</label><input type="number" name="seats" value="4" min="1" max="60" style="width:90px"></div>
<div><label>Shape</label><select name="shape">@foreach($shapes as $k => $l)<option value="{{ $k }}">{{ $l }}</option>@endforeach</select></div><div><button class="btn primary">Add table</button></div></form></div>
<script>
(function(){var plan=document.getElementById('plan');var tok=document.querySelector('meta[name=csrf-token]');var drag=null;
plan.querySelectorAll('.tbl').forEach(function(el){el.addEventListener('pointerdown',function(e){drag={el:el,r:plan.getBoundingClientRect()};el.setPointerCapture(e.pointerId);el.classList.add('drag');e.preventDefault();});
el.addEventListener('pointermove',function(e){if(!drag||drag.el!==el)return;var x=Math.min(98,Math.max(2,(e.clientX-drag.r.left)/drag.r.width*100)),y=Math.min(96,Math.max(4,(e.clientY-drag.r.top)/drag.r.height*100));el.style.left=x.toFixed(2)+'%';el.style.top=y.toFixed(2)+'%';});
el.addEventListener('pointerup',function(e){if(!drag||drag.el!==el)return;el.classList.remove('drag');var x=parseFloat(el.style.left),y=parseFloat(el.style.top);drag=null;
var b=new URLSearchParams();b.set('x',x);b.set('y',y);b.set('_token',tok?tok.content:'{{ csrf_token() }}');fetch(el.dataset.url,{method:'POST',headers:{'Accept':'application/json'},body:b}).then(function(r){if(!r.ok)r.json().then(function(j){alert(j.error||'Could not save the position.');});});});});})();
</script>
@endif
@endif
@endsection
