{{-- Tiles and charts worked out from the report's own columns and rows. Needs $res (columns: key => [label, kind]; rows). --}}
@php
$cols = $res['columns']; $all = collect($res['rows']);
$isTotal = fn ($r) => collect($r)->contains(fn ($v) => is_string($v) && in_array(strtoupper(trim($v)), ['TOTAL', 'TOTALS'], true));
$rows = $all->reject($isTotal)->values(); $totalRow = $all->first($isTotal);
$textKey = collect($cols)->search(fn ($c) => $c[0] !== null && ! in_array($c[1], ['money', 'qty', 'pct', 'int'], true));
$numKeys = collect($cols)->filter(fn ($c) => in_array($c[1], ['money', 'qty', 'int'], true))->keys();
$moneyKeys = collect($cols)->filter(fn ($c) => $c[1] === 'money')->keys();
$pctKeys = collect($cols)->filter(fn ($c) => $c[1] === 'pct')->keys();
$valKey = $moneyKeys->first() ?? $numKeys->first();
$fmtv = fn ($v, $kind) => $v === null || $v === '' ? '—' : ($kind === 'money' ? number_format($v / 100, 2) : ($kind === 'pct' ? number_format($v, 1).'%' : number_format((float) $v, floor((float) $v) == (float) $v ? 0 : 2)));
$tiles = [];
foreach ($numKeys->take(4) as $k) {
    $sum = $totalRow && isset($totalRow[$k]) && $totalRow[$k] !== '' ? $totalRow[$k] : $rows->sum(fn ($r) => (float) ($r[$k] ?? 0));
    $tiles[] = [$cols[$k][0], $fmtv($sum, $cols[$k][1]), $cols[$k][1] === 'money' ? 'Total for the period' : 'Total'];
}
if ($pctKeys->isNotEmpty() && $rows->isNotEmpty()) { $k = $pctKeys->first(); $tiles[] = ['Average '.mb_strtolower($cols[$k][0]), number_format($rows->avg(fn ($r) => (float) ($r[$k] ?? 0)), 1).'%', 'Across '.$rows->count().' lines']; }
if ($rows->isNotEmpty() && $valKey !== null && $textKey !== false) {
    $top = $rows->sortByDesc(fn ($r) => (float) ($r[$valKey] ?? 0))->first();
    $tiles[] = ['Highest: '.mb_strtolower($cols[$valKey][0]), $fmtv($top[$valKey] ?? null, $cols[$valKey][1]), (string) ($top[$textKey] ?? '')];
}
$tiles[] = ['Lines', number_format($rows->count()), $totalRow ? 'Plus a total' : 'In this report'];
$isDate = $textKey !== false && $rows->count() >= 3 && $rows->filter(fn ($r) => preg_match('/^\d{4}-\d{2}(-\d{2})?$/', (string) ($r[$textKey] ?? '')))->count() >= $rows->count() * 0.8;
$scale = fn ($v) => ($cols[$valKey][1] ?? '') === 'money' ? round(((float) $v) / 100, 2) : (float) $v;
$fmtKind = ($cols[$valKey][1] ?? '') === 'money' ? 'money' : 'num';
$charts = [];
if ($valKey !== null && $textKey !== false && $rows->count() >= 2) {
    if ($isDate) {
        $ord = $rows->sortBy(fn ($r) => (string) $r[$textKey])->values()->take(60);
        $sk = $moneyKeys->take(3);
        if ($sk->count() >= 2) {
            $charts[] = ['title' => $sk->map(fn ($k) => $cols[$k][0])->implode(', ').' over time', 'type' => 'line', 'labels' => $ord->map(fn ($r) => (string) $r[$textKey])->all(), 'fmt' => 'money',
                'sets' => $sk->map(fn ($k) => ['name' => $cols[$k][0], 'values' => $ord->map(fn ($r) => round(((float) ($r[$k] ?? 0)) / 100, 2))->all()])->values()->all()];
        } else {
            $charts[] = ['title' => $cols[$valKey][0].' over time', 'type' => 'line', 'labels' => $ord->map(fn ($r) => (string) $r[$textKey])->all(), 'values' => $ord->map(fn ($r) => $scale($r[$valKey] ?? 0))->all(), 'fmt' => $fmtKind];
        }
    } else {
        $top = $rows->sortByDesc(fn ($r) => abs((float) ($r[$valKey] ?? 0)))->take(10)->values();
        $charts[] = ['title' => $cols[$valKey][0].' — top '.$top->count(), 'type' => 'hbar', 'labels' => $top->map(fn ($r) => mb_substr((string) $r[$textKey], 0, 28))->all(), 'values' => $top->map(fn ($r) => $scale($r[$valKey] ?? 0))->all(), 'fmt' => $fmtKind];
        if ($rows->count() >= 2 && $rows->every(fn ($r) => (float) ($r[$valKey] ?? 0) >= 0) && $rows->sum(fn ($r) => (float) ($r[$valKey] ?? 0)) > 0) {
            $sorted = $rows->sortByDesc(fn ($r) => (float) ($r[$valKey] ?? 0))->values();
            $head = $sorted->take(6); $rest = $sorted->slice(6)->sum(fn ($r) => (float) ($r[$valKey] ?? 0));
            $labels = $head->map(fn ($r) => mb_substr((string) $r[$textKey], 0, 24))->all(); $vals = $head->map(fn ($r) => $scale($r[$valKey] ?? 0))->all();
            if ($rest > 0) { $labels[] = 'Others'; $vals[] = $scale($rest); }
            $charts[] = ['title' => 'Share of '.mb_strtolower($cols[$valKey][0]), 'type' => 'donut', 'labels' => $labels, 'values' => $vals, 'fmt' => $fmtKind];
        }
    }
    $second = $numKeys->first(fn ($k) => $k !== $valKey && $rows->count() <= 40);
    if ($second !== null && ! $isDate) {
        $t2 = $rows->sortByDesc(fn ($r) => abs((float) ($r[$second] ?? 0)))->take(10)->values(); $m2 = $cols[$second][1] === 'money';
        $charts[] = ['title' => $cols[$second][0].' — top '.$t2->count(), 'type' => 'hbar', 'labels' => $t2->map(fn ($r) => mb_substr((string) $r[$textKey], 0, 28))->all(), 'values' => $t2->map(fn ($r) => $m2 ? round(((float) ($r[$second] ?? 0)) / 100, 2) : (float) ($r[$second] ?? 0))->all(), 'fmt' => $m2 ? 'money' : 'num'];
    }
}
@endphp
@if($rows->isNotEmpty() || $totalRow)
<div class="grid fin-tiles" style="margin-bottom:14px">@foreach(array_slice($tiles, 0, 6) as [$l, $v, $s])<div class="card stat kpi"><span>{{ $l }}</span><b>{{ $v }}</b><span>{{ $s }}</span></div>@endforeach</div>
@endif
@if($charts)<div class="chart-row">@foreach($charts as $c)@include('partials.chart', $c)@endforeach</div>@endif
