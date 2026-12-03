{{-- Vars: $stock, $existing (lines or empty) --}}
@php($rowsN = max(8, $existing->count() + 3))
<table class="nodt"><tr><th>Item</th><th>Quantity wanted</th></tr>
@for($k = 0; $k < $rowsN; $k++)@php($ex = $existing[$k] ?? null)<tr><td><select name="lines[{{ $k }}][stock_item_id]"><option value="">–</option>@foreach($stock as $s)<option value="{{ $s->id }}" {{ $ex && $ex->stock_item_id === $s->id ? 'selected' : '' }}>{{ $s->name }} ({{ $s->code }}, {{ $s->unit }})</option>@endforeach</select></td>
<td><input type="number" step="0.001" min="0" name="lines[{{ $k }}][qty]" size="8" value="{{ $ex ? $ex->qty_requested + 0 : '' }}"></td></tr>@endfor</table>
