{{--
	The "Inventory and Stock" dropdown: everything about a vessel's stock AND
	catalog in one place. Each link shows by its own permission. Update Stock
	and the two consumption pages can only be given to ship roles. Browse
	Catalog is deliberately left out of this menu on request.
	Opens on its own when you're on one of its pages (the shared script in
	sidebar-group-script remembers a manual open/close).
--}}
@php
	$childUris = ['inventory/stock', 'inventory/movements', 'stock/report', 'stock/upload', 'stock/history', 'stock/consumption/create', 'stock/consumption', 'catalog/import', 'catalog/import/history'];
	$groupActive = in_array(Route::current()->uri(), $childUris, true);
	$link = fn ($uris) => in_array(Route::current()->uri(), (array) $uris, true) ? 'active' : '';
@endphp
<div class="srd-nav-group {{ $groupActive ? 'is-open has-active' : '' }}" id="nav-inventory">
	<button type="button" class="srd-nav-item srd-nav-group-toggle" aria-expanded="{{ $groupActive ? 'true' : 'false' }}" aria-controls="nav-inventory-sub">
		<i class="fas fa-archive"></i>Inventory and Stock<i class="fas fa-chevron-down srd-nav-caret"></i>
	</button>
	<div class="srd-nav-sub" id="nav-inventory-sub">
		@permitted('stock.view')
		<a href="{{ route('inventory.stock') }}" class="srd-nav-item {{ $link('inventory/stock') }}"><i class="fas fa-list-alt"></i>Current Stock</a>
		<a href="{{ route('inventory.movements') }}" class="srd-nav-item {{ $link('inventory/movements') }}"><i class="fas fa-chart-pie"></i>Movements Report</a>
		@endpermitted
		@permitted('stock.report')
		<a href="{{ route('stock.report') }}" class="srd-nav-item {{ $link('stock/report') }}"><i class="fas fa-chart-bar"></i>Stock Report</a>
		@endpermitted
		@permitted('catalog.import')
		<a href="{{ url('/catalog/import') }}" class="srd-nav-item {{ $link(['catalog/import', 'catalog/import/history']) }}"><i class="fas fa-upload"></i>Catalog Import</a>
		@endpermitted
		@permitted('stock.update')
		<a href="{{ url('/stock/upload') }}" class="srd-nav-item {{ $link(['stock/upload', 'stock/history']) }}"><i class="fas fa-archive"></i>Update Stock</a>
		@endpermitted
		@permitted('consumption.log')
		<a href="{{ route('stock-consumption.create') }}" class="srd-nav-item {{ $link('stock/consumption/create') }}"><i class="fas fa-wrench"></i>Log Consumption</a>
		@endpermitted
		@permitted('consumption.view')
		<a href="{{ route('stock-consumption.index') }}" class="srd-nav-item {{ $link('stock/consumption') }}"><i class="fas fa-list"></i>Consumption Log</a>
		@endpermitted
	</div>
</div>
