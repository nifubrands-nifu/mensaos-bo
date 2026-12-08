@extends('layouts.app')
@section('title', $p ? 'Edit program' : 'New program')
@section('content')
@php($v = fn ($k, $d = '') => old($k, $p?->{$k} ?? $d))
@php($tiers = old('tiers', $p?->tiers ? array_map(fn ($t) => ['name' => $t['name'], 'from' => $t['from_cents'] / 100, 'amount' => $t['amount_cents'] / 100, 'percent' => $t['percent']], $p->tiers) : []))
@php($rules = old('rules', $p?->rules ? array_map(fn ($t) => ['match' => $t['match'], 'every' => $t['every'], 'amount' => $t['amount_cents'] / 100], $p->rules) : []))
<h1>{{ $p ? 'Edit program' : 'New incentive program' }}</h1>
@if($errors->any())<div class="card err">{{ $errors->first() }}</div>@endif
<form method="post" action="{{ $p ? route('incentives.update', $p) : route('incentives.save') }}" class="card">@csrf
<label>Name</label><input name="name" value="{{ $v('name') }}" maxlength="100" required>
<label>Note</label><input name="notes" value="{{ $v('notes') }}" maxlength="255">
<label>Valid from / to (blank = no limit)</label><input type="date" name="starts_on" value="{{ $p?->starts_on?->format('Y-m-d') }}" style="width:auto"> <input type="date" name="ends_on" value="{{ $p?->ends_on?->format('Y-m-d') }}" style="width:auto">
<label>Site</label><select name="site_id"><option value="">Every site</option>@foreach($sites as $s)<option value="{{ $s->id }}" {{ (int) $v('site_id') === $s->id ? 'selected' : '' }}>{{ $s->name }}</option>@endforeach</select>
<label>Type</label><select name="kind"><option value="pay" {{ $v('kind', 'pay') === 'pay' ? 'selected' : '' }}>Pays a bonus</option><option value="info" {{ $v('kind') === 'info' ? 'selected' : '' }}>Information only (never paid)</option></select>
<label>What counts</label><select name="basis">@foreach(\App\Services\IncentiveService::BASES as $k => $l)<option value="{{ $k }}" {{ $v('basis', 'personal') === $k ? 'selected' : '' }}>{{ $l }}</option>@endforeach</select>
<label>Production place (for sales at a place: bar, kitchen, grill; blank = all)</label><input name="place" value="{{ $v('place') }}" maxlength="40">
<label>Only these</label><select name="restrict_on"><option value="none">Everything sold</option><option value="category" {{ $v('restrict_on') === 'category' ? 'selected' : '' }}>These categories</option><option value="item" {{ $v('restrict_on') === 'item' ? 'selected' : '' }}>These items (name or code)</option></select>
<textarea name="restrictions" rows="2" placeholder="One per line">{{ is_array($r = old('restrictions', $p?->restrictions)) ? implode("\n", $r) : $r }}</textarea>
<label>Who takes part</label>
<div style="columns:2">@foreach($titles as $t)<label style="display:block;font-weight:400"><input type="checkbox" name="designations[]" value="{{ $t->id }}" {{ in_array($t->id, (array) old('designations', $p?->designations ?? [])) ? 'checked' : '' }}> {{ $t->name }} (designation)</label>@endforeach</div>
<select name="employees[]" multiple size="6">@foreach($people as $e)<option value="{{ $e->id }}" {{ in_array($e->id, (array) old('employees', $p?->employees ?? [])) ? 'selected' : '' }}>{{ $e->display_name }}</option>@endforeach</select>
<label>How it pays</label><select name="mode">@foreach(\App\Services\IncentiveService::MODES as $k => $l)<option value="{{ $k }}" {{ $v('mode', 'revenue') === $k ? 'selected' : '' }}>{{ $l }}</option>@endforeach</select>
<label>Paid as</label><select name="unit"><option value="percent" {{ $v('unit', 'percent') === 'percent' ? 'selected' : '' }}>Percentage of the amount sold</option><option value="amount" {{ $v('unit') === 'amount' ? 'selected' : '' }}>Fixed amount</option></select>
<label>Per</label><select name="period">@foreach(\App\Services\IncentiveService::PERIODS as $k => $l)<option value="{{ $k }}" {{ $v('period', 'shift') === $k ? 'selected' : '' }}>{{ $l }}</option>@endforeach</select>
<label>Fixed bonus: amount / percent</label><input name="fixed_amount" value="{{ $p ? $p->fixed_cents / 100 : '' }}" style="width:120px;display:inline-block" placeholder="amount"> <input name="fixed_percent" value="{{ $v('fixed_percent') }}" style="width:120px;display:inline-block" placeholder="percent">
<label>Revenue thresholds (sales reach "from"; an amount or a percent is earned)</label>
@for($i = 0; $i < max(4, count($tiers) + 1); $i++)<div><input name="tiers[{{ $i }}][name]" value="{{ $tiers[$i]['name'] ?? '' }}" placeholder="name" style="width:140px;display:inline-block"> <input name="tiers[{{ $i }}][from]" value="{{ $tiers[$i]['from'] ?? '' }}" placeholder="from sales" style="width:120px;display:inline-block"> <input name="tiers[{{ $i }}][amount]" value="{{ $tiers[$i]['amount'] ?? '' }}" placeholder="amount" style="width:100px;display:inline-block"> <input name="tiers[{{ $i }}][percent]" value="{{ $tiers[$i]['percent'] ?? '' }}" placeholder="%" style="width:80px;display:inline-block"></div>@endfor
<label><input type="checkbox" name="progressive" value="1" {{ $p?->progressive ? 'checked' : '' }}> Percent applies from the line that reaches the threshold onward</label>
<label>Quantity rules (an amount for every N sold; match = * for anything, or a category / item)</label>
@for($i = 0; $i < max(3, count($rules) + 1); $i++)<div><input name="rules[{{ $i }}][match]" value="{{ $rules[$i]['match'] ?? '' }}" placeholder="match (* = all)" style="width:160px;display:inline-block"> <input name="rules[{{ $i }}][every]" value="{{ $rules[$i]['every'] ?? '' }}" placeholder="every N" style="width:90px;display:inline-block"> <input name="rules[{{ $i }}][amount]" value="{{ $rules[$i]['amount'] ?? '' }}" placeholder="amount" style="width:100px;display:inline-block"></div>@endfor
<label><input type="checkbox" name="once" value="1" {{ $p?->once ? 'checked' : '' }}> Accrue once per period (only the highest threshold, or one quantity bonus)</label>
<label>Sales at a place are credited</label><select name="share"><option value="everyone">In full to everyone who was clocked in</option><option value="split" {{ $v('share') === 'split' ? 'selected' : '' }}>Divided among them</option></select>
<input type="hidden" name="is_active" value="0"><label><input type="checkbox" name="is_active" value="1" {{ $p ? ($p->is_active ? 'checked' : '') : 'checked' }}> Program is on</label>
<p><button class="btn primary">Save</button> <a class="btn" href="{{ route('incentives.index') }}">Cancel</a></p></form>
@endsection
