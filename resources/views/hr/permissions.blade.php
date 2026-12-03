@extends('layouts.app')
@section('title', 'Till permissions')
@section('content')
@include('access._nav')
<h1>Till permissions</h1>
<p class="muted">Whatever is not permitted is forbidden. Each role holds a permission as <b>Permitted</b>, <b>Forbidden</b> or <b>Default</b> (same as forbidden). Click a cell to change it: Default, Permitted, Forbidden. People follow their role and can carry their own settings, which win. The Owner always holds every permission, as does the System Admin.</p>
@include('hr._perm_style')
@if($errors->any())<div class="flash bad">{{ $errors->first() }}</div>@endif
@if(session('ok'))<div class="flash ok">{{ session('ok') }}</div>@endif
<div class="row" style="gap:12px;flex-wrap:wrap;align-items:center;margin-bottom:10px">
 <div class="pm-legend"><span class="pm-allow">Permitted</span><span class="pm-deny">Forbidden</span><span class="pm-default">Default</span></div>
 <input id="pmq" type="search" placeholder="Find a permission..." style="width:220px;display:inline-block">
 <a class="btn" href="{{ route('hr.perms.people') }}">People &amp; personal settings</a>
 <a class="btn" href="{{ route('hr.setup') }}">Role templates</a>
</div>
@if($can)
<form method="get" action="{{ route('hr.perms.insert') }}" class="card" style="margin-bottom:10px"><b>Copy permissions</b> from
 <select name="from" style="width:auto;display:inline-block">@foreach($roles as $t)<option value="{{ $t->id }}">{{ $t->name }}</option>@endforeach</select>
 to <select name="to" style="width:auto;display:inline-block">@foreach($roles->where('is_system', false) as $t)<option value="{{ $t->id }}">{{ $t->name }}</option>@endforeach</select>
 <button class="btn">Preview insert</button> <span class="muted">Where the target says the opposite you choose what to keep.</span></form>
@endif
<div class="pm-wrap"><table class="pm nodt" id="pm">
<thead><tr><th class="pn">Permission</th>@foreach($roles as $t)<th title="{{ $t->code }}">{{ $t->name }}<div class="muted" style="color:#9fb2c8;font-weight:400" id="cnt{{ $t->id }}">{{ count(\App\Services\PosPermissions::roleGrants($t)) }} permitted</div></th>@endforeach</tr></thead>
<tbody>
@foreach($groups as $g => $codes)
<tr class="pg"><td class="pn" style="background:#DBF2FC">{{ $g }}</td>@foreach($roles as $t)<td style="background:#DBF2FC;text-align:center" class="pm-g">@if($can && ! $t->is_system)<button data-grp="{{ $g }}" data-role="{{ $t->id }}" data-st="allow" title="Permit the whole group">✓</button><button data-grp="{{ $g }}" data-role="{{ $t->id }}" data-st="deny" title="Forbid the whole group">✗</button><button data-grp="{{ $g }}" data-role="{{ $t->id }}" data-st="default" title="Clear the group">○</button>@endif</td>@endforeach</tr>
@foreach($codes as $c)
<tr data-find="{{ strtolower($c.' '.$catalog[$c]) }}"><td class="pn"><code>{{ $c }}</code> <span class="muted">{{ $catalog[$c] }}</span></td>
@foreach($roles as $t)@php($st = $cells[$t->id][$c] ?? 'default')<td><div class="pm-cell pm-{{ $st }} {{ $t->is_system ? 'lock' : (! $can ? 'ro' : '') }}" data-role="{{ $t->id }}" data-code="{{ $c }}" data-st="{{ $st }}">{{ $st === 'allow' ? '✓' : ($st === 'deny' ? '✗' : '') }}</div></td>@endforeach</tr>
@endforeach
@endforeach
</tbody></table></div>
<script>
(function(){
var tok='{{ csrf_token() }}',can={{ $can ? 'true' : 'false' }},next={default:'allow',allow:'deny',deny:'default'};
var sym={allow:'✓',deny:'✗',default:''};
function post(url,data,ok){var f=new FormData();for(var k in data)f.append(k,data[k]);f.append('_token',tok);
 fetch(url,{method:'POST',body:f,headers:{'Accept':'application/json'}}).then(function(r){return r.json()}).then(function(j){if(!j.ok){alert(j.error||'Not saved');return}ok(j)}).catch(function(){alert('Not saved: the Back Office cannot be reached.')})}
function paint(el,st){el.className=el.className.replace(/pm-(allow|deny|default)/,'pm-'+st);el.dataset.st=st;el.textContent=sym[st]}
document.getElementById('pm').addEventListener('click',function(e){
 var c=e.target.closest('.pm-cell'),g=e.target.closest('button[data-grp]');
 if(c&&can&&!c.classList.contains('lock')){post('{{ route('hr.perms.cell') }}',{role:c.dataset.role,code:c.dataset.code,status:next[c.dataset.st]},function(j){paint(c,j.status);document.getElementById('cnt'+c.dataset.role).textContent=j.count+' permitted'})}
 if(g){post('{{ route('hr.perms.group') }}',{role:g.dataset.role,group:g.dataset.grp,status:g.dataset.st},function(j){
  document.querySelectorAll('.pm-cell[data-role="'+g.dataset.role+'"]').forEach(function(el){paint(el,j.cells[el.dataset.code]||'default')});document.getElementById('cnt'+g.dataset.role).textContent=j.count+' permitted'})}
});
document.getElementById('pmq').addEventListener('input',function(){var q=this.value.toLowerCase();document.querySelectorAll('#pm tr[data-find]').forEach(function(r){r.style.display=r.dataset.find.indexOf(q)<0?'none':''})});
})();
</script>
@endsection
