@extends('layouts.app')
@section('title','Imports')
@section('content')
<h1>Master data imports</h1>
<p class="sub">Load products, items, recipes, customers and price lists from a CSV file. Download the template, fill it in, then upload it: you see what would happen first, and nothing is saved until you press Apply. A row that cannot be imported is listed and skipped; the others still go in.</p>
@error('import')<p class="flash bad">{{ $message }}</p>@enderror
@error('file')<p class="flash bad">{{ $message }}</p>@enderror
@if($result)
<div class="card" style="margin-bottom:16px">
 <h2 style="margin-top:0">{{ $types[$type]['label'] }} — {{ $result['applied'] ? 'imported' : 'preview, nothing saved yet' }}</h2>
 <p>
  <b>{{ $result['counts']['new'] }}</b> new · <b>{{ $result['counts']['update'] }}</b> changed · <b>{{ $result['counts']['skip'] }}</b> skipped · <b style="color:{{ $result['counts']['error'] ? '#c0392b' : 'inherit' }}">{{ $result['counts']['error'] }}</b> with errors
 </p>
 @if(! $result['applied'] && $token && ($result['counts']['new'] + $result['counts']['update']) > 0)
 <form method="post" action="{{ route('imports.run', $type) }}">@csrf
  <input type="hidden" name="apply" value="1"><input type="hidden" name="token" value="{{ $token }}">
  @foreach($opts as $k => $v)<input type="hidden" name="{{ $k }}" value="{{ $v }}">@endforeach
  <button class="btn primary">Apply: import {{ $result['counts']['new'] + $result['counts']['update'] }} row{{ ($result['counts']['new'] + $result['counts']['update']) === 1 ? '' : 's' }}</button>
 </form>
 @endif
 @if(count($result['rows']))
 <div style="overflow:auto;max-height:420px;margin-top:10px"><table><tr><th>Line</th><th>Result</th><th>Row</th><th>Note</th></tr>
 @foreach(collect($result['rows'])->sortBy(fn($r) => ['error' => 0, 'skip' => 1, 'update' => 2, 'new' => 3][$r['status']] ?? 4)->take(500) as $r)
  <tr><td>{{ $r['line'] }}</td><td>{{ ['new' => 'New', 'update' => 'Changed', 'skip' => 'Skipped', 'error' => 'Error'][$r['status']] ?? $r['status'] }}</td><td>{{ $r['what'] }}</td><td>{{ $r['note'] }}</td></tr>
 @endforeach
 </table></div>
 @if(count($result['rows']) > 500)<p class="muted">Showing the first 500 of {{ count($result['rows']) }} rows (errors first).</p>@endif
 @endif
</div>
@endif
<div class="grid">
@foreach($types as $k => $t)
<div class="card"><b>{{ $t['label'] }}</b>
 <p class="muted">{{ $t['help'] }}</p>
 <p class="muted">Columns: <code>{{ implode(', ', $t['columns']) }}</code> · <a href="{{ route('imports.template', $k) }}">Download template</a></p>
 <form method="post" action="{{ route('imports.run', $k) }}" enctype="multipart/form-data">@csrf
  @if($k === 'supplier_prices')
   <div class="row"><div><label>Supplier</label><select name="supplier_id" required>@foreach($suppliers as $s)<option value="{{ $s->id }}">{{ $s->name }}</option>@endforeach</select></div>
   <div><label>List name</label><input name="name" placeholder="e.g. Unga Ltd Dec 2026"></div><div><label>Applies from</label><input type="date" name="effective_from" value="{{ now()->toDateString() }}"></div></div>
  @elseif($k === 'menu_prices')
   <div><label>Price list</label><select name="price_list" required>@foreach($priceLists as $l)<option value="{{ $l->code }}">{{ $l->name }}</option>@endforeach</select></div>
  @elseif(in_array($k, ['products', 'items']))
   <label style="display:flex;gap:8px;align-items:center"><input type="checkbox" name="update" value="1"> Update existing rows</label>
  @endif
  <div style="margin-top:8px"><label>CSV file (up to 5 MB, {{ number_format(\App\Services\Imports\ImportHub::MAX_ROWS) }} rows)</label><input type="file" name="file" accept=".csv,text/csv,text/plain"></div>
  <button class="btn primary" style="margin-top:8px">Preview</button>
 </form></div>
@endforeach
</div>
@endsection
