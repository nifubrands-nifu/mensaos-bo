@extends('layouts.app')
@section('title', 'Import from POS')
@section('content')
<h1>Import the menu from a POS</h1>
<p class="sub">A one-time move of the menu a POS already has into the Back Office: size scales, modifier groups, price lists, the category tree, items and prices. Export the menu file from the POS (your installer or administrator can do this), then paste its contents here or upload it. Anything already here is left alone, so it is safe to run again. After importing, review the <a href="{{ route('config.index', 'category') }}">categories</a> and <a href="{{ route('config.index', 'item') }}">items</a>, then publish a package.</p>
@if($result)<div class="card"><h2>Result</h2>
<p>Created: {{ $result['created']['size_scales'] ?? 0 }} size scales, {{ $result['created']['modifier_groups'] ?? 0 }} modifier groups, {{ $result['created']['price_lists'] }} price lists, {{ $result['created']['categories'] }} categories, {{ $result['created']['items'] }} items, {{ $result['created']['prices'] }} prices.</p>
@if($result['skipped'])<p><b>Not imported ({{ count($result['skipped']) }}):</b></p><ul>@foreach(array_slice($result['skipped'], 0, 50) as $s)<li>{{ $s }}</li>@endforeach</ul>@endif</div>@endif
@if(auth()->user()->allows('config.edit'))<div class="card" style="max-width:820px"><form method="post" action="{{ route('catalog.import.run') }}" enctype="multipart/form-data">@csrf
<label>Catalog file</label><input type="file" name="file" accept=".json,application/json"><label class="mt">…or paste it</label><textarea name="json" rows="10" style="width:100%;font-family:ui-monospace,Menlo,monospace"></textarea>
<p class="mt"><button class="btn primary">Import</button></p></form></div>@else<p class="muted">You may view this page but not import.</p>@endif
@endsection
