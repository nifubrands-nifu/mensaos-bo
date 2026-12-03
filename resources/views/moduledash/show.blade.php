@extends('layouts.app')
@section('title', $title)
@section('content')
<div class="row" style="align-items:end;gap:12px"><div><h1>{{ $title }}</h1><p class="sub">{{ $sub }}</p></div>
@if($sites->count() > 1)<form method="get" style="margin-left:auto"><label>Site</label><select name="site" onchange="this.form.submit()"><option value="">All my sites</option>@foreach($sites as $s)<option value="{{ $s->id }}" {{ $siteId === $s->id ? 'selected' : '' }}>{{ $s->name }}</option>@endforeach</select></form>@endif</div>
<div class="tiles">
@foreach($tiles as $t)
@if($t['url'])<a class="tile" href="{{ $t['url'] }}"><span class="tl-l">{{ $t['label'] }}</span><span class="tl-v">{{ $t['value'] }}</span>@if($t['sub'])<span class="tl-s">{{ $t['sub'] }}</span>@endif<em class="tl-go">→</em></a>@else<div class="tile"><span class="tl-l">{{ $t['label'] }}</span><span class="tl-v">{{ $t['value'] }}</span>@if($t['sub'])<span class="tl-s">{{ $t['sub'] }}</span>@endif</div>@endif
@endforeach
</div>
<div class="chart-row">
@foreach($charts as $c)@include('partials.chart', $c)@endforeach
</div>
@if(!empty($links))<div class="card"><h3 style="margin-top:0">Shortcuts</h3><p style="display:flex;flex-wrap:wrap;gap:8px">@foreach($links as [$label, $url])<a class="btn" href="{{ $url }}">{{ $label }}</a>@endforeach</p></div>@endif
@endsection
