@extends('layouts.app')
@section('title', 'Adjustment items')
@section('content')
<h1>Adjustment items</h1>
<p class="sub">Standard non-inventory adjustments for supplier invoices: one-off discounts, self-pickup freight credits, rebates, delivery allowances. They never change stock quantities or item prices. <b>Inventory</b> treatment spreads the amount over the stock received (it moves the cost); <b>Expense</b> books it to the account key shown.</p>
<div class="card"><table class="nodt"><thead><tr><th>Code</th><th>Name</th><th>Category</th><th>Treatment</th><th>Account key</th><th>Active</th><th></th></tr></thead><tbody>
@foreach($rows as $r)<tr><form method="post" action="{{ route('purchasing.adjitems.save') }}">@csrf<input type="hidden" name="id" value="{{ $r->id }}">
<td><input type="text" name="code" value="{{ $r->code }}" maxlength="40" style="width:110px"></td><td><input type="text" name="name" value="{{ $r->name }}" maxlength="80"></td>
<td><select name="category">@foreach(\App\Models\PurchaseAdjustmentItem::CATEGORIES as $k => $v)<option value="{{ $k }}" {{ $r->category === $k ? 'selected' : '' }}>{{ $v }}</option>@endforeach</select></td>
<td><select name="treatment"><option value="inventory" {{ $r->treatment === 'inventory' ? 'selected' : '' }}>Inventory</option><option value="expense" {{ $r->treatment === 'expense' ? 'selected' : '' }}>Expense</option></select></td>
<td><input type="text" name="account_key" value="{{ $r->account_key }}" maxlength="40" style="width:150px"></td><td><input type="checkbox" name="is_active" value="1" {{ $r->is_active ? 'checked' : '' }}></td><td><button class="btn">Save</button></td></form></tr>@endforeach
<tr><form method="post" action="{{ route('purchasing.adjitems.save') }}">@csrf<td><input type="text" name="code" maxlength="40" placeholder="New code" style="width:110px"></td><td><input type="text" name="name" maxlength="80" placeholder="New adjustment item"></td>
<td><select name="category">@foreach(\App\Models\PurchaseAdjustmentItem::CATEGORIES as $k => $v)<option value="{{ $k }}">{{ $v }}</option>@endforeach</select></td><td><select name="treatment"><option value="inventory">Inventory</option><option value="expense">Expense</option></select></td>
<td><input type="text" name="account_key" maxlength="40" style="width:150px"></td><td><input type="checkbox" name="is_active" value="1" checked></td><td><button class="btn primary">Add</button></td></form></tr>
</tbody></table></div>
@endsection
