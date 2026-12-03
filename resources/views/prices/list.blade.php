@extends('layouts.app')
@section('title', $list->name)
@section('content')
<h1>{{ $list->name }} <span class="badge {{ $list->is_active ? 'ok' : 'off' }}">{{ $list->is_active ? 'Active' : 'Off' }}</span></h1>
<p class="sub">Price list · {{ $count }} price(s). Prices are one per line: <code>sku, size, price</code>. They reach the POS once a package is published.</p>
@if(session('ok'))<div class="card ok">{{ session('ok') }}</div>@endif
@foreach(['form', 'bulk', 'prices'] as $k)@if($errors->has($k))<div class="card err">{{ $errors->first($k) }}</div>@endif @endforeach
@if(count($unpriced))<div class="card" style="border-left:4px solid #d97706"><b>Items with no price on this list</b><div class="sub">{{ implode(', ', $unpriced) }}</div></div>@endif
@if($canEdit)
<form method="post" action="{{ route('prices.bulk', $list) }}" class="card">@csrf
<h3>Change many prices at once</h3>
<div class="row" style="gap:12px;flex-wrap:wrap;align-items:end">
<div><label>By</label><select name="bulk[mode]"><option value="percent" @selected(($bulkIn['mode'] ?? '') !== 'amount')>Percent</option><option value="amount" @selected(($bulkIn['mode'] ?? '') === 'amount')>Amount</option></select></div>
<div><label>Value (minus lowers)</label><input name="bulk[value]" value="{{ $bulkIn['value'] ?? '' }}" placeholder="10"></div>
<div><label>Round to</label><select name="bulk[round]">@foreach($rounding as $k => $v)<option value="{{ $k }}" @selected(($bulkIn['round'] ?? 'none') === (string) $k)>{{ $v }}</option>@endforeach</select></div>
<div><label>Only SKUs containing (comma separated)</label><input name="bulk[skus]" value="{{ $bulkIn['skus'] ?? '' }}"></div>
<div><label>Size</label><input name="bulk[size]" value="{{ $bulkIn['size'] ?? '' }}"></div>
</div>
<div style="margin-top:10px"><button name="do" value="preview" class="btn">Preview</button> <button name="do" value="apply" class="btn primary">Apply</button></div>
</form>
@if($preview)
<div class="card"><b>Preview: {{ count($preview['changes']) }} price(s) would change, {{ $preview['unchanged'] ?? 0 }} unchanged</b>
<table class="mt"><thead><tr><th>SKU</th><th>Size</th><th class="right">Now</th><th class="right">New</th></tr></thead><tbody>
@foreach($preview['changes'] as $c)<tr><td>{{ $c['sku'] }}</td><td>{{ $c['size'] }}</td><td class="right">{{ number_format($c['old'], 2) }}</td><td class="right">{{ number_format($c['new'], 2) }}</td></tr>@endforeach
</tbody></table></div>
@endif
@endif
<form method="post" action="{{ route('prices.save', $list) }}" class="card">@csrf
<h3>Prices</h3>
<textarea name="prices" rows="18" style="width:100%;font-family:monospace" @disabled(! $canEdit)>{{ $text }}</textarea>
@if($canEdit)<div style="margin-top:10px"><button class="btn primary">Save prices</button></div>@endif
</form>
<p><a href="{{ route('prices.schedule') }}">See the price schedule</a></p>
@endsection
