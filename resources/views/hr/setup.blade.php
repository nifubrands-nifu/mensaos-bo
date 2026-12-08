@extends('layouts.app')
@section('title', 'HR set-up')
@section('content')
<h1>Departments, job titles and POS roles</h1>
@php($mg = $u->allows('hr.manage'))
<div class="row" style="gap:16px;flex-wrap:wrap;align-items:flex-start">
<div class="card" style="flex:1;min-width:280px"><h3 style="margin-top:0">Departments</h3>
@foreach($departments as $d)<div><b>{{ $d->code }}</b> · {{ $d->name }} @unless($d->is_active)<span class="muted">(off)</span>@endunless @if($mg) <details style="display:inline"><summary class="muted" style="display:inline;cursor:pointer">edit</summary><form method="post" action="{{ route('hr.department') }}" class="inline">@csrf<input type="hidden" name="id" value="{{ $d->id }}"><input name="name" value="{{ $d->name }}" maxlength="80" required style="width:150px;display:inline-block"> <input name="code" value="{{ $d->code }}" maxlength="4" inputmode="numeric" pattern="[0-9]{1,4}" style="width:70px;display:inline-block" title="1 to 4 digits"> <button class="btn">Save</button></form></details>@endif</div>@endforeach
@if($mg)<form method="post" action="{{ route('hr.department') }}" class="inline" style="margin-top:8px">@csrf<input type="text" name="name" maxlength="80" required placeholder="New department" style="width:180px;display:inline-block"> <input name="code" maxlength="4" inputmode="numeric" pattern="[0-9]{1,4}" placeholder="Code (auto)" style="width:100px;display:inline-block" title="1 to 4 digits; leave empty to have one made"> <button class="btn">Add</button></form>@endif</div>
<div class="card" style="flex:1;min-width:280px"><h3 style="margin-top:0">Designations (job titles)</h3>
<p class="muted">A designation gives its people their till rights, the screen the till opens on, and the buttons in the till's advanced menu. A person can still be given different rights on <a href="{{ route('hr.perms') }}">Till permissions</a>.</p>
@php($ap = $u->allows('hr.approve'))
@foreach($titles as $t)<details style="margin-bottom:6px"><summary><b>{{ $t->name }}</b> <span class="muted">· {{ $templates->firstWhere('id', $t->pos_role_template_id)->name ?? 'no till rights' }} · opens on {{ \App\Services\BaseDesignations::HOMES[$t->pos_home] ?? 'Advanced menu' }} · {{ is_array($t->pos_menu) ? count($t->pos_menu).' menu buttons' : 'full menu' }}</span> @unless($t->is_active)<span class="muted">(off)</span>@endunless</summary>
@if($mg)<form method="post" action="{{ route('hr.title') }}" style="margin:8px 0">@csrf<input type="hidden" name="id" value="{{ $t->id }}"><input type="hidden" name="pos_menu_present" value="1">
<label>Name</label><input name="name" value="{{ $t->name }}" maxlength="80" required>
@if($ap)
<label>Till rights it gives</label><select name="pos_role_template_id"><option value="">None</option>@foreach($templates as $tp)<option value="{{ $tp->id }}" {{ (int) $t->pos_role_template_id === $tp->id ? 'selected' : '' }}>{{ $tp->name }} ({{ count($tp->permissions) }})</option>@endforeach</select>
<label>Till opens on</label><select name="pos_home">@foreach(\App\Services\BaseDesignations::HOMES as $k => $lab)<option value="{{ $k }}" {{ ($t->pos_home ?? 'menu') === $k ? 'selected' : '' }}>{{ $lab }}</option>@endforeach</select>
<label>Advanced menu</label><select name="pos_menu_mode"><option value="all" {{ is_array($t->pos_menu) ? '' : 'selected' }}>Everything their rights allow</option><option value="limited" {{ is_array($t->pos_menu) ? 'selected' : '' }}>Only these buttons</option></select>
<div style="columns:2;margin:6px 0">@foreach(\App\Services\BaseDesignations::MENU as $id => $lab)<label style="display:block;font-weight:400"><input type="checkbox" name="pos_menu[]" value="{{ $id }}" {{ in_array($id, (array) $t->pos_menu, true) ? 'checked' : '' }} {{ $id === 'team.personal_page' ? 'disabled checked' : '' }}> {{ $lab }}</label>@endforeach</div>
@endif
<input type="hidden" name="is_active" value="0"><label><input type="checkbox" name="is_active" value="1" {{ $t->is_active ? 'checked' : '' }}> In use</label> <button class="btn primary">Save</button></form>@endif</details>@endforeach
@if($mg)<form method="post" action="{{ route('hr.title') }}" class="inline" style="margin-top:8px">@csrf<input type="text" name="name" maxlength="80" required placeholder="New designation" style="width:180px;display:inline-block"> <button class="btn">Add</button></form>
<form method="post" action="{{ route('hr.title.restore') }}" style="margin-top:8px">@csrf<button class="btn">Restore base designations</button> <span class="muted">Waiter, Cashier, Host/Hostess, Supervisor, Manager: adds what is missing, changes nothing that exists.</span></form>@endif</div></div>
@if($mg && auth()->user()->allows('hr.approve'))<div class="card"><h3 style="margin-top:0">Who settles bills at the till</h3>
<p class="muted">The cashier is whoever settles the first order of a shift. They stay cashier until the cashier is changed or they clock out. By default only the cashier can settle bills.</p>
<form method="post" action="{{ route('hr.settlement') }}">@csrf
<label style="font-weight:400"><input type="checkbox" name="multi" value="1" {{ \App\Models\Setting::get('pos_multi_cashier') === '1' ? 'checked' : '' }}> Allow more than one cashier to settle bills on the same shift</label>
<label style="font-weight:400"><input type="checkbox" name="managers" value="1" {{ \App\Models\Setting::get('pos_managers_settle') !== '0' ? 'checked' : '' }}> Managers and the owner can settle bills too</label>
<button class="btn primary">Save</button></form></div>@endif
<div class="card"><h3 style="margin-top:0">POS role templates</h3>
<p class="muted">A template is a base POS role plus the actions that person may do on the POS. Only approvers change templates; a manager-level template can only be given by an approver.</p>
@foreach($templates as $t)<details style="margin-bottom:8px"><summary><b>{{ $t->name }}</b> <code>{{ $t->code }}</code> · {{ $t->pos_role }} · {{ count($t->permissions) }} permissions @unless($t->is_active)<span class="muted">(off)</span>@endunless</summary>
@if($u->allows('hr.approve'))@include('hr._template_form', ['t' => $t])@else<div class="muted">{{ implode(', ', $t->permissions) }}</div>@endif</details>@endforeach
@if($u->allows('hr.approve'))<details><summary><b>New template</b></summary>@include('hr._template_form', ['t' => null])</details>@endif</div>
@endsection
