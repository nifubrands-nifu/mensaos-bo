@extends('layouts.app')
@section('title', 'Preview price change')
@section('content')
@php $m = fn ($x) => number_format($x, 2); @endphp
<div class="hr"><div class="hr-head"><div><h1>Preview: price change on {{ $list->name }}</h1>
<p class="sub">Nothing has been saved yet. Check every price, then apply.</p></div></div>
@include('costing._nav')
@if(! $res['changes'])<div class="card"><p class="muted" style="margin:0">None of the ticked prices would change.</p></div>
@else
<div class="card" style="overflow-x:auto"><table class="nodt"><thead><tr><th>Menu item</th><th class="n">Now</th><th class="n">New</th><th class="n">Change</th></tr></thead><tbody>
@foreach($res['changes'] as $c)<tr><td>{{ $names[mb_strtolower($c['sku']).'|'.mb_strtolower($c['size'])] ?? $c['sku'] }}{{ $c['size'] !== '' ? ' · '.$c['size'] : '' }}</td><td class="n">{{ $m($c['old']) }}</td><td class="n"><b>{{ $m($c['new']) }}</b></td><td class="n">{{ $c['old'] > 0 ? number_format(($c['new'] - $c['old']) / $c['old'] * 100, 1).'%' : '—' }}</td></tr>@endforeach</tbody></table></div>
<form method="post" action="{{ route('menupricing.bulk') }}" class="mt">@csrf<input type="hidden" name="list" value="{{ $list->code }}">
@foreach($picked as $k)<input type="hidden" name="pick[]" value="{{ $k }}">@endforeach
@foreach(['mode', 'value', 'round'] as $k)<input type="hidden" name="bulk[{{ $k }}]" value="{{ $in[$k] ?? '' }}">@endforeach
<button class="btn primary" name="do" value="apply">Apply {{ count($res['changes']) }} price change{{ count($res['changes']) === 1 ? '' : 's' }}</button> <a class="btn" href="{{ route('menupricing.tree', ['list' => $list->code]) }}">Cancel</a></form>
@endif</div>
@endsection
