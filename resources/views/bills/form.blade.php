@extends('layouts.app')
@section('title', $p ? 'Edit '.$p->name : 'New standing payment')
@section('content')
<h1>{{ $p ? 'Edit '.$p->name : 'New standing payment' }}</h1>
@if($errors->any())<div class="card err">{{ $errors->first() }}</div>@endif
<form method="post" action="{{ $p ? route('bills.template.update', $p) : route('bills.template.create') }}" class="card" style="max-width:820px">@csrf
<div class="row" style="gap:12px;flex-wrap:wrap"><div style="flex:1;min-width:220px"><label>Name</label><input type="text" name="name" maxlength="120" placeholder="Shop rent" value="{{ old('name', $p->name ?? '') }}" required></div>
<div style="flex:1;min-width:220px"><label>Pay to</label><input type="text" name="payee" maxlength="120" placeholder="Landlord, KPLC, Safaricom …" value="{{ old('payee', $p->payee ?? '') }}" required></div></div>
<div class="row" style="gap:12px;flex-wrap:wrap"><div style="flex:1;min-width:200px"><label>Expense category</label><select name="expense_category_id">@foreach($cats as $c)<option value="{{ $c->id }}" {{ (int) old('expense_category_id', $p->expense_category_id ?? 0) === $c->id ? 'selected' : '' }}>{{ $c->name }}</option>@endforeach</select></div>
<div style="flex:1;min-width:200px"><label>Site</label><select name="site_id"><option value="">Head office</option>@foreach($sites as $s)<option value="{{ $s->id }}" {{ (int) old('site_id', $p->site_id ?? 0) === $s->id ? 'selected' : '' }}>{{ $s->name }}</option>@endforeach</select></div>
<div style="flex:1;min-width:200px"><label>Account no. / paybill / meter no.</label><input type="text" name="payee_account" maxlength="80" value="{{ old('payee_account', $p->payee_account ?? '') }}"></div></div>
<div class="row" style="gap:12px;flex-wrap:wrap"><div style="width:170px"><label>Usual amount</label><input type="number" step="0.01" min="0" name="amount" value="{{ old('amount', isset($p) ? $p->amount_cents / 100 : '') }}"></div>
<div style="width:110px"><label>Currency</label><input type="text" name="currency" maxlength="3" value="{{ old('currency', $p->currency ?? 'KES') }}" required></div>
<div style="flex:1;min-width:260px;align-self:end"><label><input type="checkbox" name="is_variable" value="1" {{ old('is_variable', $p->is_variable ?? false) ? 'checked' : '' }}> Metered (water, electricity): the real amount is entered when the bill arrives</label></div></div>
<div class="row" style="gap:12px;flex-wrap:wrap"><div style="width:200px"><label>How often</label><select name="frequency">@foreach($freq as $k => $f)<option value="{{ $k }}" {{ old('frequency', $p->frequency ?? 'monthly') === $k ? 'selected' : '' }}>{{ $f[0] }}</option>@endforeach</select></div>
<div style="width:120px"><label>Due day</label><input type="number" min="1" max="31" name="due_day" value="{{ old('due_day', $p->due_day ?? 5) }}" required></div>
<div style="width:170px"><label>First due month</label><input type="date" name="starts_on" value="{{ old('starts_on', optional($p->starts_on ?? null)->toDateString() ?? now()->startOfMonth()->toDateString()) }}" required></div>
<div style="width:170px"><label>Ends (optional)</label><input type="date" name="ends_on" value="{{ old('ends_on', optional($p->ends_on ?? null)->toDateString()) }}"></div>
<div style="width:150px"><label>Make the bill (days before)</label><input type="number" min="0" max="60" name="lead_days" value="{{ old('lead_days', $p->lead_days ?? 7) }}"></div></div>
<div class="row" style="gap:12px;flex-wrap:wrap"><div style="width:240px"><label>Usually paid by</label><select name="method" id="tmethod">@foreach($methods as $k => $l)<option value="{{ $k }}" {{ old('method', $p->method ?? 'bank') === $k ? 'selected' : '' }}>{{ $l }}</option>@endforeach</select></div>
<div style="flex:1;min-width:240px"><label>Usually paid from</label><select name="financial_account_id" id="tacct"><option value="" data-kind="">Choose when paying</option>@foreach($accounts as $a)<option value="{{ $a->id }}" data-kind="{{ $a->kind }}" {{ (int) old('financial_account_id', $p->financial_account_id ?? 0) === $a->id ? 'selected' : '' }}>{{ $a->name }}</option>@endforeach</select></div></div>
<label>Notes</label><input type="text" name="notes" maxlength="255" value="{{ old('notes', $p->notes ?? '') }}">
<label><input type="checkbox" name="is_active" value="1" {{ old('is_active', $p->is_active ?? true) ? 'checked' : '' }}> Active (makes bills automatically)</label>
<p class="mt"><button class="btn primary">Save</button> <a class="btn" href="{{ route('bills.templates') }}">Cancel</a></p></form>
<script>(function(){var k=@json($kinds),m=document.getElementById('tmethod'),a=document.getElementById('tacct');function f(){var ok=k[m.value]||[];[].forEach.call(a.options,function(o){var v=o.dataset.kind===''||ok.indexOf(o.dataset.kind)>-1;o.hidden=!v;o.disabled=!v;});if(a.selectedOptions[0]&&a.selectedOptions[0].disabled)a.value='';}m.addEventListener('change',f);f();})();</script>
@endsection
