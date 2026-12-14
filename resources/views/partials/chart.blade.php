{{-- One chart card. Pass: title, type (bar|hbar|line|donut), labels, and either values or sets [{name, values, color}]; optional fmt (money|num|pct), cur. --}}
@php($spec = ['title' => $title, 'type' => $type ?? 'bar', 'labels' => array_values($labels), 'fmt' => $fmt ?? 'num', 'cur' => $cur ?? '', 'sets' => $sets ?? [['name' => '', 'values' => array_values($values ?? [])]]] + (isset($band) ? ['band' => $band] : []) + (isset($signColors) ? ['signColors' => $signColors] : []))
<div class="card"><h2>{{ $title }}</h2><div class="bo-chart" data-spec="{{ json_encode($spec) }}"></div></div>
