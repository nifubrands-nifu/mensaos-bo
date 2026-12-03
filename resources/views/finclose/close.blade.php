@extends('layouts.app')
@section('title', 'Month-end close')
@section('content')
@php($u = auth()->user())
<h1>Month-end close</h1>
<p class="sub">The system checks what it can. Items a person must vouch for are signed off here. A failing check can be signed over with a note. {{ $required ? 'Closing a month is blocked until every item is done.' : 'The checklist does not yet block closing; turn that on below.' }}</p>
@if(session('ok'))<p class="ok">{{ session('ok') }}</p>@endif
@if($errors->any())<div class="card err">{{ $errors->first() }}</div>@endif
<form method="get" class="row" style="gap:8px;align-items:end"><div><label>Month</label><select name="period" onchange="this.form.submit()">@foreach($months as $m)<option {{ $m === $period ? 'selected' : '' }}>{{ $m }}</option>@endforeach</select></div></form>
<div class="card"><table><thead><tr><th></th><th>Item</th><th>Result</th><th>Sign-off</th></tr></thead><tbody>
@foreach($rows as $r)<tr><td>{{ $r['done'] ? '✔' : '○' }}</td><td>{{ $r['label'] }}<div class="muted">{{ $r['kind'] === 'auto' ? 'Checked by the system' : 'Signed by a person' }}</div></td>
<td>{{ $r['detail'] }}</td>
<td>@if($r['item'])<span class="muted">{{ $r['item']->status === 'na' ? 'N/A' : 'Signed' }} {{ $r['item']->done_at?->format('Y-m-d H:i') }}{{ $r['item']->note ? ': '.$r['item']->note : '' }}</span>
@if($u->allows('accounting.close'))<form method="post" action="{{ route('finclose.unsign') }}" style="display:inline">@csrf<input type="hidden" name="period" value="{{ $period }}"><input type="hidden" name="key" value="{{ $r['key'] }}"><button class="btn">Undo</button></form>@endif
@elseif($u->allows('accounting.close') && ! $closed)<form method="post" action="{{ route('finclose.sign') }}" style="display:flex;gap:6px">@csrf<input type="hidden" name="period" value="{{ $period }}"><input type="hidden" name="key" value="{{ $r['key'] }}">
<input type="text" name="note" placeholder="{{ $r['kind'] === 'auto' && ! $r['ok'] ? 'Why it can be signed over' : 'Note (optional)' }}" maxlength="255"><select name="status"><option value="done">Done</option><option value="na">Not applicable</option></select><button class="btn">Sign</button></form>@endif</td></tr>@endforeach</tbody></table></div>
<div class="row" style="gap:10px;flex-wrap:wrap">
@if($u->allows('accounting.post') && ! $closed)
<form method="post" action="{{ route('finclose.depreciation') }}">@csrf<input type="hidden" name="period" value="{{ $period }}"><button class="btn">Run depreciation for {{ $period }}</button></form>
<form method="post" action="{{ route('finclose.rundeferrals') }}">@csrf<input type="hidden" name="period" value="{{ $period }}"><button class="btn">Run accruals and prepayments for {{ $period }}</button></form>
@endif
<a class="btn" href="{{ route('accounting.periods') }}">Go to Periods to close the month</a></div>
@if($u->allows('accounting.manage'))
<form method="post" action="{{ route('finclose.setting') }}" class="card mt">@csrf
<label><input type="checkbox" name="required" value="1" {{ $required ? 'checked' : '' }}> Block closing a month until the checklist is complete</label><br>
<label><input type="checkbox" name="segregation" value="1" {{ \App\Models\Setting::get('close_segregation') ? 'checked' : '' }}> The person who approves the statements cannot also close the month</label>
<p><button class="btn">Save</button></p></form>
@endif
@endsection
