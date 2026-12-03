{{-- Date filter for a transaction list. Needs $dr (App\Support\DateRange) and $action (the list URL); $keep = other query values to carry over. --}}
@php $keep = $keep ?? []; @endphp
<form method="get" action="{{ $action }}" class="card" aria-label="Filter by date">
@foreach($keep as $k => $v)@if($v !== null && $v !== '')<input type="hidden" name="{{ $k }}" value="{{ $v }}">@endif @endforeach
<div class="row" style="gap:12px;align-items:end;flex-wrap:wrap">
<div><label>Period</label><select name="range" onchange="if(this.value)this.form.submit()"><option value="">Custom / all dates</option>@foreach(\App\Support\DateRange::PRESETS as $k => $l)<option value="{{ $k }}" {{ $dr->preset === $k ? 'selected' : '' }}>{{ $l }}</option>@endforeach</select></div>
<div><label>From</label><input type="date" name="from" value="{{ $dr->preset === '' ? $dr->from : '' }}"></div>
<div><label>To</label><input type="date" name="to" value="{{ $dr->preset === '' ? $dr->to : '' }}"></div>
<div><button class="btn">Show</button> <a class="btn" href="{{ $action }}{{ $keep ? '?'.http_build_query(array_filter($keep, fn ($v) => $v !== null && $v !== '')) : '' }}">Clear dates</a></div>
</div>
@if($dr->active())<p class="muted" style="margin:8px 0 0">Showing: {{ $dr->label() }}@isset($dr->from) ({{ $dr->from }} – {{ $dr->to ?? 'now' }})@endisset</p>@endif
</form>
