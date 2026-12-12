<div class="seg" style="margin-bottom:16px">
<a class="{{ request()->routeIs('bq.reservations') ? 'on' : '' }}" href="{{ route('bq.reservations') }}">Reservations</a>
@php($__ids = auth()->user()->siteIds())@php($__n = \App\Models\Reservation::where('status', 'requested')->where('starts_at', '>=', now()->subDay())->when($__ids !== null, fn ($q) => $q->whereIn('site_id', $__ids))->count())
<a class="{{ request()->routeIs('bq.requests') ? 'on' : '' }}" href="{{ route('bq.requests') }}">Requests @if($__n)<span class="chip info">{{ $__n }}</span>@endif</a>
<a class="{{ request()->routeIs('bq.timeline') ? 'on' : '' }}" href="{{ route('bq.timeline') }}">Timeline</a>
<a class="{{ request()->routeIs('bq.waitlist') ? 'on' : '' }}" href="{{ route('bq.waitlist') }}">Waitlist</a>
<a class="{{ request()->routeIs('bq.analytics') ? 'on' : '' }}" href="{{ route('bq.analytics') }}">Analytics</a>
<a class="{{ request()->routeIs('bq.activity') ? 'on' : '' }}" href="{{ route('bq.activity') }}">Activity</a></div>
