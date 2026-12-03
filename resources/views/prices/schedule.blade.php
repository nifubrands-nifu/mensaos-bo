@extends('layouts.app')
@section('title', 'Price schedule')
@section('content')
<h1>Price schedule</h1>
<p class="sub">When each active price list runs. Where two lists run at once the higher priority wins; the default list covers everything else. Lists that clash at the same priority block publishing until fixed.</p>
@if($conflicts)<div class="card" style="border-left:4px solid #dc2626"><b>Conflicts</b><ul>@foreach($conflicts as $c)<li>{{ $c }}</li>@endforeach</ul></div>@endif
@php $days = [1 => 'Mon', 2 => 'Tue', 3 => 'Wed', 4 => 'Thu', 5 => 'Fri', 6 => 'Sat', 7 => 'Sun']; @endphp
<div class="card" style="overflow:auto"><table class="nodt"><thead><tr><th>Price list</th><th>Priority</th>@foreach($days as $d)<th>{{ $d }}</th>@endforeach<th>Effective</th></tr></thead><tbody>
@forelse($lists as $l)
 @php $on = array_values(array_filter(array_map('intval', array_filter(array_map('trim', explode(',', (string) ($l->data['days'] ?? ''))), 'strlen')))) ?: [1,2,3,4,5,6,7];
      $win = ! empty($l->data['starts_at']) && ! empty($l->data['ends_at']) ? $l->data['starts_at'].'–'.$l->data['ends_at'] : 'All day'; @endphp
 <tr><td><a href="{{ route('prices.show', $l) }}">{{ $l->name }}</a> @if($l->data['is_default'] ?? false)<span class="badge">Default</span>@endif</td><td>{{ $l->data['priority'] ?? 0 }}</td>
 @foreach($days as $n => $d)<td style="{{ in_array($n, $on) ? 'background:#dbeafe' : '' }}">{{ in_array($n, $on) ? $win : '' }}</td>@endforeach
 <td>{{ optional($l->effective_from)->toDateString() ?: 'always' }}{{ $l->effective_to ? ' → '.$l->effective_to->toDateString() : '' }}</td></tr>
@empty<tr><td colspan="10" class="muted">No active price lists.</td></tr>@endforelse</tbody></table></div>
@endsection
