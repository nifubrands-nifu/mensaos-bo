<div class="charts">
@foreach($list as $s)
 <div class="card cc {{ ($s['wide'] ?? false) ? 'wide' : '' }}"><h2>{{ $s['title'] }}</h2><div class="cb"><canvas id="{{ $s['id'] }}" role="img" aria-label="{{ $s['title'] }}"></canvas></div></div>
@endforeach
</div>
