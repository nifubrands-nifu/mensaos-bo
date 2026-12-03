@extends('layouts.app')
@section('title', 'Suppliers')
@section('content')
<h1>Suppliers</h1>
<p class="sub">Who you buy from. A supplier that is switched off cannot be put on new orders; old orders keep their history.</p>
@if($canEdit)
<form method="post" action="{{ route('purchasing.suppliers.save') }}" class="card" style="max-width:760px">@csrf
@if($edit)<input type="hidden" name="id" value="{{ $edit->id }}">@endif
<h3 style="margin-top:0">{{ $edit ? 'Edit '.$edit->name : 'New supplier' }}</h3>
<div class="row" style="gap:12px;flex-wrap:wrap">
<div style="flex:2;min-width:200px"><label>Name</label><input type="text" name="name" value="{{ old('name', $edit->name ?? '') }}" required></div>
<div style="flex:1;min-width:160px"><label>Contact person</label><input type="text" name="contact" value="{{ old('contact', $edit->contact ?? '') }}"></div>
<div style="flex:1;min-width:160px"><label>Email</label><input type="email" name="email" value="{{ old('email', $edit->email ?? '') }}"></div>
<div style="flex:1;min-width:140px"><label>Phone</label><input type="text" name="phone" value="{{ old('phone', $edit->phone ?? '') }}"></div>
<div style="width:140px"><label>Payment terms (days)</label><input type="number" name="payment_terms_days" min="0" max="365" value="{{ old('payment_terms_days', $edit->payment_terms_days ?? 0) }}"></div></div>
<div class="row mt" style="gap:12px;flex-wrap:wrap"><div><label>Pay on (after the delay)</label><select name="payment_weekday"><option value="">Any day</option>@foreach([1 => 'Monday', 2 => 'Tuesday', 3 => 'Wednesday', 4 => 'Thursday', 5 => 'Friday', 6 => 'Saturday', 7 => 'Sunday'] as $k => $l)<option value="{{ $k }}" {{ (string) old('payment_weekday', $edit->payment_weekday ?? '') === (string) $k ? 'selected' : '' }}>{{ $l }}</option>@endforeach</select></div>
<div style="flex:1;min-width:260px"><label>Price control against the agreed prices</label><select name="price_control">@foreach(\App\Services\SupplierTerms::CONTROLS as $k => $l)<option value="{{ $k }}" {{ old('price_control', $edit->price_control ?? 'off') === $k ? 'selected' : '' }}>{{ $l }}</option>@endforeach</select></div></div>
<div class="row mt" style="gap:12px;flex-wrap:wrap;align-items:end"><div><label>Tax PIN</label><input type="text" name="tax_pin" maxlength="15" value="{{ old('tax_pin', $edit->tax_pin ?? '') }}" style="width:160px"></div>
<div><label>Withholding code</label><select name="wht_code_id"><option value="">None</option>@foreach(\App\Models\TaxCode::where('kind', 'wht')->orderBy('code')->get() as $w)<option value="{{ $w->id }}" {{ (string) old('wht_code_id', $edit->wht_code_id ?? '') === (string) $w->id ? 'selected' : '' }}>{{ $w->code }} ({{ $w->rate_pct + 0 }}%)</option>@endforeach</select></div>
<div><label><input type="checkbox" name="vat_exempt" value="1" {{ old('vat_exempt', $edit->vat_exempt ?? false) ? 'checked' : '' }}> VAT exempt supplier</label></div></div>
<label class="mt"><input type="checkbox" name="is_active" value="1" {{ old('is_active', $edit->is_active ?? true) ? 'checked' : '' }}> Active</label>
<p class="mt"><button class="btn primary">Save supplier</button> @if($edit)<a class="btn" href="{{ route('purchasing.suppliers') }}">Cancel</a>@endif</p></form>
@endif
<div class="card"><table><thead><tr><th>Name</th><th>Contact</th><th>Email</th><th>Phone</th><th class="n">Terms</th><th>Status</th><th></th></tr></thead><tbody>
@foreach($rows as $s)<tr><td>{{ $s->name }}</td><td>{{ $s->contact }}</td><td>{{ $s->email }}</td><td>{{ $s->phone }}</td><td class="n">{{ $s->payment_terms_days }} d</td><td>{!! $s->is_active ? 'Active' : '<span class="badge off">Off</span>' !!}</td><td>@if($canEdit)<a href="{{ route('purchasing.suppliers', ['edit' => $s->id]) }}">Edit</a>@endif</td></tr>@endforeach</tbody></table>
@if($rows->isEmpty())<p class="muted">No suppliers yet.</p>@endif</div>
@endsection
