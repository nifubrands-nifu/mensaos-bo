@extends('layouts.app')
@section('title', $sop->title)
@section('content')
<div class="toolbar"><div><h1>{{ $sop->title }}</h1><p class="sub" style="margin:0">{{ $v ? 'Version '.$v->number.', published '.$v->published_at?->format('d M Y') : 'Not published yet' }}@if($sop->next_review_on) · review due {{ $sop->next_review_on->format('d M Y') }}@endif</p></div><a class="btn" href="{{ route('sops.edit', $sop) }}">Edit</a></div>
@if(session('ok'))<p class="ok">{{ session('ok') }}</p>@endif
@if($p && $p['required'] > 0)<div class="card"><h3 style="margin-top:0">Acknowledged by {{ $p['done'] }} of {{ $p['required'] }}</h3>
@if($p['missing']->isEmpty())<p class="ok" style="margin:0">Everyone who must read this version has acknowledged it.</p>@else<p class="muted">Still to read this version:</p><p>{{ $p['missing']->pluck('display_name')->implode(', ') }}</p>@endif</div>@endif
<div class="card" style="white-space:pre-wrap;line-height:1.55">{{ $v?->body ?? 'Write and publish a first version to make this visible to staff.' }}</div>
@if($history->count() > 1)<div class="card"><h3 style="margin-top:0">Earlier versions</h3><table class="nodt"><tbody>@foreach($history->where('status', 'archived') as $h)<tr><td>v{{ $h->number }}</td><td>{{ $h->published_at?->format('d M Y') }}</td><td class="muted">{{ $h->change_note }}</td></tr>@endforeach</tbody></table></div>@endif
@endsection
