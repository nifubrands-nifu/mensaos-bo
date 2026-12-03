@extends('layouts.app')
@section('title', 'New journal')
@section('content')
@php($mode = $mode ?? 'new')
@php($entry = $entry ?? null)
<h1>{{ $mode === 'replace' ? 'Replace '.$entry->number : ($mode === 'draft' ? 'Edit draft '.$entry->number : 'New journal') }}</h1>
@if($mode === 'replace')<p class="sub">The original is reversed and this corrected version is entered as a new journal linked to it. The original is never edited.</p>@endif
<p class="sub">Debits must equal credits. Give the reason: it is kept with the entry. @if(\App\Models\Setting::get('require_second_approver'))Someone else must approve it before it counts.@endif</p>
@if($errors->has('form'))<div class="card err">{{ $errors->first('form') }}</div>@endif
@php($pre = fn ($i, $k) => $entry && isset($entry->lines[$i]) ? ($k === 'debit' ? ($entry->lines[$i]->debit_cents ? number_format($entry->lines[$i]->debit_cents / 100, 2, '.', '') : '') : ($k === 'credit' ? ($entry->lines[$i]->credit_cents ? number_format($entry->lines[$i]->credit_cents / 100, 2, '.', '') : '') : ($entry->lines[$i]->{$k} ?? ''))) : '')
<form method="post" action="{{ $mode === 'replace' ? route('accounting.replace', $entry) : ($mode === 'draft' ? route('accounting.update', $entry) : route('accounting.store')) }}" class="card">@csrf @if($mode === 'draft')@method('PUT')@endif
<div class="row" style="gap:12px;flex-wrap:wrap">
<div style="width:170px"><label>Date</label><input type="date" name="date" value="{{ old('date', $entry && $mode === 'draft' ? $entry->entry_date->toDateString() : now()->toDateString()) }}" required></div>
<div style="flex:2;min-width:220px"><label>Description</label><input type="text" name="description" maxlength="255" value="{{ old('description', $entry->description ?? '') }}" required></div>
<div style="flex:2;min-width:220px"><label>Reason</label><input type="text" name="reason" maxlength="255" value="{{ old('reason', $mode === 'draft' ? ($entry->reason ?? '') : '') }}" required></div></div>
<table class="nodt mt"><tr><th>Account</th><th>Site</th><th class="n">Debit</th><th class="n">Credit</th><th>Memo</th></tr>
@for($i = 0; $i < max(6, $entry ? $entry->lines->count() + 2 : 0); $i++)<tr>
<td><select name="lines[{{ $i }}][account]"><option value=""></option>@foreach($accounts as $a)<option value="{{ $a->id }}" {{ (string) old("lines.$i.account", $pre($i, 'gl_account_id')) === (string) $a->id ? 'selected' : '' }}>{{ $a->code }} {{ $a->name }}</option>@endforeach</select></td>
<td><select name="lines[{{ $i }}][site]"><option value="">Head office</option>@foreach($sites as $s)<option value="{{ $s->id }}" {{ (string) old("lines.$i.site", $pre($i, 'site_id')) === (string) $s->id ? 'selected' : '' }}>{{ $s->name }}</option>@endforeach</select></td>
<td><input type="text" inputmode="decimal" name="lines[{{ $i }}][debit]" value="{{ old("lines.$i.debit", $pre($i, 'debit')) }}" style="width:110px;text-align:right"></td>
<td><input type="text" inputmode="decimal" name="lines[{{ $i }}][credit]" value="{{ old("lines.$i.credit", $pre($i, 'credit')) }}" style="width:110px;text-align:right"></td>
<td><input type="text" name="lines[{{ $i }}][memo]" maxlength="160" value="{{ old("lines.$i.memo", $pre($i, 'memo')) }}"></td></tr>@endfor</table>
<details class="mt"@if($entry) open @endif><summary><b>Dimensions</b> <span class="muted">(optional: company and outlet fill in by themselves from the site)</span></summary>
<div style="overflow:auto"><table class="nodt"><tr><th>Line</th>@foreach($dims as $field => [$label, $opts])<th>{{ $label }}</th>@endforeach<th>Supplier id</th><th>Employee id</th><th>Product category</th></tr>
@for($i = 0; $i < max(6, $entry ? $entry->lines->count() + 2 : 0); $i++)<tr><td>{{ $i + 1 }}</td>@foreach($dims as $field => [$label, $opts])<td><select name="lines[{{ $i }}][{{ $field }}]"><option value=""></option>@foreach($opts as $id => $n)<option value="{{ $id }}" {{ (string) old("lines.$i.$field", $pre($i, $field.'_id')) === (string) $id ? 'selected' : '' }}>{{ $n }}</option>@endforeach</select></td>@endforeach
<td><input type="text" name="lines[{{ $i }}][supplier]" size="6" value="{{ old("lines.$i.supplier", $pre($i, 'supplier_id')) }}"></td><td><input type="text" name="lines[{{ $i }}][employee]" size="6" value="{{ old("lines.$i.employee", $pre($i, 'employee_id')) }}"></td><td><input type="text" name="lines[{{ $i }}][category]" maxlength="60" size="12" value="{{ old("lines.$i.category", $pre($i, 'category')) }}"></td></tr>@endfor</table></div></details>
<p class="mt">@if($mode === 'replace')<button class="btn primary">Reverse and post replacement</button>@elseif($mode === 'draft')<button class="btn primary" name="then" value="submit">Submit</button> <button class="btn" name="then" value="save">Save draft</button>@else<button class="btn primary">Submit journal</button> <button class="btn" name="then" value="draft">Save as draft</button>@endif <a class="btn" href="{{ route('accounting.index') }}">Cancel</a></p></form>
@endsection
