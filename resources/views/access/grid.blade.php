@extends('layouts.app')
@section('title', 'Rights grid')
@section('content')
@include('access._nav')
<h1>Rights grid</h1>
<p class="muted">Designations run across the top and Back Office rights down the side, as on the till rights grid. Whatever is not permitted is forbidden. Each cell is <b>Permitted</b>, <b>Forbidden</b> (always wins) or <b>Default</b> (not granted). Click a cell to change it: Default, Permitted, Forbidden. Your clicks are kept as orange outlines until you press <b>Review changes</b>, which shows who is affected before anything is saved. The Owner always holds every right. Personal exceptions for one person are on <a href="{{ route('access.people') }}">People</a>.</p>
@include('hr._perm_style')
<style>.pm-cell.pend{outline:3px solid #f59e0b;outline-offset:-3px}.cond{font-size:9px;vertical-align:super;color:#92400e;margin-left:2px}#bar{position:sticky;bottom:0;background:#072D59;color:#fff;padding:10px 14px;border-radius:10px;margin-top:10px;display:none;align-items:center;gap:12px;z-index:6}#bar .btn{margin:0}</style>
@if(session('ok'))<div class="flash ok">{{ session('ok') }}</div>@endif
<div class="row" style="gap:12px;flex-wrap:wrap;align-items:center;margin-bottom:10px">
 <div class="pm-legend"><span class="pm-allow">Permitted</span><span class="pm-deny">Forbidden</span><span class="pm-default">Default</span></div>
 <input id="pmq" type="search" placeholder="Find a right..." style="width:220px;display:inline-block">
 <a class="btn" href="{{ route('access.people') }}">People &amp; personal settings</a>
 @if($can)<a class="btn" href="{{ route('access.create') }}">New designation</a>@endif
 <a class="btn" href="{{ route('access.compare') }}">Compare and copy</a>
</div>
<div class="pm-wrap"><table class="pm nodt" id="pm">
<thead><tr><th class="pn">Right</th>@foreach($ds as $d)<th title="{{ $d->code }}"><a href="{{ route('access.designation', $d) }}" style="color:#fff">{{ $d->name }}</a><div class="muted" style="color:#9fb2c8;font-weight:400" id="cnt{{ $d->id }}">{{ $d->is_protected ? 'everything' : collect($cells[$d->id])->filter(fn ($v) => $v === 'allow')->count().' permitted' }}</div></th>@endforeach</tr></thead>
<tbody>
@foreach($groups as $g => $list)
<tr class="pg"><td class="pn" style="background:#DBF2FC">{{ $g }}</td>@foreach($ds as $d)<td style="background:#DBF2FC;text-align:center" class="pm-g">@if($can && ! $d->is_protected)<button data-grp="{{ $g }}" data-d="{{ $d->id }}" data-st="allow" title="Permit the whole group">✓</button><button data-grp="{{ $g }}" data-d="{{ $d->id }}" data-st="deny" title="Forbid the whole group">✗</button><button data-grp="{{ $g }}" data-d="{{ $d->id }}" data-st="default" title="Back to default">○</button>@endif</td>@endforeach</tr>
@foreach($list as $c => $label)
<tr data-find="{{ strtolower($c.' '.$label) }}" data-grp="{{ $g }}"><td class="pn"><code>{{ $c }}</code> <span class="muted">{{ $label }}</span></td>
@foreach($ds as $d)@php($st = $cells[$d->id][$c] ?? 'default')<td><div class="pm-cell pm-{{ $st }} {{ $d->is_protected ? 'lock' : (! $can ? 'ro' : '') }}" data-d="{{ $d->id }}" data-code="{{ $c }}" data-orig="{{ $st }}" data-st="{{ $st }}" @if(isset($cond[$d->id][$c]))title="Only {{ $cond[$d->id][$c] }}. Open the designation to edit the condition."@endif>{{ $st === 'allow' ? '✓' : ($st === 'deny' ? '✗' : '') }}@if(isset($cond[$d->id][$c]))<span class="cond">◷</span>@endif</div></td>@endforeach</tr>
@endforeach
@endforeach
</tbody></table></div>
@if($can)
<form id="bar" method="post" action="{{ route('access.grid.review') }}">@csrf<span id="barmsg"></span><span id="fields"></span><button class="btn primary" type="submit">Review changes</button><button class="btn" type="button" id="discard">Discard</button></form>
@endif
<p class="muted small">◷ marks a right that only works at certain days or hours. Change the condition on the designation's own page; clicking its cell here removes the condition.</p>
<script>
(function(){
var can={{ $can ? 'true' : 'false' }},next={default:'allow',allow:'deny',deny:'default'},sym={allow:'✓',deny:'✗',default:''};
var pend={};/* {d:{code:status}} */
function paint(el,st){el.className=el.className.replace(/pm-(allow|deny|default)/,'pm-'+st);el.dataset.st=st;var cond=el.querySelector('.cond');el.textContent=sym[st];if(cond&&st===el.dataset.orig)el.appendChild(cond);}
function stage(el,st){var d=el.dataset.d,c=el.dataset.code;paint(el,st);pend[d]=pend[d]||{};if(st===el.dataset.orig){delete pend[d][c];el.classList.remove('pend');}else{pend[d][c]=st;el.classList.add('pend');}if(!Object.keys(pend[d]).length)delete pend[d];sync();}
function sync(){var n=0,m=0,f=document.getElementById('fields');if(!f)return;f.innerHTML='';for(var d in pend){m++;for(var c in pend[d]){n++;var i=document.createElement('input');i.type='hidden';i.name='changes['+d+']['+c+']';i.value=pend[d][c];f.appendChild(i);}}
 var bar=document.getElementById('bar');bar.style.display=n?'flex':'none';document.getElementById('barmsg').textContent=n+(n===1?' change':' changes')+' in '+m+(m===1?' designation':' designations')+', not saved yet';}
document.getElementById('pm').addEventListener('click',function(e){
 if(!can)return;var c=e.target.closest('.pm-cell'),g=e.target.closest('button[data-grp]');
 if(c&&!c.classList.contains('lock'))stage(c,next[c.dataset.st]);
 if(g){document.querySelectorAll('tr[data-grp="'+g.dataset.grp.replace(/"/g,'\\"')+'"] .pm-cell[data-d="'+g.dataset.d+'"]').forEach(function(el){if(el.offsetParent!==null&&el.closest('tr').style.display!=='none')stage(el,g.dataset.st)})}
});
var dis=document.getElementById('discard');if(dis)dis.addEventListener('click',function(){document.querySelectorAll('.pm-cell.pend').forEach(function(el){paint(el,el.dataset.orig);el.classList.remove('pend')});pend={};sync();});
document.getElementById('pmq').addEventListener('input',function(){var q=this.value.toLowerCase();document.querySelectorAll('#pm tr[data-find]').forEach(function(r){r.style.display=r.dataset.find.indexOf(q)<0?'none':''})});
window.addEventListener('beforeunload',function(e){if(Object.keys(pend).length){e.preventDefault();e.returnValue='';}});
document.getElementById('bar')&&document.getElementById('bar').addEventListener('submit',function(){window.onbeforeunload=null;pend={};});
})();
</script>
@endsection
