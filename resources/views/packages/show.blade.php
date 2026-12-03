@extends('layouts.app')
@section('title','Package v'.$package->version)
@section('content')
<h1>Package v{{ $package->version }} <span class="badge {{ ['published'=>'ok','approved'=>'warn'][$package->status] ?? '' }}">{{ $package->status }}</span></h1>
<p class="sub">{{ $package->notes }} @if($package->rollback_of)<span class="badge warn">Restores v{{ $package->rollback_of }}</span>@endif Checksum <code>{{ substr($package->checksum,0,12) }}</code></p>
<div class="card"><div class="row" style="align-items:center">
@if($package->status === 'draft' && auth()->user()->allows('config.approve'))<form method="post" action="{{ route('packages.approve', $package) }}">@csrf<button class="btn primary">Approve</button></form>@endif
@if($package->status === 'approved' && auth()->user()->allows('config.publish'))<form method="post" action="{{ route('packages.publish', $package) }}">@csrf<button class="btn primary">Publish to all sites</button></form>@endif
@if(in_array($package->status,['draft','approved']) && auth()->user()->allows('config.edit'))<form method="post" action="{{ route('packages.discard', $package) }}">@csrf<button class="btn danger">Discard</button></form>@endif
@if($package->status === 'superseded' && auth()->user()->allows('config.publish'))<form method="post" action="{{ route('packages.rollback', $package) }}" class="row">@csrf<div><label>Why roll back to this version?</label><input type="text" name="reason" required minlength="3"></div><button class="btn danger">Roll back</button></form>@endif
</div></div>
<div class="card"><h2>What it changes{{ $prev ? ' compared with v'.$prev->version : '' }}</h2>
@forelse($diff as $entity => $d)<p><b>{{ config('entities.'.$entity.'.label') ?? ($entity === 'branding' ? 'Logos' : $entity) }}</b><br>
@if($d['added'])<span class="badge ok">Added</span> {{ implode(', ', $d['added']) }}<br>@endif @if($d['changed'])<span class="badge warn">Changed</span> {{ implode(', ', $d['changed']) }}<br>@endif @if($d['removed'])<span class="badge bad">Removed</span> {{ implode(', ', $d['removed']) }}@endif</p>
@empty<p class="muted">{{ $prev ? 'No differences.' : 'First package.' }}</p>@endforelse
<p class="muted">Contents: @foreach($counts as $e => $n){{ config('entities.'.$e.'.label') }} {{ $n }}{{ $loop->last ? '' : ' · ' }}@endforeach</p></div>
@if($acks->isNotEmpty())<div class="card"><h2>Site acknowledgements</h2><table><tr><th>Site</th><th>Terminal</th><th>Result</th><th>When</th></tr>
@foreach($acks as $sid => $rows)@foreach($rows as $a)<tr><td>{{ $sites[$sid]->name ?? $sid }}</td><td>{{ $a->terminal_code ?: '—' }}</td><td><span class="badge {{ $a->result==='applied'?'ok':'bad' }}">{{ $a->result }}</span> {{ $a->error }}</td><td>{{ $a->applied_at?->diffForHumans() }}</td></tr>@endforeach @endforeach</table></div>@endif
@endsection
