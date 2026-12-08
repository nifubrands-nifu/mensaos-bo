@extends('layouts.app')
@section('title', 'Events calendar')
@section('content')
@php
    $q = request()->query();
    $url = fn (array $over = []) => route('bq.calendar', array_filter(array_merge($q, ['view' => $view, 'date' => $anchor->toDateString()], $over), fn ($v) => $v !== null && $v !== ''));
    $step = fn (int $dir) => $anchor->copy()->{$view === 'month' ? ($dir > 0 ? 'addMonth' : 'subMonth') : ($view === 'week' ? ($dir > 0 ? 'addWeek' : 'subWeek') : ($dir > 0 ? 'addDay' : 'subDay'))}()->toDateString();
    $palette = [
        'wedding' => ['#FFE1E7', '#8A1F3A', '#FD6E88'],
        'corporate' => ['#DBF2FC', '#072D59', '#3C8DC9'],
        'birthday' => ['#FFF0D2', '#7A4E00', '#F2A93B'],
        'conference' => ['#E7E3FB', '#3B2D8A', '#7A66E0'],
        'other' => ['#E2F2E6', '#1E5B31', '#4FAE6B'],
        'table' => ['#F1F3F6', '#44506A', '#9AA5B8'],
    ];
    $fmt = fn ($c) => $c->format('H:i');
    $gridFrom = 8; $gridTo = 23;
    foreach ($items as $i) {
        if ($view !== 'month') {
            $gridFrom = min($gridFrom, $i['start']->hour);
            $gridTo = max($gridTo, min(24, $i['end']->toDateString() > $i['start']->toDateString() ? 24 : $i['end']->hour + ($i['end']->minute ? 1 : 0)));
        }
    }
    $hourH = 56;
    $byDay = [];
    foreach ($items as $i) { $byDay[$i['start']->toDateString()][] = $i; }
    $today = now()->toDateString();
    $nextLocal = $next['start'] ?? null;
    $miniFirst = $anchor->copy()->startOfMonth();
    $miniStart = $miniFirst->copy()->startOfWeek();
    $filtersOn = count($filters['statuses']) + count($filters['kinds']) + count($filters['venues']);
    $cols = $view === 'day' ? [$anchor->copy()] : ($view === 'week' ? collect(range(0, 6))->map(fn ($n) => $from->copy()->addDays($n))->all() : []);
    $title = $view === 'day' ? $anchor->format('l, d F Y') : ($view === 'week' ? $from->format('d M').' – '.$to->format('d M Y') : $anchor->format('F Y'));
@endphp
<style>
.ev{display:grid;grid-template-columns:280px minmax(0,1fr);gap:18px;align-items:start}
@media(max-width:980px){.ev{grid-template-columns:1fr}}
.ev .side>.card{margin-bottom:14px;padding:14px}
.ev h3{margin:0 0 10px;font-family:'Space Grotesk',Inter,sans-serif}
.mini{width:100%;border-collapse:collapse;font-size:12px;text-align:center}
.mini th{font-weight:600;color:#6b7690;padding:4px 0}
.mini td{padding:2px 0}
.mini a{display:block;position:relative;margin:0 auto;width:30px;height:30px;line-height:30px;border-radius:50%;color:var(--ink);text-decoration:none}
.mini a.mute{color:#b4bccb}
.mini a.sel{background:#072D59;color:#fff;font-weight:700}
.mini a.tod:not(.sel){box-shadow:inset 0 0 0 1.5px #FD6E88}
.mini a i{position:absolute;left:50%;bottom:2px;width:4px;height:4px;margin-left:-2px;border-radius:50%;background:#FD6E88}
.mini a.sel i{background:#DBF2FC}
.mhead{display:flex;align-items:center;justify-content:space-between;margin-bottom:6px}
.mhead a{text-decoration:none;color:var(--ink);padding:2px 9px;border-radius:6px;font-size:18px}
.mhead a:hover{background:#eef2f8}
.remind{background:#072D59;color:#fff;border:0}
.remind small{opacity:.75;text-transform:uppercase;letter-spacing:.06em;font-size:11px}
.remind b{display:block;font-size:16px;margin:4px 0;font-family:'Space Grotesk',Inter,sans-serif}
.remind a{color:#DBF2FC}
.remind .when{font-size:13px;opacity:.9}
.flt label.check{padding:3px 0;font-size:13.5px}
.flt .dot{width:10px;height:10px;border-radius:3px;display:inline-block}
.flt h4{margin:12px 0 4px;font-size:12px;text-transform:uppercase;letter-spacing:.06em;color:#6b7690}
.top{display:flex;align-items:center;gap:10px;flex-wrap:wrap;margin-bottom:14px}
.top h2{margin:0 8px 0 0;font-family:'Space Grotesk',Inter,sans-serif;font-size:22px}
.top .sp{flex:1}
.vseg{display:inline-flex;border:1px solid var(--line);border-radius:9px;overflow:hidden;background:#fff}
.vseg a{padding:7px 14px;font-size:13.5px;font-weight:600;color:#44506A;text-decoration:none}
.vseg a.on{background:#072D59;color:#fff}
.nav a{display:inline-block;padding:7px 12px;border:1px solid var(--line);background:#fff;border-radius:8px;text-decoration:none;color:var(--ink);font-weight:600}
.tg{border:1px solid var(--line);border-radius:12px;background:#fff;overflow:auto}
.tg .hd{display:grid;position:sticky;top:0;z-index:3;background:#fff;border-bottom:1px solid var(--line)}
.tg .hd div{padding:8px 6px;text-align:center;font-size:12.5px;color:#6b7690;border-left:1px solid #eef1f6}
.tg .hd div b{display:block;font-size:18px;color:var(--ink);font-family:'Space Grotesk',Inter,sans-serif}
.tg .hd div.tod b{color:#FD6E88}
.tg .body{display:grid;position:relative}
.tg .hrs div{height:{{ $hourH }}px;font-size:11px;color:#8a94aa;text-align:right;padding:0 8px;transform:translateY(-7px)}
.tg .col{position:relative;border-left:1px solid #eef1f6;background-image:linear-gradient(#eef1f6 1px,transparent 1px);background-size:100% {{ $hourH }}px}
.tg .col.tod{background-color:#fffafb}
.card-ev{position:absolute;border-radius:9px;padding:5px 8px;overflow:hidden;font-size:12px;line-height:1.3;text-decoration:none;display:block;border-left:4px solid;box-shadow:0 1px 2px rgba(7,13,34,.08)}
.card-ev:hover{z-index:5;box-shadow:0 4px 14px rgba(7,13,34,.18)}
.card-ev b{display:block;font-size:12.5px;white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
.card-ev .tm{opacity:.8;font-size:11.5px}
.card-ev.res{border-left-style:dashed;opacity:.92}
.card-ev.soft{opacity:.7}
.av{display:flex;align-items:center;margin-top:3px}
.av i{width:20px;height:20px;border-radius:50%;background:#fff;color:#072D59;font-style:normal;font-size:10px;font-weight:700;display:flex;align-items:center;justify-content:center;margin-right:-5px;border:1.5px solid rgba(255,255,255,.9)}
.av span{margin-left:10px;font-size:11px;opacity:.85}
.nowline{position:absolute;left:0;right:0;height:0;border-top:2px solid #FD6E88;z-index:4}
.nowline:before{content:'';position:absolute;left:-1px;top:-5px;width:8px;height:8px;border-radius:50%;background:#FD6E88}
.mg{display:grid;grid-template-columns:repeat(7,minmax(0,1fr));border:1px solid var(--line);border-radius:12px;overflow:hidden;background:#fff}
.mg .h{padding:8px;text-align:center;font-size:12px;font-weight:600;color:#6b7690;border-bottom:1px solid var(--line)}
.mg .d{min-height:104px;padding:5px;border-right:1px solid #eef1f6;border-bottom:1px solid #eef1f6}
.mg .d.out{background:#fafbfd}.mg .d.out .n{color:#b4bccb}
.mg .d .n{font-size:12px;font-weight:700;display:inline-block;min-width:22px;text-align:center;border-radius:11px;padding:1px 0;text-decoration:none;color:var(--ink)}
.mg .d.tod .n{background:#FD6E88;color:#fff}
.mg .chip{display:block;margin-top:3px;padding:2px 6px;border-radius:6px;font-size:11.5px;text-decoration:none;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;border-left:3px solid}
.mg .more{font-size:11px;color:#6b7690;margin-top:2px}
.empty{padding:34px;text-align:center;color:#6b7690}
</style>

<h1>Events calendar</h1>
<p class="sub">Banqueting events and table reservations. A quoted event holds its venue; a confirmed one owns it. <a href="{{ route('bq.events') }}">List view</a></p>
@if(session('ok'))<div class="card ok">{{ session('ok') }}</div>@endif

<div class="ev">
<div class="side">
    <div class="card">
        <div class="mhead"><a href="{{ $url(['date' => $miniFirst->copy()->subMonth()->toDateString()]) }}" aria-label="Previous month">‹</a><strong>{{ $miniFirst->format('F Y') }}</strong><a href="{{ $url(['date' => $miniFirst->copy()->addMonth()->toDateString()]) }}" aria-label="Next month">›</a></div>
        <table class="mini"><tr>@foreach(['M','T','W','T','F','S','S'] as $d)<th>{{ $d }}</th>@endforeach</tr>
        @for($w = 0; $w < 6; $w++)
            @php
$rowStart = $miniStart->copy()->addWeeks($w);
@endphp
            @if($w > 0 && $rowStart->month !== $miniFirst->month && $rowStart->gt($miniFirst->copy()->endOfMonth())) @break @endif
            <tr>@for($k = 0; $k < 7; $k++)
                @php
$c = $rowStart->copy()->addDays($k); $ds = $c->toDateString();
@endphp
                <td><a href="{{ $url(['date' => $ds, 'view' => $view === 'month' ? 'day' : $view]) }}" class="{{ $c->month !== $miniFirst->month ? 'mute' : '' }} {{ $ds === $anchor->toDateString() ? 'sel' : '' }} {{ $ds === $today ? 'tod' : '' }}">{{ $c->day }}@if(!empty($busy[$ds]))<i></i>@endif</a></td>
            @endfor</tr>
        @endfor
        </table>
    </div>

    <div class="card remind">
        <small>Reminder</small>
        @if($next)
            <b>{{ $next['title'] }}</b>
            <div class="when">{{ $nextLocal->isToday() ? 'Today' : ($nextLocal->isTomorrow() ? 'Tomorrow' : $nextLocal->format('D d M')) }}, {{ $fmt($next['start']) }}–{{ $fmt($next['end']) }}</div>
            <div class="when">{{ $next['venue'] }} · {{ $next['guests'] }} guests · {{ $next['site'] }}</div>
            <div style="margin-top:8px"><a href="{{ route('bq.event', $next['id']) }}">Open event →</a></div>
        @else
            <b>Nothing coming up</b><div class="when">No events in the next 60 days.</div>
        @endif
    </div>

    <form method="get" class="card flt">
        <input type="hidden" name="f" value="1"><input type="hidden" name="view" value="{{ $view }}"><input type="hidden" name="date" value="{{ $anchor->toDateString() }}">
        <h3>Filters</h3>
        <label>Site</label>
        <select name="site_id"><option value="">All my sites</option>@foreach($sites as $s)<option value="{{ $s->id }}" {{ (int) $siteId === $s->id ? 'selected' : '' }}>{{ $s->code }} · {{ $s->name }}</option>@endforeach</select>
        <h4>Show</h4>
        <label class="check"><input type="checkbox" name="res" value="1" {{ $filters['reservations'] ? 'checked' : '' }}><span class="dot" style="background:#9AA5B8"></span> Table reservations</label>
        <h4>Event type</h4>
        @foreach($kinds as $k => $label)<label class="check"><input type="checkbox" name="kind[]" value="{{ $k }}" {{ in_array($k, $filters['kinds'], true) ? 'checked' : '' }}><span class="dot" style="background:{{ $palette[$k][2] ?? '#999' }}"></span> {{ $label }}</label>@endforeach
        <h4>Status</h4>
        @foreach($statuses as $k => $label)@continue($k === 'cancelled')<label class="check"><input type="checkbox" name="status[]" value="{{ $k }}" {{ in_array($k, $filters['statuses'], true) ? 'checked' : '' }}> {{ $label }}</label>@endforeach
        @if($venues->count())
        <h4>Venue</h4>
        @foreach($venues->unique('name') as $v)<label class="check"><input type="checkbox" name="venue[]" value="{{ $v->id }}" {{ in_array($v->id, array_map('intval', $filters['venues']), true) ? 'checked' : '' }}> {{ $v->name }}</label>@endforeach
        @endif
        <div style="margin-top:12px;display:flex;gap:8px"><button class="btn primary">Apply</button>@if($filtersOn || ! $filters['reservations'])<a class="btn" href="{{ route('bq.calendar', ['view' => $view, 'date' => $anchor->toDateString()]) }}">Clear</a>@endif</div>
    </form>
</div>

<div class="main">
    <div class="top">
        <h2>{{ $title }}</h2>
        <span class="nav"><a href="{{ $url(['date' => $step(-1)]) }}" aria-label="Previous">‹</a> <a href="{{ $url(['date' => $today]) }}">Today</a> <a href="{{ $url(['date' => $step(1)]) }}" aria-label="Next">›</a></span>
        <span class="sp"></span>
        <span class="vseg"><a class="{{ $view === 'day' ? 'on' : '' }}" href="{{ $url(['view' => 'day']) }}">Daily</a><a class="{{ $view === 'week' ? 'on' : '' }}" href="{{ $url(['view' => 'week']) }}">Weekly</a><a class="{{ $view === 'month' ? 'on' : '' }}" href="{{ $url(['view' => 'month']) }}">Monthly</a></span>
        @if(auth()->user()->allows('bookings.manage'))<a class="btn primary" href="{{ route('bq.event.ticketed') }}">🎟 + Ticketed event</a> <a class="btn" href="{{ route('bq.event.new') }}">+ Create Event</a>@endif
    </div>

    @if($view === 'month')
        <div class="mg">
            @foreach(['Mon','Tue','Wed','Thu','Fri','Sat','Sun'] as $d)<div class="h">{{ $d }}</div>@endforeach
            @for($c = $from->copy(); $c->lte($to); $c->addDay())
                @php
$ds = $c->toDateString(); $list = $byDay[$ds] ?? [];
@endphp
                <div class="d {{ $c->month !== $anchor->month ? 'out' : '' }} {{ $ds === $today ? 'tod' : '' }}">
                    <a class="n" href="{{ $url(['view' => 'day', 'date' => $ds]) }}">{{ $c->day }}</a>
                    @foreach(array_slice($list, 0, 3) as $i)
                        @php
$p = $palette[$i['kind']] ?? $palette['other'];
@endphp
                        <a class="chip" style="background:{{ $p[0] }};color:{{ $p[1] }};border-color:{{ $p[2] }}" href="{{ $i['type'] === 'event' ? route('bq.event', $i['id']) : route('bq.reservation', $i['id']) }}" title="{{ $i['title'] }} · {{ $fmt($i['start']) }}">{{ $fmt($i['start']) }} {{ \Illuminate\Support\Str::limit($i['title'], 16) }}</a>
                    @endforeach
                    @if(count($list) > 3)<div class="more"><a href="{{ $url(['view' => 'day', 'date' => $ds]) }}">+{{ count($list) - 3 }} more</a></div>@endif
                </div>
            @endfor
        </div>
    @else
        @php
$span = max(1, $gridTo - $gridFrom); $n = count($cols); $tpl = '56px repeat('.$n.',minmax('.($view === 'day' ? '200' : '110').'px,1fr))';
@endphp
        <div class="tg">
            <div style="min-width:{{ $view === 'day' ? 360 : 760 }}px">
            <div class="hd" style="grid-template-columns:{{ $tpl }}"><div style="border:0"></div>@foreach($cols as $c)<div class="{{ $c->toDateString() === $today ? 'tod' : '' }}">{{ $c->format('D') }}<b>{{ $c->day }}</b></div>@endforeach</div>
            <div class="body" style="grid-template-columns:{{ $tpl }}">
                <div class="hrs">@for($h = $gridFrom; $h < $gridTo; $h++)<div>{{ sprintf('%02d:00', $h) }}</div>@endfor</div>
                @foreach($cols as $c)
                    @php
                        $ds = $c->toDateString();
                        $list = $byDay[$ds] ?? [];
                        // lanes: overlapping items sit side by side
                        $laneEnd = []; $placed = [];
                        foreach ($list as $idx => $i) {
                            $s = $i['start']->hour * 60 + $i['start']->minute;
                            $e = $i['end']->toDateString() > $ds ? 1440 : $i['end']->hour * 60 + $i['end']->minute;
                            $e = max($e, $s + 45);
                            $lane = null;
                            foreach ($laneEnd as $li => $le) { if ($le <= $s) { $lane = $li; break; } }
                            if ($lane === null) { $lane = count($laneEnd); }
                            $laneEnd[$lane] = $e;
                            $placed[] = [$i, $s, $e, $lane];
                        }
                        $lanes = max(1, count($laneEnd));
                    @endphp
                    <div class="col {{ $ds === $today ? 'tod' : '' }}" style="height:{{ $span * $hourH }}px">
                        @foreach($placed as [$i, $s, $e, $lane])
                            @php
                                $p = $palette[$i['kind']] ?? $palette['other'];
                                $top = max(0, ($s - $gridFrom * 60) / 60 * $hourH);
                                $ht = max(26, ($e - $s) / 60 * $hourH - 2);
                                $init = \Illuminate\Support\Str::upper(\Illuminate\Support\Str::substr($i['who'] ?: $i['title'], 0, 1));
                            @endphp
                            <a class="card-ev {{ $i['type'] === 'reservation' ? 'res' : '' }} {{ in_array($i['status'], ['completed', 'invoiced', 'enquiry'], true) ? 'soft' : '' }}"
                               style="top:{{ $top }}px;height:{{ $ht }}px;left:calc({{ $lane / $lanes * 100 }}% + 2px);width:calc({{ 100 / $lanes }}% - 4px);background:{{ $p[0] }};color:{{ $p[1] }};border-color:{{ $p[2] }}"
                               href="{{ $i['type'] === 'event' ? route('bq.event', $i['id']) : route('bq.reservation', $i['id']) }}"
                               title="{{ $i['title'] }} · {{ $fmt($i['start']) }}–{{ $fmt($i['end']) }} · {{ $i['venue'] }} · {{ $i['guests'] }} guests · {{ $i['ref'] }}">
                                <b>{{ $i['title'] }}</b>
                                <span class="tm">{{ $fmt($i['start']) }} – {{ $fmt($i['end']) }}@if($i['type'] === 'event' && $ht > 60) · {{ \App\Services\EventService::STATUSES[$i['status']] ?? $i['status'] }}@endif</span>
                                @if($ht > 50)<span class="av"><i>{{ $init }}</i><i>{{ $i['guests'] > 9 ? '+' : $i['guests'] }}</i><span>{{ $i['guests'] }} guests @if($ht > 74 && $i['venue'])· {{ $i['venue'] }}@endif</span></span>@endif
                            </a>
                        @endforeach
                        @if($ds === $today && now()->hour >= $gridFrom && now()->hour < $gridTo)<div class="nowline" style="top:{{ (now()->hour * 60 + now()->minute - $gridFrom * 60) / 60 * $hourH }}px"></div>@endif
                    </div>
                @endforeach
            </div>
            </div>
            @if(! count($items))<div class="empty">Nothing scheduled in this {{ $view === 'day' ? 'day' : 'week' }}{{ $filtersOn ? ' with these filters' : '' }}.</div>@endif
        </div>
    @endif
    <p class="muted" style="font-size:12.5px;margin-top:10px">Times are in each site's own time zone. Dashed cards are table reservations.</p>
</div>
</div>
@endsection
