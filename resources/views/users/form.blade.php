@extends('layouts.app')
@section('title','User')
@section('content')
<h1>{{ $user ? 'Edit user' : 'New user' }}</h1>
<div class="card" style="max-width:560px"><form method="post" action="{{ $user ? route('users.update', $user) : route('users.store') }}">@csrf @if($user) @method('PUT') @endif
<label>Name</label><input type="text" name="name" value="{{ old('name', $user?->name) }}" required>
<label>Username <span class="muted">(optional; signs in with it instead of the email)</span></label><input type="text" name="username" value="{{ old('username', $user?->username) }}" pattern="[A-Za-z0-9._\-]{3,40}" autocomplete="off">
@error('username')<div style="color:#b42318;font-size:13px">{{ $message }}</div>@enderror
<label>Email</label><input type="email" name="email" value="{{ old('email', $user?->email) }}" required>
<label>{{ $user ? 'New password (leave blank to keep)' : 'Password (10+ characters)' }}</label><input type="password" name="password" autocomplete="new-password" {{ $user ? '' : 'required' }}>
<label>Department <span class="muted">(from HR; it reaches the tills, e.g. Kitchen staff can get a KDS code)</span></label><select name="department_id"><option value="">No department</option>@foreach($departments as $d)<option value="{{ $d->id }}" {{ (string) old('department_id', $user?->department_id) === (string) $d->id ? 'selected' : '' }}>{{ $d->name }}</option>@endforeach</select>
<label>Where does this person sign in?</label>
@php($acc = old('access', $user ? ($user->bo_access && $user->pos_access ? 'both' : ($user->pos_access ? 'pos' : 'bo')) : 'bo'))
<div style="display:grid;gap:6px">@foreach(['bo' => 'Back Office only', 'pos' => 'POS (till) only', 'both' => 'Both the Back Office and the POS'] as $k => $l)<label class="check"><input type="radio" name="access" value="{{ $k }}" {{ $acc === $k ? 'checked' : '' }} onchange="posBox()"> {{ $l }}</label>@endforeach</div>
@error('access')<div style="color:#b42318;font-size:13px">{{ $message }}</div>@enderror
<div id="posBox" style="margin-top:8px;padding:10px;border:1px solid var(--line,#d9dde3);border-radius:8px">
<label>POS PIN (4 to 8 digits) {{ $user?->pos_pin_hash ? '— one is set; leave empty to keep it' : '' }}</label><input type="password" name="pos_pin" inputmode="numeric" autocomplete="new-password" maxlength="8">
@error('pos_pin')<div style="color:#b42318;font-size:13px">{{ $message }}</div>@enderror
<label>What they can do at the till <span class="muted">(an Owner always holds every till permission)</span></label><select name="pos_role_template_id"><option value="">Everything a manager can do</option>@foreach($templates as $t)<option value="{{ $t->id }}" {{ (string) old('pos_role_template_id', $user?->pos_role_template_id) === (string) $t->id ? 'selected' : '' }}>{{ $t->name }}</option>@endforeach</select>
<p class="muted" style="margin:6px 0 0">The PIN reaches the till as a hash and is never shown again. It must differ from everyone else's PIN.</p></div>
<label>Back Office role</label><select name="role">@foreach(array_diff(\App\Http\Controllers\UserController::roleCodes($user?->role), ['support']) as $r)<option value="{{ $r }}" {{ old('role', $user?->role ?? 'viewer') === $r ? 'selected' : '' }}>{{ $r }}</option>@endforeach</select>
<label class="check mt"><input type="checkbox" name="all_sites" value="1" {{ old('all_sites', $user?->all_sites) ? 'checked' : '' }}> Can see every site</label>
<label>Otherwise only these sites</label>@foreach($sites as $s)<label class="check"><input type="checkbox" name="sites[]" value="{{ $s->id }}" {{ in_array($s->id, (array) old('sites', $user ? $user->sites->pluck('id')->all() : [])) ? 'checked' : '' }}> {{ $s->name }}</label>@endforeach
@if($user)<label class="check mt"><input type="checkbox" name="is_active" value="1" {{ old('is_active', $user->is_active) ? 'checked' : '' }}> Active</label>@endif
<p class="mt"><button class="btn primary">Save</button> <a class="btn" href="{{ route('users.index') }}">Cancel</a></p></form></div>
<script>function posBox(){var v=document.querySelector('input[name=access]:checked');document.getElementById('posBox').style.display=v&&v.value!=='bo'?'block':'none';}posBox();</script>
@endsection
