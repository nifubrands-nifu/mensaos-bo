@extends('layouts.app')
@section('title', 'Stock reports')
@section('content')
<h1>Stock and purchasing reports</h1>
<p class="sub">Every report can be downloaded as CSV. Use the report builder to choose columns, sort, and save your own version. Which ingredients a recipe uses is under Recipes, Where used; what sales should have used is the Usage report.</p>
<div class="card"><table><tbody>@foreach($types as $k => $t)<tr><td style="width:260px"><a href="{{ route('stockreports.show', $k) }}"><b>{{ $t[0] }}</b></a></td><td class="muted">{{ $t[1] }}</td></tr>@endforeach</tbody></table></div>
@if(session('ok'))<p class="ok">{{ session('ok') }}</p>@endif
<div class="card"><h3 style="margin-top:0">Cost method</h3>
<p class="muted" style="margin-top:0">The stock books always carry the moving weighted average. Food cost, Consumption analysis and the comparison also show FIFO and LIFO, worked out from the same movements. This is the method those reports start on; each report lets you pick another.</p>
@php($cm = \App\Services\CostMethodService::default())
<form method="post" action="{{ route('stockreports.method') }}" class="row" style="gap:12px;align-items:end">@csrf<div style="min-width:280px"><select name="method" @disabled(! auth()->user()->allows('purchasing.manage'))>@foreach(\App\Services\CostMethodService::METHODS as $k => $m)<option value="{{ $k }}" {{ $cm === $k ? 'selected' : '' }}>{{ $m[0] }}</option>@endforeach</select></div>@if(auth()->user()->allows('purchasing.manage'))<div><button class="btn">Save</button></div>@endif</form>
<ul class="muted" style="margin:10px 0 0">@foreach(\App\Services\CostMethodService::METHODS as $m)<li><b>{{ $m[0] }}:</b> {{ $m[1] }}</li>@endforeach</ul></div>
<div class="card"><h3 style="margin-top:0">Saved reports</h3>
@if($saved->isEmpty())<p class="muted">None yet. <a href="{{ route('stockreports.builder') }}">Build one</a>.</p>@else
<table><tbody>@foreach($saved as $s)<tr><td><a href="{{ route('stockreports.saved', $s) }}">{{ $s->name }}</a></td><td class="muted">{{ $types[$s->type][0] ?? $s->type }}{{ $s->shared ? ' · shared' : '' }}</td></tr>@endforeach</tbody></table>
<p class="mt"><a class="btn" href="{{ route('stockreports.builder') }}">Report builder</a></p>@endif</div>
@endsection
