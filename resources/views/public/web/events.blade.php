@extends('public.web.layout')
@section('content')
<section class="sec"><div class="w"><h1 class="ttl">Upcoming events</h1><p class="sub">Tickets for what we are hosting at {{ $name }}.</p>
@if(count($events))@include('public.web._events', ['events' => $events, 'cover' => $cover])@else<p class="mut">No events are on sale right now. Please check again soon.</p>@endif</div></section>
@endsection
