@extends('layouts.app')
@section('title','Permission catalogue')
@section('content')
<h1>Permission catalogue</h1><p class="sub">Every permission the Back Office checks, by module, with its risk and which designations hold it. Permissions are defined by the product (each one guards a screen or action); you choose who holds them.</p>
@include('access._nav')
@foreach($groups as $module => $codes)<div class="card"><h2>{{ $module }}</h2><table><tr><th>Permission</th><th>Code</th><th>Risk</th><th>Held by</th></tr>
@foreach($codes as $c => $l)@php($risk = \App\Services\Access\AccessCatalogue::risk($c))<tr><td>{{ $l }}</td><td><code>{{ $c }}</code></td><td>@if($risk === 'critical')<span class="badge off">critical</span>@elseif($risk === 'sensitive')<span class="badge">sensitive</span>@else<span class="muted">standard</span>@endif</td><td>{{ collect($holders[$c] ?? [])->join(', ') ?: '—' }}</td></tr>@endforeach</table></div>@endforeach
<div class="card"><h2>Till (POS) permissions</h2><p class="muted">These are set per till role template under Staff, not here, and are not part of designations yet.</p><table>@foreach($pos as $c => $l)<tr><td><code>{{ $c }}</code></td><td>{{ $l }}</td></tr>@endforeach</table></div>
@endsection
