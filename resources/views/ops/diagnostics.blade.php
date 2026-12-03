@extends('layouts.app')
@section('title', 'Diagnostics')
@section('content')
<h1>Diagnostics</h1>
<p class="sub">Find what happened to one request or one thing. Secrets, card numbers and full email addresses are removed from everything shown here.</p>
<form method="get" class="card"><div class="row"><div><label>Correlation id</label><input type="text" name="correlation" value="{{ $c }}" maxlength="40" placeholder="from the page footer, a response header or the audit log"></div>
<div><label>Text, reference or action</label><input type="text" name="q" value="{{ $q }}" maxlength="80"></div><button class="btn primary">Search</button>
@if($canManage)<a class="btn" href="{{ route('ops.bundle') }}">Download support bundle</a>@endif</div></form>
@if($c || $q)<div class="card"><table><thead><tr><th>When</th><th>Source</th><th>Correlation</th><th>What</th><th>Detail</th></tr></thead><tbody>
@foreach($rows as $x)<tr><td>{{ $x['at'] }}</td><td><span class="badge">{{ $x['source'] }}</span></td><td><a href="{{ route('ops.diagnostics', ['correlation' => $x['correlation']]) }}">{{ $x['correlation'] }}</a></td><td>{{ $x['what'] }}</td><td>{{ $x['detail'] }}</td></tr>@endforeach</tbody></table>
@if(empty($rows))<p class="muted">Nothing found.</p>@endif</div>@endif
<div class="card"><h2>Support bundle</h2><p class="muted">One JSON file with versions, health, queue summary, integration status (never credentials), terminals and recent errors. Safe to send to support.</p></div>
@endsection
