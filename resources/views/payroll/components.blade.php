@extends('layouts.app')
@section('title', 'Pay components')
@section('content')
<h1>Pay components</h1>
<p class="sub">Named allowances and deductions you can attach to people each month (housing allowance, SACCO, staff loan). Taxable earnings go into the PAYE base; non-taxable ones are paid in full.</p>
@if(session('ok'))<p class="ok">{{ session('ok') }}</p>@endif
@if($errors->has('form'))<p class="err">{{ $errors->first('form') }}</p>@endif
<div class="card"><table><thead><tr><th>Code</th><th>Name</th><th>Type</th><th>Taxable</th><th>Active</th><th></th></tr></thead><tbody>
@foreach($rows as $c)<tr><td>{{ $c->code }}</td><td>{{ $c->name }}</td><td>{{ ucfirst($c->kind) }}</td><td>{{ $c->is_taxable ? 'Yes' : '' }}</td><td>{{ $c->is_active ? 'Yes' : 'Off' }}</td><td>@if($canManage)<a href="{{ route('payroll.components', ['edit' => $c->id]) }}">Edit</a>@endif</td></tr>@endforeach</tbody></table>
@if($rows->isEmpty())<p class="muted">None yet.</p>@endif</div>
@if($canManage)
<form method="post" action="{{ route('payroll.component.save') }}" class="card" style="max-width:760px">@csrf @if($edit)<input type="hidden" name="id" value="{{ $edit->id }}">@endif
<h3 style="margin-top:0">{{ $edit ? 'Edit' : 'New' }} component</h3>
<div class="row" style="gap:12px;align-items:end;flex-wrap:wrap"><div><label>Code</label><input type="text" name="code" maxlength="20" value="{{ old('code', $edit->code ?? '') }}" required></div><div><label>Name</label><input type="text" name="name" maxlength="80" value="{{ old('name', $edit->name ?? '') }}" required></div>
<div><label>Type</label><select name="kind"><option value="earning" {{ ($edit->kind ?? '') === 'earning' ? 'selected' : '' }}>Earning</option><option value="deduction" {{ ($edit->kind ?? '') === 'deduction' ? 'selected' : '' }}>Deduction</option></select></div>
<div><input type="hidden" name="is_taxable" value="0"><label><input type="checkbox" name="is_taxable" value="1" {{ ($edit->is_taxable ?? true) ? 'checked' : '' }}> Taxable</label></div>
<div><input type="hidden" name="is_active" value="0"><label><input type="checkbox" name="is_active" value="1" {{ ($edit->is_active ?? true) ? 'checked' : '' }}> Active</label></div><div><button class="btn primary">Save</button></div></div></form>
@endif
@endsection
