<div class="seg2" style="margin-bottom:14px">
<a href="{{ route('batches.index') }}" class="{{ request()->routeIs('batches.index', 'batches.show') ? 'on' : '' }}">Production orders</a>
<a href="{{ route('batches.wip') }}" class="{{ request()->routeIs('batches.wip') ? 'on' : '' }}">Work in progress</a>
<a href="{{ route('batches.costs') }}" class="{{ request()->routeIs('batches.costs') ? 'on' : '' }}">Batch costs</a>
<a href="{{ route('production.index') }}">Quick production and cooking</a>
</div>
