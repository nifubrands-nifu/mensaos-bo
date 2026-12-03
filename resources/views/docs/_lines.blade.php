{{-- rows of item + quantity (+ credit price). Vars: $stock, $existing (collection of lines or empty), $credit (bool), $n (rows) --}}
@php($rowsN = max($n ?? 6, $existing->count() + 2))
<table class="nodt"><tr><th>Item</th><th>Quantity</th>@if($credit ?? false)<th>Credit price each (blank = our cost)</th>@endif</tr>
@for($k = 0; $k < $rowsN; $k++)@php($ex = $existing[$k] ?? null)<tr><td><select name="lines[{{ $k }}][stock_item_id]"><option value="">–</option>@foreach($stock as $s)<option value="{{ $s->id }}" {{ $ex && $ex->stock_item_id === $s->id ? 'selected' : '' }}>{{ $s->name }} ({{ $s->code }}, {{ $s->unit }})</option>@endforeach</select></td>
<td><input type="number" step="0.001" min="0" name="lines[{{ $k }}][qty]" size="8" value="{{ $ex ? $ex->qty + 0 : '' }}"></td>
@if($credit ?? false)<td><input type="number" step="0.01" min="0" name="lines[{{ $k }}][credit_price]" size="8" value="{{ $ex ? number_format($ex->credit_unit_cents / 100, 2, '.', '') : '' }}"></td>@endif</tr>@endfor</table>
