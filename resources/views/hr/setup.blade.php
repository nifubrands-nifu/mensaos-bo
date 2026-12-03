@extends('layouts.app')
@section('title', 'HR set-up')
@section('content')
<h1>Departments, job titles and POS roles</h1>
@php($mg = $u->allows('hr.manage'))
<div class="row" style="gap:16px;flex-wrap:wrap;align-items:flex-start">
<div class="card" style="flex:1;min-width:280px"><h3 style="margin-top:0">Departments</h3>
@foreach($departments as $d)<div><b>{{ $d->code }}</b> · {{ $d->name }} @unless($d->is_active)<span class="muted">(off)</span>@endunless @if($mg) <details style="display:inline"><summary class="muted" style="display:inline;cursor:pointer">edit</summary><form method="post" action="{{ route('hr.department') }}" class="inline">@csrf<input type="hidden" name="id" value="{{ $d->id }}"><input name="name" value="{{ $d->name }}" maxlength="80" required style="width:150px;display:inline-block"> <input name="code" value="{{ $d->code }}" maxlength="4" inputmode="numeric" pattern="[0-9]{1,4}" style="width:70px;display:inline-block" title="1 to 4 digits"> <button class="btn">Save</button></form></details>@endif</div>@endforeach
@if($mg)<form method="post" action="{{ route('hr.department') }}" class="inline" style="margin-top:8px">@csrf<input type="text" name="name" maxlength="80" required placeholder="New department" style="width:180px;display:inline-block"> <input name="code" maxlength="4" inputmode="numeric" pattern="[0-9]{1,4}" placeholder="Code (auto)" style="width:100px;display:inline-block" title="1 to 4 digits; leave empty to have one made"> <button class="btn">Add</button></form>@endif</div>
<div class="card" style="flex:1;min-width:280px"><h3 style="margin-top:0">Job titles</h3>
@foreach($titles as $t)<div>{{ $t->name }} @unless($t->is_active)<span class="muted">(off)</span>@endunless</div>@endforeach
@if($mg)<form method="post" action="{{ route('hr.title') }}" class="inline" style="margin-top:8px">@csrf<input type="text" name="name" maxlength="80" required placeholder="New job title" style="width:180px;display:inline-block"> <button class="btn">Add</button></form>@endif</div></div>
<div class="card"><h3 style="margin-top:0">POS role templates</h3>
<p class="muted">A template is a base POS role plus the actions that person may do on the POS. Only approvers change templates; a manager-level template can only be given by an approver.</p>
@foreach($templates as $t)<details style="margin-bottom:8px"><summary><b>{{ $t->name }}</b> <code>{{ $t->code }}</code> · {{ $t->pos_role }} · {{ count($t->permissions) }} permissions @unless($t->is_active)<span class="muted">(off)</span>@endunless</summary>
@if($u->allows('hr.approve'))@include('hr._template_form', ['t' => $t])@else<div class="muted">{{ implode(', ', $t->permissions) }}</div>@endif</details>@endforeach
@if($u->allows('hr.approve'))<details><summary><b>New template</b></summary>@include('hr._template_form', ['t' => null])</details>@endif</div>
@endsection
