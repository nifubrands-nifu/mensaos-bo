@extends('layouts.app')
@section('title', 'Service health')
@section('content')
@php($tone = ['ok' => 'ok', 'warn' => 'warn', 'fail' => 'bad'])
<h1>Service health</h1>
<p class="sub">Checked {{ \Illuminate\Support\Carbon::parse($r['at'])->format('D j M H:i') }}. Reload the page to check again.</p>
<div class="card" style="border-left:6px solid var(--{{ $r['status'] === 'ok' ? 'ok' : ($r['status'] === 'warn' ? 'warn' : 'bad') }})"><h2 style="margin:0">{{ ['ok' => 'Everything is working', 'warn' => 'Needs attention', 'fail' => 'Something is wrong'][$r['status']] }}</h2>
@if($r['alerts'])<ul style="margin:8px 0 0">@foreach($r['alerts'] as $a)<li><b>{{ $a['title'] }}:</b> {{ $a['detail'] }}</li>@endforeach</ul>@endif</div>
<div class="card"><table><thead><tr><th>Check</th><th>Status</th><th>Detail</th></tr></thead><tbody>
@foreach($r['checks'] as $c)<tr><td>{{ $c['title'] }}</td><td><span class="badge {{ $tone[$c['status']] }}">{{ strtoupper($c['status']) }}</span></td><td>{{ $c['detail'] }}</td></tr>@endforeach</tbody></table></div>
<div class="card"><h2>Sites</h2><table><thead><tr><th>Site</th><th class="n">Terminals</th><th>Last seen</th><th>Config versions</th><th class="n">Unsent events</th><th>Status</th></tr></thead><tbody>
@foreach($r['sites'] as $s)<tr><td>{{ $s['site'] }} <span class="muted">{{ $s['code'] }}</span></td><td class="n">{{ $s['terminals'] }}</td><td>{{ $s['last_seen'] ? \Illuminate\Support\Carbon::parse($s['last_seen'])->diffForHumans() : 'never' }}</td>
<td>{{ $s['versions'] ? implode(', ', $s['versions']) : '—' }} @if($s['live'])<span class="muted">(live {{ $s['live'] }})</span>@endif</td><td class="n">{{ $s['backlog'] }}</td>
<td>@if($s['stale'])<span class="badge warn">not connected</span> @endif @if($s['behind'])<span class="badge warn">behind live config</span>@endif @if(! $s['stale'] && ! $s['behind'])<span class="badge ok">ok</span>@endif</td></tr>@endforeach</tbody></table>
@if(empty($r['sites']))<p class="muted">No active sites.</p>@endif</div>
@if($canManage)<form method="post" action="{{ route('ops.notice') }}" class="card">@csrf<h2>Maintenance notice</h2>
<p class="muted">Shown at the top of every Back Office page. Use it to announce a controlled restart or update window. Tills are never restarted from here.</p>
<div class="row"><div style="flex:3"><input type="text" name="notice" maxlength="300" value="{{ $notice }}" placeholder="e.g. Update tonight 23:00–23:30. Tills keep working offline."></div><button class="btn primary">Save</button></div></form>@endif
@endsection
