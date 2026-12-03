@extends('layouts.app')
@section('title', 'Module map')
@section('content')
<h1>Module map</h1>
<p class="sub">The Back Office arranged by module, as in the Modules document. Linked items are built; the rest are planned. {{ $count['built'] }} screens are available to you and {{ $count['planned'] }} are still planned.</p>
@foreach($tree as $m)
<div class="card"><h2 style="margin-top:0">{{ $m['label'] }}</h2><p class="muted">{{ $m['summary'] }}</p>
<div class="row" style="gap:24px;flex-wrap:wrap;align-items:flex-start">
@foreach($m['groups'] as $g)<div style="min-width:240px;flex:1"><h3 style="margin:0 0 6px;font-size:1rem">{{ $g['label'] }}</h3>
@foreach($g['items'] as $it)<div style="padding:2px 0">@if($it['built'])<a href="{{ $it['url'] }}">{{ $it['label'] }}</a>@else<span class="muted">{{ $it['label'] }} · planned</span>@endif @if(! empty($it['note']))<div class="muted" style="font-size:12px">{{ $it['note'] }}</div>@endif</div>@endforeach</div>@endforeach
</div></div>
@endforeach
@endsection
