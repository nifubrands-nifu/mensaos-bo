<div class="seg2" style="margin-bottom:14px">
<a href="{{ route('costing.index') }}" class="{{ request()->routeIs('costing.index', 'costing.sheet') ? 'on' : '' }}">Recipe costing</a>
<a href="{{ route('menupricing.tree') }}" class="{{ request()->routeIs('menupricing.tree') ? 'on' : '' }}">Menu pricing tree</a>
<a href="{{ route('menupricing.simulator') }}" class="{{ request()->routeIs('menupricing.simulator') ? 'on' : '' }}">Simulator</a>
<a href="{{ route('costing.engineering') }}" class="{{ request()->routeIs('costing.engineering') ? 'on' : '' }}">Menu engineering</a>
<a href="{{ route('costing.alerts') }}" class="{{ request()->routeIs('costing.alerts') ? 'on' : '' }}">Cost alerts</a>
<a href="{{ route('recipes.index') }}">Recipes</a>
</div>
