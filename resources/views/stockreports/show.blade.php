@extends('layouts.app')
@section('title', $title)
@section('content')
<h1>{{ $title }}</h1>
<p class="sub">{{ $meta[1] }}</p>
@if($errors->has('form'))<div class="card err">{{ $errors->first('form') }}</div>@endif
<form method="get" class="card"><div class="row" style="gap:12px;flex-wrap:wrap;align-items:end">@include('stockreports._filters')<div><button class="btn">Show</button>
<a class="btn" href="{{ ($saved ? route('stockreports.saved', $saved) : route('stockreports.show', $type)).'?'.http_build_query(array_filter($f, fn($v) => $v !== null && $v !== '' && $v !== false) + ['csv' => 1]) }}">CSV</a>
@if(! $saved)<a class="btn" href="{{ route('stockreports.builder', ['type' => $type]) }}">Customise</a>@endif</div></div></form>
<div class="card"><table><thead><tr>@foreach($res['columns'] as $k => [$label, $kind])<th class="{{ in_array($kind, ['qty', 'money', 'pct']) ? 'n' : '' }}">{{ $label }}</th>@endforeach</tr></thead><tbody>
@foreach($res['rows'] as $row)<tr>@foreach($res['columns'] as $k => [$label, $kind])@php($v = $row[$k] ?? null)<td class="{{ in_array($kind, ['qty', 'money', 'pct']) ? 'n' : '' }}">@if($v === null || $v === '')@elseif($kind === 'money'){{ number_format($v / 100, 2) }}@elseif($kind === 'qty'){{ round((float) $v, 3) + 0 }}@elseif($kind === 'pct'){{ round((float) $v, 1) }}%@else{{ $v }}@endif</td>@endforeach</tr>@endforeach</tbody></table>
@if(! $res['rows'])<p class="muted">Nothing to show for these choices.</p>@endif
@if($res['note'])<p class="muted mt">{{ $res['note'] }}</p>@endif</div>
@if($saved && $saved->user_id === auth()->id())<form method="post" action="{{ route('stockreports.delete', $saved) }}" class="card">@csrf<button class="btn">Delete this saved report</button></form>@endif
@endsection
