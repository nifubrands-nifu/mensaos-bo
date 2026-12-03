@extends('layouts.app')
@section('title', $meta[0])
@section('content')
@php($ps = $meta[2])
<h1>{{ $meta[0] }}</h1>
<p class="sub">{{ $meta[1] }} <a href="{{ route('finreports.index') }}">All finance reports</a></p>
@if($errors->has('form'))<div class="card err">{{ $errors->first('form') }}</div>@endif
<form method="get" class="card"><div class="row" style="gap:12px;flex-wrap:wrap;align-items:end">
@if(in_array('site', $ps))<div><label>Site</label><select name="site"><option value="">All my sites</option>@foreach($sites as $s)<option value="{{ $s->id }}" {{ (string) ($f['site'] ?? '') === (string) $s->id ? 'selected' : '' }}>{{ $s->name }}</option>@endforeach</select></div>@endif
@if(in_array('from', $ps))<div><label>From</label><input type="date" name="from" value="{{ $f['from'] ?? now()->subDays(29)->toDateString() }}"></div>@endif
@if(in_array('to', $ps))<div><label>{{ in_array('from', $ps) ? 'To' : 'As at' }}</label><input type="date" name="to" value="{{ $f['to'] ?? now()->toDateString() }}"></div>@endif
@if(in_array('from2', $ps))<div><label>Compare from</label><input type="date" name="from2" value="{{ $f['from2'] ?? '' }}"></div><div><label>Compare to</label><input type="date" name="to2" value="{{ $f['to2'] ?? '' }}"></div>@endif
@if(in_array('account', $ps))<div><label>Account</label><select name="account"><option value="">Choose…</option>@foreach($accounts as $a)<option value="{{ $a->id }}" {{ (string) ($f['account'] ?? '') === (string) $a->id ? 'selected' : '' }}>{{ $a->code }} {{ $a->name }}</option>@endforeach</select></div>@endif
@if(in_array('days', $ps))<div><label>Days ahead</label><input type="number" name="days" min="1" max="180" value="{{ $f['days'] ?? 14 }}" size="4"></div>@endif
@if(in_array('state', $ps))<div><label>State</label><select name="state"><option value="">All</option>@foreach(['draft' => 'Draft', 'pending' => 'Submitted', 'approved' => 'Approved', 'posted' => 'Posted', 'reversed' => 'Reversed', 'rejected' => 'Rejected'] as $k => $l)<option value="{{ $k }}" {{ ($f['state'] ?? '') === $k ? 'selected' : '' }}>{{ $l }}</option>@endforeach</select></div>@endif
@foreach($dims as $col => [$label, $opts])<div><label>{{ $label }}</label><select name="{{ $col }}"><option value="">All</option>@foreach($opts as $id => $n)<option value="{{ $id }}" {{ (string) ($f[$col] ?? '') === (string) $id ? 'selected' : '' }}>{{ $n }}</option>@endforeach</select></div>@endforeach
<div><button class="btn">Show</button> <a class="btn" href="{{ route('finreports.show', $type).'?'.http_build_query(array_filter($f, fn($v) => $v !== null && $v !== '') + ['csv' => 1]) }}">CSV</a></div></div></form>
@if(! empty($res['columns']))@include('financereports._insight', ['res' => $res])@endif
<div class="card"><table><thead><tr>@foreach($res['columns'] as $k => [$label, $kind])<th class="{{ in_array($kind, ['qty', 'money', 'pct']) ? 'n' : '' }}">{{ $label }}</th>@endforeach</tr></thead><tbody>
@foreach($res['rows'] as $row)<tr @if(($row['code'] ?? $row['date'] ?? $row['branch'] ?? $row['name'] ?? null) === '' || ($row['account'] ?? $row['item'] ?? $row['name'] ?? $row['date'] ?? $row['branch'] ?? '') === 'TOTAL') style="font-weight:600" @endif>@foreach($res['columns'] as $k => [$label, $kind])@php($v = $row[$k] ?? null)<td class="{{ in_array($kind, ['qty', 'money', 'pct']) ? 'n' : '' }}">@if($v === null || $v === '')@elseif($kind === 'money'){{ number_format($v / 100, 2) }}@elseif($kind === 'pct'){{ number_format($v, 1) }}%@elseif($kind === 'qty'){{ number_format($v, is_float($v) && floor($v) != $v ? 2 : 0) }}@else{{ $v }}@endif</td>@endforeach</tr>@endforeach</tbody></table>
@if(! $res['rows'])<p class="muted">Nothing to show for these choices.</p>@endif
@if($res['note'])<p class="muted mt">{{ $res['note'] }}</p>@endif</div>
@endsection
