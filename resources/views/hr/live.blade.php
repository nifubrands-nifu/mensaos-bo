@extends('layouts.app')
@section('title', 'Live attendance')
@section('content')
<div class="toolbar"><div><h1>Live attendance</h1><p class="sub" style="margin:0">Clock-ins and clock-outs from the tills appear here within seconds, compared with the rota, shift types, leave and off days.</p></div>
@if($site)<form method="get"><select name="site" onchange="this.form.submit()" aria-label="Site">@foreach($sites as $s)<option value="{{ $s->id }}" @selected($s->id === $site->id)>{{ $s->name }}</option>@endforeach</select>
<input type="date" name="date" value="{{ $day['date'] }}" onchange="this.form.submit()" aria-label="Day"><a class="btn" href="{{ route('time.attendance') }}">All records</a><a class="btn" href="{{ route('roster.calendar', ['site' => $site->id]) }}">Rota calendar</a></form>@endif</div>
@if(! $site)<p class="muted">No sites available.</p>@else
<div class="stats" id="liveStats">
<div class="stat"><small>On the clock now</small><b id="stWorking">{{ $day['counts']['working'] }}</b></div>
<div class="stat {{ $day['counts']['problems'] ? 'bad' : '' }}"><small>Need a look</small><b id="stProblems">{{ $day['counts']['problems'] }}</b></div>
<div class="stat"><small>On leave</small><b id="stLeave">{{ $day['counts']['on_leave'] }}</b></div>
<div class="stat"><small>People today</small><b id="stPeople">{{ $day['counts']['people'] }}</b></div>
</div>
<div class="card"><table class="nodt"><thead><tr><th>Person</th><th>On the rota</th><th>In</th><th>Out</th><th class="n">Worked</th><th>Status</th></tr></thead><tbody id="liveRows">
@forelse($day['rows'] as $r)
<tr><td><b>{{ $r['name'] }}</b></td><td>{{ $r['shift'] ?? 'Off / not rostered' }}</td><td>{{ $r['in'] ?? '—' }}</td><td>@if($r['open'])<span class="chip st-green">clocked in</span>@else{{ $r['out'] ?? '—' }}@endif</td><td class="n">{{ sprintf('%d:%02d', intdiv($r['minutes'], 60), $r['minutes'] % 60) }}</td>
<td><span class="chip {{ ['ok' => 'st-green', 'warn' => 'st-amber', 'bad' => 'st-red', 'mute' => 'mute'][$r['tone']] ?? 'mute' }}">{{ $r['flag'] }}</span>@if($r['leave']) <small class="muted">{{ $r['leave'] }}</small>@endif</td></tr>
@empty<tr><td colspan="6" class="muted">Nobody is rostered, clocked in or on leave on this day.</td></tr>@endforelse
</tbody></table></div>
<p class="muted">On time means within {{ \App\Services\AttendanceReconService::GRACE_LATE }} minutes of the start. A missing clock-in is called absent {{ \App\Services\AttendanceReconService::GRACE_ABSENT }} minutes after the start. Only published rota shifts and approved leave are used.</p>
<script>
(function(){
  var today = {{ \Illuminate\Support\Carbon::parse($day['date'])->isSameDay(\Illuminate\Support\Carbon::now($site->timezone ?: 'UTC')) ? 'true' : 'false' }};
  if (!today) return;
  var cls = {ok:'st-green',warn:'st-amber',bad:'st-red',mute:'mute'};
  function esc(t){return String(t==null?'':t).replace(/[&<>"]/g,function(c){return {'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;'}[c]})}
  function pad(n){return (n<10?'0':'')+n}
  function load(){
    fetch('{{ route('time.live.data') }}?site={{ $site->id }}&date={{ $day['date'] }}',{headers:{'Accept':'application/json'},credentials:'same-origin'}).then(function(r){return r.ok?r.json():null}).then(function(d){
      if(!d) return;
      document.getElementById('stWorking').textContent=d.counts.working;document.getElementById('stProblems').textContent=d.counts.problems;
      document.getElementById('stLeave').textContent=d.counts.on_leave;document.getElementById('stPeople').textContent=d.counts.people;
      document.getElementById('liveRows').innerHTML=d.rows.length?d.rows.map(function(r){
        return '<tr><td><b>'+esc(r.name)+'</b></td><td>'+esc(r.shift||'Off / not rostered')+'</td><td>'+esc(r.in||'—')+'</td><td>'+(r.open?'<span class="chip st-green">clocked in</span>':esc(r.out||'—'))+'</td><td class="n">'+Math.floor(r.minutes/60)+':'+pad(r.minutes%60)+'</td><td><span class="chip '+(cls[r.tone]||'mute')+'">'+esc(r.flag)+'</span>'+(r.leave?' <small class="muted">'+esc(r.leave)+'</small>':'')+'</td></tr>';
      }).join(''):'<tr><td colspan="6" class="muted">Nobody is rostered, clocked in or on leave on this day.</td></tr>';
    }).catch(function(){});
  }
  setInterval(load,15000);
})();
</script>
@endif
@endsection
