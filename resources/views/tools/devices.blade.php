@extends('layouts.app')
@section('title', 'Devices & printers')
@section('content')
<h1>Tools</h1>
<p class="sub">The devices and printers of each site, and what each till last said about them. Add or change them under <a href="{{ route('config.index', 'device') }}">Devices &amp; printers</a>; the tills get the change within seconds. A device added on a till shows up here by itself.</p>
<div style="display:flex;gap:6px;flex-wrap:wrap;margin-bottom:14px"><a class="btn sm primary" href="{{ route('tools.devices') }}">Status</a><a class="btn sm" href="{{ route('config.index', 'device') }}">Devices &amp; printers</a><a class="btn sm" href="{{ route('config.index', 'place_setup') }}">Production place setup</a></div>
@include('tools._lights')
@forelse($per as $x)
<div class="card"><h2 style="margin-top:0">{{ $x['site']->name }} <span class="muted" style="font-weight:400">{{ $x['site']->code }}</span></h2>
@if($x['uncovered']->isNotEmpty())<p class="notice" style="color:#b45309">No store serves {{ $x['uncovered']->map(fn ($n, $c) => $n.' ('.$c.')')->implode(', ') }} here, so sales made there take no stock. Name a store in its <a href="{{ route('config.index', 'place_setup') }}">Production place setup</a> or list the place on a store.</p>@endif
@if($x['devices']->isEmpty())<p class="muted">No devices yet. {!! $can ? '<a href="'.route('config.create', 'device').'">Add one</a>' : '' !!} or add one on a till.</p>
@else<table><thead><tr><th>Device</th><th>Type</th><th>Address</th><th>Till</th><th>Jobs</th><th>Status</th><th>Last report</th><th></th></tr></thead><tbody>
@foreach($x['devices'] as $row)@php($d = $row['e'])@php($st = $row['state'])<tr><td>{{ $d->name }} <span class="muted">{{ $d->code }}</span>{!! $d->is_active ? '' : ' <span class="badge off">Off</span>' !!}</td>
<td>{{ config('entities.device.fields.type.options')[$d->data['type'] ?? ''] ?? '' }}</td><td>{{ ($d->data['driver'] ?? '') === 'cups' ? ($d->data['queue'] ?? '') : trim(($d->data['host'] ?? '').(isset($d->data['port']) ? ':'.$d->data['port'] : '')) }}</td>
<td>{{ $d->data['terminal'] ?? 'Every till' }}</td><td>{{ collect($d->data['roles'] ?? [])->map(fn ($r) => config('entities.device.fields.roles.options')[$r] ?? $r)->implode(', ') ?: '—' }}</td>
<td>@if($st)<span class="badge {{ $st->status === 'online' ? '' : 'off' }}">{{ ucfirst($st->status) }}</span> <span class="muted">{{ $st->message }}</span>@else<span class="muted">Not reported yet</span>@endif</td>
<td class="muted">{{ $st?->reported_at ? \Illuminate\Support\Carbon::parse($st->reported_at)->diffForHumans() : '—' }}</td><td>@if($can)<a href="{{ route('config.edit', ['device', $d->id]) }}">Edit</a>@if($d->is_active)<form method="post" action="{{ route('tools.test', $d->code) }}" style="display:inline">@csrf<input type="hidden" name="site_id" value="{{ $x['site']->id }}"><button class="btn sm">Test print</button></form>@endif @endif</td></tr>@endforeach</tbody></table>@if($can && $x['devices']->contains(fn ($row) => ($row['e']->data['type'] ?? '') === 'printer' && $row['e']->is_active))<form method="post" action="{{ route('tools.testall') }}" style="margin-top:10px">@csrf<input type="hidden" name="site_id" value="{{ $x['site']->id }}"><button class="btn sm primary">Test print all printers at this site</button> <span class="muted">Each printer prints a short test slip with its name.</span></form>@endif
@endif
<h3>What prints where</h3>
@if($x['setups']->isEmpty())<p class="muted">Nothing set up: tickets use the till's default kitchen printer. {!! $can ? '<a href="'.route('config.create', 'place_setup').'">Set up a production place</a>' : '' !!}</p>
@else<table><thead><tr><th>For</th><th>Store</th><th>Printer</th><th>Duplicates</th><th>Backup</th><th></th></tr></thead><tbody>
@foreach($x['setups'] as $ps)@php($d = $ps->data)<tr><td>{{ ($d['target'] ?? '') === 'place' ? ($places[$d['place'] ?? ''] ?? $d['place']) : (($d['target'] ?? '') === 'kitchen' ? 'Default kitchen printer' : 'Receipts') }}</td><td>{{ $d['storage'] ?? '—' }}</td>
<td>{{ $names[$d['printer'] ?? ''] ?? '—' }}</td><td>{{ collect($d['printer_duplicates'] ?? [])->map(fn ($c) => $names[$c] ?? $c)->implode(', ') ?: '—' }}</td><td>{{ $names[$d['backup_printer'] ?? ''] ?? '—' }}</td><td>@if($can)<a href="{{ route('config.edit', ['place_setup', $ps->id]) }}">Edit</a> <form method="post" action="{{ route('tools.testsetup', $ps->code) }}" style="display:inline">@csrf<input type="hidden" name="site_id" value="{{ $x['site']->id }}"><button class="btn sm">Test this route</button></form>@endif</td></tr>@endforeach</tbody></table>@endif
</div>
@empty<div class="card"><p class="muted">No active sites yet.</p></div>@endforelse
@if($commands->isNotEmpty())<div class="card"><h3 style="margin-top:0">Test prints</h3><table class="nodt"><tr><th>When</th><th>Site</th><th>Device</th><th>Result</th></tr>
@foreach($commands as $c)<tr><td class="muted">{{ \Illuminate\Support\Carbon::parse($c->created_at)->diffForHumans() }}</td><td>{{ $siteNames[$c->site_id] ?? $c->site_id }}</td><td>{{ $c->device_code }}</td><td>@if($c->status === 'pending')<span class="muted">Waiting for the till…</span>@else<span class="badge {{ $c->status === 'done' ? '' : 'off' }}">{{ $c->status === 'done' ? 'Printed' : 'Failed' }}</span> <span class="muted">{{ $c->result }}</span>@endif</td></tr>@endforeach</table></div>@endif
@if($notes->isNotEmpty())<div class="card"><h3 style="margin-top:0">Recent device changes from tills</h3><table class="nodt">
@foreach($notes as $n)<tr><td class="muted">{{ $n->created_at->diffForHumans() }}</td><td>{{ $n->action === 'device.merged' ? 'Merged' : 'Kept Back Office version' }}</td><td>{{ $n->entity_id }}</td><td class="muted">{{ $n->reason }}</td></tr>@endforeach</table></div>@endif
@endsection
