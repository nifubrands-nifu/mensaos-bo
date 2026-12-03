@extends('layouts.app')
@section('title', 'Personal till permissions')
@section('content')
@include('access._nav')
<h1>{{ $name }}</h1>
@include('hr._perm_style')
<p class="muted">Role: <b>{{ $owner ? 'Owner (holds every permission)' : ($template?->name ?? ($everything ? 'none: everything a manager can do' : 'none')) }}</b>. A personal setting overrides the role.</p>
<p><a class="btn" href="{{ route('hr.perms.people') }}">Back</a>
@if($can && count($over))<form method="post" action="{{ route('hr.perms.person.clear', [$type, $id]) }}" style="display:inline">@csrf <button class="btn">Follow the role again ({{ count($over) }} personal)</button></form>@endif</p>
@if($errors->any())<div class="flash bad">{{ $errors->first() }}</div>@endif
@if(session('ok'))<div class="flash ok">{{ session('ok') }}</div>@endif
<div class="pm-wrap"><table class="pm nodt" id="pp"><thead><tr><th class="pn">Permission</th><th>Role gives</th><th>Personal</th><th>Result</th></tr></thead><tbody>
@foreach($groups as $g => $codes)<tr class="pg"><td colspan="4" class="pn" style="background:#DBF2FC">{{ $g }}</td></tr>
@foreach($codes as $c)@php($o = $over[$c] ?? 'default')@php($rg = isset($roleGrants[$c]))
<tr data-code="{{ $c }}"><td class="pn"><code>{{ $c }}</code> <span class="muted">{{ $catalog[$c] }}</span></td>
<td style="text-align:center;padding:0 10px">{{ $rg ? '✓' : '·' }}</td>
<td class="pm-3" style="padding:0 10px;white-space:nowrap">@foreach(['default' => 'Follow role', 'allow' => 'Permitted', 'deny' => 'Forbidden'] as $v => $l)<label><input type="radio" name="p_{{ $c }}" value="{{ $v }}" {{ $o === $v ? 'checked' : '' }} {{ $can ? '' : 'disabled' }}> {{ $l }}</label>@endforeach</td>
<td><div class="pm-cell ro pm-{{ isset($effective[$c]) ? 'allow' : 'deny' }}" id="e_{{ $c }}">{{ isset($effective[$c]) ? 'Permitted' : 'Forbidden' }}</div></td></tr>
@endforeach @endforeach</tbody></table></div>
<script>
(function(){var tok='{{ csrf_token() }}',url='{{ route('hr.perms.person.cell', [$type, $id]) }}',rg={!! json_encode(array_keys($roleGrants)) !!};
document.getElementById('pp').addEventListener('change',function(e){var i=e.target;if(i.type!=='radio')return;var c=i.name.slice(2),f=new FormData();f.append('code',c);f.append('status',i.value);f.append('_token',tok);
fetch(url,{method:'POST',body:f,headers:{'Accept':'application/json'}}).then(function(r){return r.json()}).then(function(j){
 if(!j.ok){alert(j.error||'Not saved');location.reload();return}
 var on=i.value==='allow'||(i.value==='default'&&rg.indexOf(c)>=0),el=document.getElementById('e_'+c);el.className='pm-cell ro pm-'+(on?'allow':'deny');el.textContent=on?'Permitted':'Forbidden'})})})();
</script>
@endsection
