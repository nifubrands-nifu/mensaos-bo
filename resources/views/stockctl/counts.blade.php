@extends('layouts.app')
@section('title', 'Stock counts')
@section('content')
<h1>Stock counts</h1>
<p class="sub">Count what is physically on the shelf. Expected stock is captured when the count starts; after a second person approves, the differences are posted to the stock ledger.</p>
@if($can)<form method="post" action="{{ route('stockctl.count.start') }}" class="card" style="max-width:760px">@csrf<div class="row" style="gap:12px;flex-wrap:wrap;align-items:end">
<div><label>Site</label><select name="site">@foreach($sites as $s)<option value="{{ $s->id }}">{{ $s->name }}</option>@endforeach</select></div>
<div><label>Storage</label><select name="storage_id"><option value="">Whole site</option>@foreach($storages as $st)<option value="{{ $st->id }}">{{ $siteNames[$st->site_id] ?? '' }} · {{ $st->name }}</option>@endforeach</select></div>
<div style="flex:1;min-width:220px"><label>Notes</label><input type="text" name="notes" maxlength="255"></div><div><button class="btn primary">Start a count</button></div></div></form>@endif
<div class="card"><table><thead><tr><th>Number</th><th>Site</th><th>Status</th><th>Started</th><th></th></tr></thead><tbody>
@foreach($rows as $c)<tr><td><a href="{{ route('stockctl.count', $c) }}">{{ $c->number }}</a></td><td>{{ $siteNames[$c->site_id] ?? '' }}</td><td>{{ ucfirst($c->status) }}</td><td>{{ $c->created_at?->format('Y-m-d H:i') }}</td><td class="n">@include('documents._print', ['type' => 'stock_count', 'id' => $c->id, 'label' => 'Stock sheet'])</td></tr>@endforeach</tbody></table>
@if($rows->isEmpty())<p class="muted">No counts yet.</p>@endif</div>
@endsection
