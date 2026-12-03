@extends('layouts.app')
@section('title', 'Site menu')
@section('content')
<h1>Site menu</h1>
<p class="sub">What each site sells, and a price of its own where it differs from the price lists. Changes are drafts until a package is published under <a href="{{ route('packages.index') }}">Publishing</a>.</p>
@if(! $site)<div class="card"><p class="muted">There are no active sites you can manage yet.</p></div>
@else
<form method="get" action="{{ route('sitemenu.show') }}" class="card" style="display:flex;gap:10px;align-items:center;flex-wrap:wrap"><label style="margin:0">Site</label>
<select name="site" onchange="this.form.submit()">@foreach($sites as $s)<option value="{{ $s->id }}" {{ $s->id === $site->id ? 'selected' : '' }}>{{ $s->name }} ({{ $s->code }})</option>@endforeach</select>
<noscript><button class="btn">Show</button></noscript>
<input type="search" id="menuFilter" placeholder="Filter items…" style="margin-left:auto;min-width:220px" aria-label="Filter items"></form>
<div class="card"><form method="post" action="{{ route('sitemenu.save') }}">@csrf <input type="hidden" name="site" value="{{ $site->id }}">
<table class="nodt" id="menuTable"><tr><th>Item</th><th>Categories</th><th>Sold here</th><th>Price here <span class="muted" style="font-weight:400">(blank = price lists; sizes: Large=5, Small=3)</span></th></tr>
@forelse($grid['items'] as $i)
<tr data-name="{{ mb_strtolower($i['name'].' '.$i['code'].' '.$i['categories']) }}"><td>{{ $i['name'] }} <code>{{ $i['code'] }}</code><input type="hidden" name="codes[]" value="{{ $i['code'] }}"></td>
<td class="muted">{{ $i['categories'] ?: 'Top level' }}</td>
<td><label class="check" style="margin:0"><input type="checkbox" name="available[{{ $i['code'] }}]" value="1" {{ old('codes') ? (old('available.'.$i['code']) ? 'checked' : '') : ($i['available'] ? 'checked' : '') }} {{ $canEdit ? '' : 'disabled' }}> Sold</label>@if($i['wide_off'])<br><span class="badge warn">Also off for several sites</span>@endif</td>
<td><input type="text" name="price[{{ $i['code'] }}]" value="{{ old('price.'.$i['code'], $i['price']) }}" style="width:170px" {{ $canEdit ? '' : 'readonly' }}>@if($i['wide_price'])<br><span class="badge">A multi-site price also applies</span>@endif</td></tr>
@empty<tr><td colspan="4" class="muted">No items yet. Add some under Catalog > Items.</td></tr>@endforelse</table>
@if($canEdit)<p class="mt"><button class="btn primary">Save {{ $site->name }}</button></p>@endif</form></div>
<script>
(function () {
  var f = document.getElementById('menuFilter'); if (!f) return;
  f.addEventListener('input', function () {
    var q = f.value.trim().toLowerCase();
    document.querySelectorAll('#menuTable tr[data-name]').forEach(function (r) { r.style.display = !q || r.getAttribute('data-name').indexOf(q) > -1 ? '' : 'none'; });
  });
})();
</script>
@endif
@endsection
