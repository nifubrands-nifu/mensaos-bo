@extends('layouts.app')
@section('title', 'Guest messages')
@section('content')
<h1>Guest messages</h1>
<p class="sub">Email, SMS and WhatsApp confirmations and reminders. A failed message is retried automatically; "unknown" means the provider may have sent it, so it is never repeated until a person resends it.</p>
@if(session('ok'))<div class="card ok">{{ session('ok') }}</div>@endif
@if($errors->has('form'))<div class="card err">{{ $errors->first('form') }}</div>@endif
<form method="get" class="row" style="gap:12px"><div><label>Status</label><select name="status" onchange="this.form.submit()"><option value="">All</option>@foreach(['queued','sent','failed','unknown'] as $s)<option value="{{ $s }}" {{ request('status') === $s ? 'selected' : '' }}>{{ ucfirst($s) }}</option>@endforeach</select></div>
<div><label>Channel</label><select name="channel" onchange="this.form.submit()"><option value="">All</option>@foreach(\App\Services\GuestMessageService::CHANNELS as $k => $l)<option value="{{ $k }}" {{ request('channel') === $k ? 'selected' : '' }}>{{ $l }}</option>@endforeach</select></div></form>
<div class="card"><table><thead><tr><th>When</th><th>Site</th><th>Message</th><th>Channel</th><th>To</th><th>Status</th><th></th></tr></thead><tbody>
@forelse($rows as $m)<tr><td>{{ $m->created_at->format('d M H:i') }}</td><td>{{ $sites[$m->site_id] ?? '' }}</td><td>{{ \App\Services\GuestMessageService::KINDS[$m->kind] ?? ucfirst($m->kind) }} @if($m->reservation_id)<a href="{{ route('bq.reservation', $m->reservation_id) }}">view</a>@endif<div class="muted">{{ \Illuminate\Support\Str::limit($m->body, 90) }}</div></td>
<td>{{ \App\Services\GuestMessageService::CHANNELS[$m->channel] ?? $m->channel }}</td><td>{{ $m->to }}</td>
<td><span class="badge {{ $m->status === 'sent' ? 'ok' : ($m->status === 'queued' ? 'warn' : 'off') }}">{{ ucfirst($m->status) }}</span>@if($m->last_error)<div class="muted">{{ $m->last_error }}</div>@endif</td>
<td>@if($can && in_array($m->status, ['failed', 'unknown']))<form method="post" action="{{ route('bq.message.resend', $m) }}">@csrf<button class="btn">Resend</button></form>@endif</td></tr>
@empty<tr><td colspan="7" class="muted">No messages yet.</td></tr>@endforelse</tbody></table>{{ $rows->links() }}</div>
@endsection
