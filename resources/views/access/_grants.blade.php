{{-- Tri-state grid for a designation. $groups, $grants (code => [effect, conditions]), $readonly --}}
@php($dn = [1 => 'Mon', 2 => 'Tue', 3 => 'Wed', 4 => 'Thu', 5 => 'Fri', 6 => 'Sat', 7 => 'Sun'])
@foreach($groups as $module => $codes)
<details class="mt" {{ collect($codes)->keys()->contains(fn ($c) => isset($grants[$c])) ? 'open' : '' }}><summary><strong>{{ $module }}</strong> <span class="muted">· {{ collect($codes)->keys()->filter(fn ($c) => ($grants[$c]['effect'] ?? '') === 'allow')->count() }} of {{ count($codes) }} allowed</span></summary>
<table style="margin-top:6px"><tr><th>Permission</th><th>Risk</th><th>Not granted</th><th>Allow</th><th>Deny</th><th>Only when (optional)</th></tr>
@foreach($codes as $code => $label)@php($g = $grants[$code] ?? null)@php($risk = \App\Services\Access\AccessCatalogue::risk($code))
<tr><td>{{ $label }}<br><code>{{ $code }}</code></td><td>@if($risk === 'critical')<span class="badge off">critical</span>@elseif($risk === 'sensitive')<span class="badge">sensitive</span>@else<span class="muted">standard</span>@endif</td>
@foreach([''=>'none','allow'=>'allow','deny'=>'deny'] as $v => $x)<td><input type="radio" name="perm[{{ $code }}]" value="{{ $v }}" {{ ($g['effect'] ?? '') === $v ? 'checked' : '' }} {{ !empty($readonly) ? 'disabled' : '' }} aria-label="{{ $x }} {{ $code }}"></td>@endforeach
<td style="font-size:12px">@if(empty($readonly))@foreach($dn as $n => $l)<label class="check" style="display:inline-flex;margin-right:4px"><input type="checkbox" name="days[{{ $code }}][]" value="{{ $n }}" {{ in_array($n, $g['conditions']['days'] ?? []) ? 'checked' : '' }}> {{ $l }}</label>@endforeach<br><input type="time" name="from[{{ $code }}]" value="{{ $g['conditions']['from'] ?? '' }}" style="width:96px"> to <input type="time" name="to[{{ $code }}]" value="{{ $g['conditions']['to'] ?? '' }}" style="width:96px">@else{{ \App\Services\Access\AccessEngine::describe($g['conditions'] ?? null) ?: '—' }}@endif</td></tr>
@endforeach</table></details>
@endforeach
