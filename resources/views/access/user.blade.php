@extends('layouts.app')
@section('title','Access: '.$u->name)
@section('content')
<h1>Access: {{ $u->name }}</h1><p class="sub">{{ $u->email }} · main designation <strong>{{ $u->role }}</strong>@if($u->isOwner()) · owner: everything @endif · <a href="{{ route('users.edit', $u) }}">edit user</a></p>
@include('access._nav')
<p><a class="btn sm" href="{{ route('hr.perms.person', ['user', $u->id]) }}">Till (POS) rights for {{ $u->name }}</a></p>
@if(session('ok'))<div class="flash ok">{{ session('ok') }}</div>@endif
@php($can = auth()->user()->allows('access.manage') && auth()->id() !== $u->id)
@if(auth()->id() === $u->id)<div class="flash bad">This is you. You can see your access but not change it; ask another administrator.</div>@endif
@php($pend = $overrides->where('status', 'pending'))
@if($pend->count())<div class="card"><h2>Waiting for a second person</h2>@foreach($pend as $o)<form method="post" action="{{ route('access.decide', $o) }}" class="row" style="gap:8px;align-items:center;margin-bottom:6px">@csrf<div><code>{{ $o->permission }}</code> Allow, asked by {{ $o->creator?->name ?? '?' }}: "{{ $o->reason }}"</div>
@if(auth()->user()->allows('access.manage') && $o->created_by !== auth()->id())<input type="text" name="reason" placeholder="Reason" required style="width:180px"><button class="btn primary" name="decision" value="approve">Approve</button><button class="btn" name="decision" value="reject">Reject</button>@else<span class="muted">needs someone else to decide</span>@endif</form>@endforeach</div>@endif

<div class="card"><h2>Extra designations</h2><p class="muted">On top of the main one. Optionally for a period and for chosen sites only. Everything in them is added; a Deny anywhere still wins.</p>
<form method="post" action="{{ route('access.user.designations', $u) }}">@csrf
@php($ex = $extras->values()->all())@for($i = 0; $i < count($ex) + 2; $i++)@php($x = $ex[$i] ?? null)
<div class="row" style="gap:8px;flex-wrap:wrap;align-items:end;margin-bottom:6px"><div><label>Designation</label><select name="extra[{{ $i }}][designation_id]" {{ $can ? '' : 'disabled' }}><option value="">—</option>@foreach($designations->where('code', '!=', $u->role) as $d)<option value="{{ $d->id }}" {{ $x && $x->designation_id === $d->id ? 'selected' : '' }}>{{ $d->name }}</option>@endforeach</select></div>
<div><label>From</label><input type="date" name="extra[{{ $i }}][valid_from]" value="{{ $x?->valid_from?->toDateString() }}" {{ $can ? '' : 'disabled' }}></div><div><label>Until</label><input type="date" name="extra[{{ $i }}][valid_to]" value="{{ $x?->valid_to?->toDateString() }}" {{ $can ? '' : 'disabled' }}></div>
<div><label>Only at</label><select multiple name="extra[{{ $i }}][site_ids][]" size="2" {{ $can ? '' : 'disabled' }}>@foreach($sites as $s)<option value="{{ $s->id }}" {{ $x && in_array($s->id, $x->site_ids ?? []) ? 'selected' : '' }}>{{ $s->name }}</option>@endforeach</select></div></div>@endfor
@if($can)<label>Why?</label><input type="text" name="reason" required maxlength="255" style="max-width:420px"> <button class="btn primary">Save extra designations</button>@endif</form></div>

<form method="post" action="{{ route('access.user.overrides', $u) }}">@csrf
<div class="card"><h2>Personal exceptions and what they get</h2><p class="muted">Inherit = whatever the designations give. A personal <strong>Allow</strong> needs an end date{{ $maxDays ? " within {$maxDays} days" : '' }}; a critical Allow also needs a second person to approve. A personal <strong>Deny</strong> beats everything except owner status.</p>
@if($can)<div class="row" style="gap:8px;flex-wrap:wrap"><div><label>Reason (for every change below)</label><input type="text" name="reason" maxlength="255" style="width:260px"></div><div><label>Allows end on</label><input type="date" name="expires" value="{{ now()->addDays(min($maxDays ?: 30, 30))->toDateString() }}"></div><div><label>Only at (optional)</label><select multiple name="sites[]" size="2">@foreach($sites as $s)<option value="{{ $s->id }}">{{ $s->name }}</option>@endforeach</select></div></div>@endif
@include('hr._perm_style')
<div class="pm-legend" style="margin:8px 0"><span class="pm-allow">Allow</span><span class="pm-deny">Deny</span><span class="pm-default">Inherit</span> <span class="muted">Click a cell to change it. The buttons on a module do the whole module.</span></div>
<div id="ovwrap">
@foreach($groups as $module => $codes)<details class="mt" {{ collect($codes)->keys()->contains(fn ($c) => isset($overrides[$c])) ? 'open' : '' }}><summary><strong>{{ $module }}</strong> <span class="muted">· {{ collect($codes)->keys()->filter(fn ($c) => ($rows[$c]['allowed'] ?? false))->count() }} of {{ count($codes) }} effective</span></summary>
<div class="pm-g" style="margin-top:6px">@if($can)<button type="button" data-set="allow">✓ Allow all</button><button type="button" data-set="deny">✗ Deny all</button><button type="button" data-set="inherit">Inherit all</button>@endif</div>
<table style="margin-top:6px"><tr><th>Permission</th><th>Effective now</th><th>Why</th><th>Exception</th></tr>
@foreach($codes as $c => $l)@php($o = $overrides[$c] ?? null)@php($cur = $o ? $o->effect : 'inherit')@php($ev = \App\Services\Access\AccessEngine::evaluate($u, $c))
<tr><td>{{ $l }}<br><code>{{ $c }}</code> @if(\App\Services\Access\AccessCatalogue::isCritical($c))<span class="badge off">critical</span>@endif</td><td>{!! $ev['allowed'] ? '<span class="badge ok">yes</span>' : '<span class="badge off">no</span>' !!}</td><td style="font-size:12px">{{ $ev['reason'] }}@if($o)<br>@if($o->status !== 'active')<em>{{ $o->status }}</em> @endif{{ $o->expires_at ? 'until '.$o->expires_at->format('d M Y') : '' }}@endif</td>
<td style="width:110px"><input type="hidden" name="ov[{{ $c }}]" value="{{ $cur }}" {{ $can ? '' : 'disabled' }}><div class="pm-cell ovcell pm-{{ $cur === 'inherit' ? 'default' : $cur }} {{ $can ? '' : 'ro' }}" data-st="{{ $cur }}" role="button" tabindex="0" aria-label="{{ $l }}">{{ $cur === 'allow' ? '✓ Allow' : ($cur === 'deny' ? '✗ Deny' : 'Inherit') }}</div></td></tr>@endforeach</table></details>@endforeach
</div>
@if($can)<script>
(function(){var lab={allow:'✓ Allow',deny:'✗ Deny',inherit:'Inherit'},nx={inherit:'allow',allow:'deny',deny:'inherit'};
function paint(c,st){c.className=c.className.replace(/pm-(allow|deny|default)/,'pm-'+(st==='inherit'?'default':st));c.dataset.st=st;c.textContent=lab[st];c.previousElementSibling.value=st}
var w=document.getElementById('ovwrap');
w.addEventListener('click',function(e){var c=e.target.closest('.ovcell'),b=e.target.closest('button[data-set]');
 if(c)paint(c,nx[c.dataset.st]);
 if(b)b.closest('details').querySelectorAll('.ovcell').forEach(function(x){paint(x,b.dataset.set)})});
w.addEventListener('keydown',function(e){var c=e.target.closest('.ovcell');if(c&&(e.key===' '||e.key==='Enter')){e.preventDefault();c.click()}});})();
</script>@endif
@if($can)<p class="mt"><button class="btn primary">Save exceptions</button> <span class="muted">Only the rows you changed are saved.</span></p>@endif</div></form>

<div class="card"><h2>Recent access changes</h2>@forelse($history as $h)<div style="font-size:13px"><span class="muted">{{ $h->created_at->format('d M Y H:i') }}</span> {{ $h->action }} — {{ $h->reason }}</div>@empty<p class="muted">None yet.</p>@endforelse
<p><a href="{{ route('access.simulate', ['user' => $u->id]) }}">Simulate this person's access</a></p></div>
@endsection
