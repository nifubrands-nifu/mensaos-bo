@extends('layouts.app')
@section('title', 'Storage transfers')
@section('content')
<h1>Transfers between storages</h1>
<p class="sub">Move stock inside one site (store to kitchen, kitchen to bar). It posts at once, the cost goes with the stock, and a transfer can be voided with a reason while the stock is still in the receiving storage. Transfers between sites are under Transfers.</p>
@if($errors->has('form'))<div class="card err">{{ $errors->first('form') }}</div>@endif
@if($can)<form method="post" action="{{ route('docs.storage_transfers.post') }}" class="card">@csrf<input type="hidden" name="token" value="{{ $token }}"><h3 style="margin-top:0">New transfer</h3>
<div class="row" style="gap:12px;flex-wrap:wrap;align-items:end"><div><label>Site</label><select name="site_id">@foreach($sites as $s)<option value="{{ $s->id }}">{{ $s->name }}</option>@endforeach</select></div>
<div><label>From</label><select name="from_storage_id"><option value="">Main</option>@foreach($storages as $st)<option value="{{ $st->id }}">{{ $siteNames[$st->site_id] ?? '' }} · {{ $st->name }}</option>@endforeach</select></div>
<div><label>To</label><select name="to_storage_id">@foreach($storages as $st)<option value="{{ $st->id }}">{{ $siteNames[$st->site_id] ?? '' }} · {{ $st->name }}</option>@endforeach</select></div>
<div style="flex:1;min-width:200px"><label>Note</label><input type="text" name="note" maxlength="255"></div></div>
@include('docs._lines', ['existing' => collect(), 'credit' => false, 'n' => 5])
<p class="mt"><button class="btn primary">Post transfer</button></p></form>@endif
<div class="card"><table><thead><tr><th>No.</th><th>When</th><th>From → to</th><th>Items</th><th>Status</th><th></th></tr></thead><tbody>
@foreach($rows as $t)<tr><td>{{ $t->number }} @include('documents._print', ['type' => 'storage_transfer', 'id' => $t->id])</td><td>{{ $t->created_at->format('Y-m-d H:i') }}</td><td>{{ $storageNames[$t->from_storage_id] ?? '?' }} → {{ $storageNames[$t->to_storage_id] ?? '?' }}</td>
<td>{{ $t->lines->map(fn($l) => ($items[$l->stock_item_id] ?? '?').' '.($l->qty + 0))->implode(', ') }}</td><td>{{ $t->status === 'voided' ? 'Voided: '.$t->void_reason : ($t->type === 'return' ? 'Posted (returned stock)' : 'Posted') }}</td>
<td>@if($can && $t->status === 'posted')<form method="post" action="{{ route('docs.storage_transfers.void', $t) }}" class="row" style="gap:6px">@csrf<input type="text" name="reason" placeholder="Reason" required maxlength="255" size="14"><button class="btn">Void</button></form>
@if($t->type === 'transfer')<details style="margin-top:6px"><summary class="btn small">Send back</summary><form method="post" action="{{ route('docs.storage_transfers.return', $t) }}" style="margin-top:6px;min-width:240px">@csrf<p class="muted">Quantities to send back to where they came from.</p>@foreach($t->lines as $k => $l)<div>{{ $items[$l->stock_item_id] ?? '?' }} <input type="hidden" name="lines[{{ $k }}][stock_item_id]" value="{{ $l->stock_item_id }}"><input type="number" step="0.001" min="0" name="lines[{{ $k }}][qty]" value="" placeholder="max {{ $l->qty + 0 }}" size="8"></div>@endforeach<label>Note</label><input name="note" maxlength="255"><div style="margin-top:6px"><button class="btn">Send back</button></div></form></details>@endif
@endif</td></tr>@endforeach</tbody></table>
@if($rows->isEmpty())<p class="muted">No transfers yet.</p>@endif</div>
@endsection
