<div class="seg" style="margin-bottom:16px">
<a class="{{ request()->routeIs('bq.reservations') ? 'on' : '' }}" href="{{ route('bq.reservations') }}">Reservations</a>
<a class="{{ request()->routeIs('bq.timeline') ? 'on' : '' }}" href="{{ route('bq.timeline') }}">Timeline</a>
<a class="{{ request()->routeIs('bq.floor') ? 'on' : '' }}" href="{{ route('bq.floor') }}">Floor plan</a>
<a class="{{ request()->routeIs('bq.waitlist') ? 'on' : '' }}" href="{{ route('bq.waitlist') }}">Waitlist</a>
<a class="{{ request()->routeIs('bq.analytics') ? 'on' : '' }}" href="{{ route('bq.analytics') }}">Analytics</a>
<a class="{{ request()->routeIs('bq.activity') ? 'on' : '' }}" href="{{ route('bq.activity') }}">Activity</a></div>
