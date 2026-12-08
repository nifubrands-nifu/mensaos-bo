@extends('layouts.app')
@section('title', 'Till advanced menu')
@section('content')
@include('access._nav')
<h1>Till advanced menu</h1>
<p class="muted">The till's advanced menu is split into <b>Team</b>, <b>Guests</b>, <b>Service</b> and <b>Payment</b>. Choose, for each designation, which buttons appear. A waiter might see only <b>Team</b>; a host <b>Team</b> and just the <b>Host stand</b> under Guests. A button also needs the matching till right, so showing a button never gives a right. Personal page always stays. Click a cell to show or hide it; changes apply at once and reach the tills with the next staff update.</p>
@include('hr._perm_style')
<style>.pm-cell.pm-allow::after{content:""}.hd-sel{font-size:11px;width:100%;margin-top:4px}.pm-cell[data-miss="1"].pm-allow{background:#FFD166;color:#5c3b00}.pm-cell[data-miss="1"].pm-allow::after{content:" !"}.full{font-size:11px;font-weight:400;display:block;margin-top:3px;color:#cbd5e1}</style>
<div class="row" style="gap:12px;flex-wrap:wrap;align-items:center;margin-bottom:10px"><div class="pm-legend"><span class="pm-allow">Shown</span><span class="pm-default">Hidden</span><span style="background:#FFD166;color:#5c3b00">Shown, but the till right is missing</span></div>
<a class="btn" href="{{ route('hr.perms') }}">Till rights</a><a class="btn" href="{{ route('hr.perms.people') }}">People &amp; personal settings</a><a class="btn" href="{{ route('hr.setup') }}">Designations</a></div>
<div class="pm-wrap"><table class="pm nodt" id="pm">
<thead><tr><th class="pn">Button</th>@foreach($titles as $t)<th>{{ $t->name }}
<label class="full"><input type="checkbox" data-full="{{ $t->id }}" {{ $t->pos_menu === null ? 'checked' : '' }} {{ $can ? '' : 'disabled' }}> Full menu</label>
<select class="hd-sel" data-home="{{ $t->id }}" {{ $can ? '' : 'disabled' }} title="Screen the till opens on">@foreach($homes as $k => $lab)<option value="{{ $k }}" {{ ($t->pos_home ?: 'menu') === $k ? 'selected' : '' }}>Opens: {{ \Illuminate\Support\Str::limit($lab, 22) }}</option>@endforeach</select></th>@endforeach</tr></thead>
<tbody>
@foreach($sections as $sec => $btns)
<tr class="pg"><td class="pn" style="background:#DBF2FC">{{ $sec }}</td>@foreach($titles as $t)<td style="background:#DBF2FC;text-align:center" class="pm-g">@if($can)<button data-sec="{{ $sec }}" data-title="{{ $t->id }}" data-on="1" title="Show the whole section">✓</button><button data-sec="{{ $sec }}" data-title="{{ $t->id }}" data-on="0" title="Hide the whole section">✗</button>@endif</td>@endforeach</tr>
@foreach($btns as $id => $lab)
<tr><td class="pn"><code>{{ $id }}</code> <span class="muted">{{ $lab }}</span></td>
@foreach($titles as $t)@php($on = $t->pos_menu === null || in_array($id, (array) $t->pos_menu, true))<td><div class="pm-cell {{ $on ? 'pm-allow' : 'pm-default' }} {{ $id === 'team.personal_page' ? 'lock' : (! $can ? 'ro' : '') }}" data-title="{{ $t->id }}" data-id="{{ $id }}" data-on="{{ $on ? 1 : 0 }}" @if(isset($needs[$id]) && ! in_array($needs[$id], $held[$t->id] ?? [], true)) data-miss="1" title="{{ $on ? 'In the menu, but' : 'If shown,' }} this designation does not hold the till right {{ $needs[$id] }}, so the button stays off the till. Give the right under Till rights." @endif>{{ $on ? '✓' : '' }}</div></td>@endforeach</tr>
@endforeach @endforeach
</tbody></table></div>
<script>
(function(){
var tok='{{ csrf_token() }}',can={{ $can ? 'true' : 'false' }},url='{{ route('hr.perms.menu.set') }}';
function post(d,ok){var f=new FormData();for(var k in d)f.append(k,d[k]);f.append('_token',tok);
 fetch(url,{method:'POST',body:f,headers:{'Accept':'application/json'}}).then(function(r){return r.json()}).then(function(j){if(!j.ok){alert(j.error||'Not saved');location.reload();return}ok(j)}).catch(function(){alert('Not saved: the Back Office cannot be reached.')})}
function repaint(title,j){document.querySelectorAll('.pm-cell[data-title="'+title+'"]').forEach(function(el){var on=j.menu.indexOf(el.dataset.id)>=0;el.className='pm-cell '+(on?'pm-allow':'pm-default')+(el.dataset.id==='team.personal_page'?' lock':'');el.dataset.on=on?1:0;el.textContent=on?'✓':''});
 var fb=document.querySelector('[data-full="'+title+'"]');if(fb)fb.checked=!!j.full}
document.getElementById('pm').addEventListener('click',function(e){
 if(!can)return;var c=e.target.closest('.pm-cell'),g=e.target.closest('button[data-sec]');
 if(c&&!c.classList.contains('lock')){post({title:c.dataset.title,what:c.dataset.id,on:c.dataset.on==='1'?0:1},function(j){repaint(c.dataset.title,j)})}
 if(g){post({title:g.dataset.title,what:g.dataset.sec,on:g.dataset.on},function(j){repaint(g.dataset.title,j)})}
});
document.getElementById('pm').addEventListener('change',function(e){
 if(!can)return;var f=e.target.closest('[data-full]'),h=e.target.closest('[data-home]');
 if(f){if(f.checked){post({title:f.dataset.full,what:'all'},function(j){repaint(f.dataset.full,j)})}else{post({title:f.dataset.full,what:'limit'},function(j){repaint(f.dataset.full,j)})}}
 if(h){post({title:h.dataset.home,what:'home:'+h.value},function(){})}
});
})();
</script>
@endsection
