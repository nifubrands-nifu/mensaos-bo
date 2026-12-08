{{-- Click grid for a designation. $groups, $grants (code => [effect, conditions]), $readonly. Each cell cycles Not granted > Allowed > Denied; the buttons on a module heading set the whole module. Saving still goes through the impact review. --}}
@php($dn = [1 => 'Mon', 2 => 'Tue', 3 => 'Wed', 4 => 'Thu', 5 => 'Fri', 6 => 'Sat', 7 => 'Sun'])
@include('hr._perm_style')
<div class="row" style="gap:12px;flex-wrap:wrap;align-items:center;margin-bottom:10px">
 <div class="pm-legend"><span class="pm-allow">Allowed</span><span class="pm-deny">Denied</span><span class="pm-default">Not granted</span></div>
 <input id="gq" type="search" placeholder="Find a permission..." style="width:220px;display:inline-block">
 @if(empty($readonly))<span class="muted">Click a cell to change it: Not granted, Allowed, Denied. Use the buttons on a heading for the whole module. Deny always beats Allow.</span>@endif
</div>
<div class="pm-wrap" id="gwrap">
@foreach($groups as $module => $codes)
<table class="pm nodt gtab" style="width:100%" data-module="{{ $module }}">
<tr class="pg"><td class="pn" style="background:#DBF2FC;min-width:0"><strong>{{ $module }}</strong> <span class="muted gcount">{{ collect($codes)->keys()->filter(fn ($c) => ($grants[$c]['effect'] ?? '') === 'allow')->count() }} of {{ count($codes) }} allowed</span></td>
<td style="background:#DBF2FC;text-align:right;padding-right:10px" class="pm-g">@if(empty($readonly))<button type="button" data-set="allow" title="Allow the whole module">✓ Allow all</button><button type="button" data-set="deny" title="Deny the whole module">✗ Deny all</button><button type="button" data-set="" title="Clear the module">Clear</button>@endif</td><td style="background:#DBF2FC"></td><td style="background:#DBF2FC"></td></tr>
@foreach($codes as $code => $label)@php($g = $grants[$code] ?? null)@php($risk = \App\Services\Access\AccessCatalogue::risk($code))@php($st = $g['effect'] ?? '')
<tr data-find="{{ strtolower($code.' '.$label) }}"><td class="pn" style="min-width:300px">{{ $label }}<br><code>{{ $code }}</code></td>
<td style="width:110px"><input type="hidden" name="perm[{{ $code }}]" value="{{ $st }}"><div class="pm-cell gcell pm-{{ $st === '' ? 'default' : $st }} {{ !empty($readonly) ? 'ro' : '' }}" data-st="{{ $st }}" role="button" tabindex="0" aria-label="{{ $label }}">{{ $st === 'allow' ? '✓ Allowed' : ($st === 'deny' ? '✗ Denied' : 'Not granted') }}</div></td>
<td style="width:90px;padding:0 8px">@if($risk === 'critical')<span class="badge off">critical</span>@elseif($risk === 'sensitive')<span class="badge">sensitive</span>@else<span class="muted">standard</span>@endif</td>
<td style="font-size:12px;padding:4px 8px">@if(empty($readonly))<details><summary class="muted" style="cursor:pointer">{{ \App\Services\Access\AccessEngine::describe($g['conditions'] ?? null) ?: 'Only when…' }}</summary>@foreach($dn as $n => $l)<label class="check" style="display:inline-flex;margin-right:4px"><input type="checkbox" name="days[{{ $code }}][]" value="{{ $n }}" {{ in_array($n, $g['conditions']['days'] ?? []) ? 'checked' : '' }}> {{ $l }}</label>@endforeach<br><input type="time" name="from[{{ $code }}]" value="{{ $g['conditions']['from'] ?? '' }}" style="width:96px"> to <input type="time" name="to[{{ $code }}]" value="{{ $g['conditions']['to'] ?? '' }}" style="width:96px"></details>@else{{ \App\Services\Access\AccessEngine::describe($g['conditions'] ?? null) ?: '—' }}@endif</td></tr>
@endforeach</table>
@endforeach
</div>
@if(empty($readonly))
<script>
(function(){
 var lab={allow:'✓ Allowed',deny:'✗ Denied','':'Not granted'},next={'':'allow',allow:'deny',deny:''};
 function paint(c,st){c.className=c.className.replace(/pm-(allow|deny|default)/,'pm-'+(st||'default'));c.dataset.st=st;c.textContent=lab[st];c.previousElementSibling.value=st}
 function count(t){var n=0,all=t.querySelectorAll('.gcell');all.forEach(function(c){if(c.dataset.st==='allow')n++});t.querySelector('.gcount').textContent=n+' of '+all.length+' allowed'}
 var w=document.getElementById('gwrap');
 w.addEventListener('click',function(e){
  var c=e.target.closest('.gcell'),b=e.target.closest('button[data-set]');
  if(c){paint(c,next[c.dataset.st]);count(c.closest('table'))}
  if(b){var t=b.closest('table');t.querySelectorAll('tr[data-find]').forEach(function(r){if(r.style.display!=='none')paint(r.querySelector('.gcell'),b.dataset.set)});count(t)}
 });
 w.addEventListener('keydown',function(e){var c=e.target.closest('.gcell');if(c&&(e.key===' '||e.key==='Enter')){e.preventDefault();c.click()}});
 document.getElementById('gq').addEventListener('input',function(){var q=this.value.toLowerCase();w.querySelectorAll('tr[data-find]').forEach(function(r){r.style.display=r.dataset.find.indexOf(q)<0?'none':''})});
})();
</script>
@else
<script>document.getElementById('gq').addEventListener('input',function(){var q=this.value.toLowerCase();document.querySelectorAll('#gwrap tr[data-find]').forEach(function(r){r.style.display=r.dataset.find.indexOf(q)<0?'none':''})});</script>
@endif
