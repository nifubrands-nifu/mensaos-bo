{{-- Vars: $stock, $existing (price list lines or empty) --}}
@php($rowsN = max(8, $existing->count() + 3))
<table class="nodt"><tr><th>Item</th><th>Price per unit</th><th>Minimum quantity</th><th>Supplier's code</th></tr>
@for($k = 0; $k < $rowsN; $k++)@php($ex = $existing[$k] ?? null)<tr><td><select name="lines[{{ $k }}][stock_item_id]"><option value="">–</option>@foreach($stock as $s)<option value="{{ $s->id }}" {{ $ex && $ex->stock_item_id === $s->id ? 'selected' : '' }}>{{ $s->name }} ({{ $s->code }}, {{ $s->unit }})</option>@endforeach</select></td>
<td><input type="text" name="lines[{{ $k }}][price]" size="9" value="{{ $ex ? number_format($ex->price_cents / 100, 2, '.', '') : '' }}"></td>
<td><input type="number" step="0.001" min="0" name="lines[{{ $k }}][min_qty]" size="8" value="{{ $ex && $ex->min_qty > 0 ? $ex->min_qty + 0 : '' }}"></td>
<td><input type="text" name="lines[{{ $k }}][supplier_code]" maxlength="60" size="14" value="{{ $ex?->supplier_code }}"></td></tr>@endfor</table>
