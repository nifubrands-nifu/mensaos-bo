@extends('layouts.app')
@section('title', $def['label'])
@section('content')
<h1>{{ ['catalog' => 'Catalog', 'tools' => 'Tools'][$def['group'] ?? 'sale'] ?? 'Sale Manager' }}</h1>
<p class="sub">@if(\App\Services\AutoPublisher::enabled())Changes here reach the tills within seconds. If one cannot be sent, the dashboard says why.@else Changes here are drafts. They reach the POS only when a package is prepared, approved and published under <a href="{{ route('packages.index') }}">Publishing</a>.@endif</p>
<div style="display:flex;gap:6px;flex-wrap:wrap;margin-bottom:14px">
@foreach(collect(config('entities'))->reject(fn($d) => $d['hidden'] ?? false)->filter(fn($d) => ($d['group'] ?? 'sale') === ($def['group'] ?? 'sale')) as $k => $d)<a class="btn sm {{ $k === $entity ? 'primary' : '' }}" href="{{ route('config.index', $k) }}">{{ $d['label'] }}</a>@endforeach
</div>
<div class="card"><div class="row" style="align-items:center"><div><h2>{{ $def['label'] }}</h2><p class="muted" style="margin:0">{{ $def['help'] }}</p></div>
@if(auth()->user()->allows('config.edit'))<a class="btn primary" href="{{ route('config.create', $entity) }}">New {{ $def['singular'] }}</a>@endif</div>
@if($entity === 'quick_menu' && auth()->user()->allows('config.edit'))
<form method="post" action="{{ route('config.quickmenu.auto') }}" style="display:flex;gap:10px;align-items:center;flex-wrap:wrap;margin:10px 0">@csrf
<label style="margin:0"><input type="checkbox" name="enabled" value="1" {{ \App\Services\QuickMenuAuto::enabled() ? 'checked' : '' }}> Build "Best sellers" (24 most sold) and "Top earners" (24 highest value) tabs automatically every Monday</label>
<button class="btn sm" name="do" value="save">Save</button><button class="btn sm" name="do" value="now">Build now</button></form>
@endif
@if($nodes !== null)
<div class="treebar"><input type="search" data-tree-search placeholder="Find a {{ $def['singular'] }} or category"><button type="button" class="btn" data-tree-expand>Expand all</button><button type="button" class="btn" data-tree-collapse>Collapse all</button></div>
<table class="mt tree nodt"><thead><tr><th>{{ $entity === 'item' ? 'Category / item' : 'Category' }}</th><th>Code</th><th>Order</th><th>Status</th><th></th></tr></thead><tbody>
@foreach($nodes as $n)
@if($n['kind'] === 'group')@php $g = $n['group']; $e = $g->entry ?? null; @endphp
<tr class="tr-group {{ ($e?->is_active ?? true) ? '' : 'off' }}" data-n="{{ $n['key'] }}" data-p="{{ $n['parent'] }}"><td class="tname"><span class="tind" style="width:{{ $n['depth'] * 20 }}px"></span><button type="button" class="tcaret" aria-label="Open or close">▾</button>{{ $g->name }}<span class="tcount">{{ $n['count'] }}</span></td><td><code>{{ $e?->code }}</code></td><td>{{ $e?->data['position'] ?? '' }}</td><td>@if($e && ! $e->is_active)<span class="badge off">Retired</span>@endif</td>
<td class="right" style="white-space:nowrap">@if($e && auth()->user()->allows('config.edit') && $svc->canTouch(auth()->user(), $e))@if($entity === 'category')<a class="btn sm" href="{{ route('config.create', 'category') }}?parent={{ $e->code }}">+ Subcategory</a> @endif<a class="btn sm" href="{{ route('config.edit', ['category', $e]) }}">Edit</a>@endif</td></tr>
@elseif($entity === 'item') @php $e = $n['row']['e']; @endphp
<tr class="tr-leaf {{ $e->is_active ? '' : 'off' }}" data-n="{{ $n['key'] }}" data-p="{{ $n['parent'] }}"><td class="tname"><span class="tind" style="width:{{ $n['depth'] * 20 }}px"></span><span class="tleaf">•</span>{{ $e->name }}</td><td><code>{{ $e->code }}</code></td><td>{{ $e->data['position'] ?? '' }}</td><td>@unless($e->is_active)<span class="badge off">Retired</span>@endunless</td>
<td class="right" style="white-space:nowrap">@if(auth()->user()->allows('config.edit') && $svc->canTouch(auth()->user(), $e))<a class="btn sm" href="{{ route('config.edit', ['item', $e]) }}">Edit</a> <form class="inline" method="post" action="{{ route('config.toggle', ['item', $e]) }}">@csrf<button class="btn sm {{ $e->is_active ? 'danger' : '' }}">{{ $e->is_active ? 'Retire' : 'Switch on' }}</button></form>@endif</td></tr>
@endif
@endforeach
@if(empty($nodes))<tr><td colspan="5" class="muted">Nothing set up yet.</td></tr>@endif
</tbody></table></div>
@else
<table class="mt"><tr><th>Code</th><th>Name</th>@foreach($def['fields'] as $f)<th>{{ $f['label'] }}</th>@endforeach @if(!empty($def['scope']))<th>Sites</th>@endif<th>Effective</th><th></th></tr>
@forelse($rows as $r)
<tr class="{{ $r->is_active ? '' : 'muted' }}"><td><code>{{ $r->code }}</code></td><td>@if($entity === 'category'){{ str_repeat('— ', substr_count($def['fields']['parent']['options'][$r->code] ?? '', ' > ')) }}@endif{{ $r->name }} @unless($r->is_active)<span class="badge off">Retired</span>@endunless</td>
@foreach($def['fields'] as $k => $f)<td>@php($v = $r->data[$k] ?? null)@if($f['type']==='bool'){{ $v ? 'Yes' : '—' }}@elseif($f['type']==='select'){{ $f['options'][$v] ?? ($v ?: '—') }}@elseif($f['type']==='textarea'){{ \Illuminate\Support\Str::limit(implode('; ', \App\Services\ListText::names($entity === 'size_scale' ? 'sizes' : 'options', $v)), 120) ?: '—' }}@elseif($f['type']==='image'){{ $v ? 'Picture set' : '—' }}@elseif($f['type']==='color')@if($v)<span style="display:inline-block;width:14px;height:14px;border-radius:3px;background:{{ $v }};vertical-align:middle;border:1px solid #0003"></span> {{ $v }}@else—@endif @elseif($f['type']==='multiselect'){{ collect((array) $v)->map(fn($c) => $f['options'][$c] ?? $c)->join('; ') ?: '—' }}@else{{ $v }}@endif</td>@endforeach
@if(!empty($def['scope']))<td>{{ empty($r->site_ids) ? 'All sites' : collect($r->site_ids)->map(fn($i) => $sites[$i]->code ?? $i)->join(', ') }}</td>@endif
<td class="muted">{{ $r->effective_from?->format('Y-m-d H:i') ?? 'now' }}@if($r->effective_to) → {{ $r->effective_to->format('Y-m-d H:i') }}@endif</td>
<td class="right" style="white-space:nowrap">
@if($entity === 'price_list')<a class="btn sm" href="{{ route('prices.show', $r) }}">Prices</a>@endif
@if(in_array($entity, ['device', 'place_setup'], true) && $r->is_active && auth()->user()->allows('config.edit'))@php($testSites = empty($r->site_ids) ? collect($sites) : collect($r->site_ids)->map(fn ($i) => $sites[$i] ?? null)->filter())
<form method="post" action="{{ $entity === 'device' ? route('tools.test', $r->code) : route('tools.testsetup', $r->code) }}" style="display:inline-flex;gap:4px">@csrf<select name="site_id" aria-label="Site" style="width:auto;padding:4px">@foreach($testSites as $ts)<option value="{{ $ts->id }}">{{ $ts->code }}</option>@endforeach</select><button class="btn sm">Test print</button></form>
@endif
@if(auth()->user()->allows('config.edit') && $svc->canTouch(auth()->user(), $r))
<a class="btn sm" href="{{ route('config.edit', [$entity, $r]) }}">Edit</a>
<form class="inline" method="post" action="{{ route('config.toggle', [$entity, $r]) }}">@csrf<button class="btn sm {{ $r->is_active ? 'danger' : '' }}">{{ $r->is_active ? 'Retire' : 'Switch on' }}</button></form>
@endif</td></tr>
@empty<tr><td colspan="{{ 4 + count($def['fields']) }}" class="muted">Nothing set up yet.</td></tr>@endforelse</table></div>
@endif
@endsection
