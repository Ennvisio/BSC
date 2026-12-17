@extends('layouts.admin-master')
@section('main-content')
{{-- Landing page for roles without a dashboard of their own: the roles made
	 on the Roles page, and an Operator who may not open requisitions. Each
	 link card shows by the same permission its page checks. --}}
@php
	$access = app(\App\Support\Access::class);
	$role = auth()->user()->role;
	$isShip = $role->user_type === 'ship';
	$pages = array_filter([
		['requisitions.raise', route('requisition.step1'), 'fa-plus', 'is-green', 'Add Requisition'],
		['requisitions.view', url($isShip ? '/pending/requisition' : '/home/order'), 'fa-list-alt', 'is-blue', 'Item Requisitions'],
		['service_requisitions.raise', route('service-requisition.create'), 'fa-plus', 'is-green', 'Add Service Requisition'],
		['service_requisitions.view', route('service-requisition.index'), 'fa-wrench', 'is-green', 'Service Requisitions'],
		['certificates.view', url('/home/certificate'), 'fa-certificate', 'is-indigo', 'Certificates'],
		['surveys.view', url('/home/survey'), 'fa-clipboard', 'is-blue', 'Surveys'],
		['vessels.view', url('/home/vessel'), 'fa-ship', 'is-pink', 'Vessels'],
		['equipment.view', route('equipment.index'), 'fa-cogs', 'is-teal', 'Service Equipment List'],
		['stock.view', route('inventory.stock'), 'fa-archive', 'is-amber', 'Current Stock'],
		['stock.report', route('stock.report'), 'fa-chart-bar', 'is-indigo', 'Stock Report'],
		['catalog.import', url('/catalog/import'), 'fa-upload', 'is-teal', 'Catalog Import'],
		['stock.update', url('/stock/upload'), 'fa-archive', 'is-green', 'Update Stock'],
		['consumption.view', route('stock-consumption.index'), 'fa-list', 'is-amber', 'Consumption Log'],
		['pms.view', route('pms.dashboard'), 'fa-wrench', 'is-blue', 'Planned Maintenance'],
		['requisition_categories.view', url('/home/category'), 'fa-th', 'is-amber', 'Requisition Categories'],
		['certificate_categories.manage', route('get.certificate-categories'), 'fa-tags', 'is-indigo', 'Certificate Categories'],
		['budget_groups.manage', url('/home/budget-group'), 'fa-money-bill-alt', 'is-green', 'Budget Groups'],
		['users.view', url('/home/user'), 'fa-user', 'is-blue', 'Users'],
		['trash.use', url('/home/trash'), 'fa-trash-alt', 'is-pink', 'Trash'],
	], fn ($page) => $access->allows($page[0]));
@endphp
<div class="col-lg-12">
	<div class="srd-stat-section"><i class="fas fa-th-large"></i> {{ $access->roleName($role->role) }}{{ $isShip && $role->vessel ? ', '.$role->vessel->name : '' }}</div>
</div>
@foreach($counts ?? [] as $heading => $cards)
<div class="col-lg-12">
	<div class="srd-stat-section"><i class="fas {{ $heading === 'Service Requisition' ? 'fa-wrench' : 'fa-list-alt' }}"></i> {{ $heading }}</div>
	<div class="row">
		@foreach(['pending' => ['fa-hourglass-half', 'is-blue'], 'delivered' => ['fa-check-circle', 'is-green'], 'received' => ['fa-inbox', 'is-indigo'], 'rejected' => ['fa-times-circle', 'is-pink']] as $status => [$icon, $tone])
		<div class="col-6 col-md-3 mb-3">
			<a href="{{ $cards[$status][1] }}" class="text-decoration-none">
				<div class="srd-stat-card">
					<div class="srd-stat-icon {{ $tone }}"><i class="fas {{ $icon }}"></i></div>
					<div class="srd-stat-body">
						<div class="srd-stat-label">{{ ucfirst($status) }}</div>
						<div class="srd-stat-value">{{ $cards[$status][0] }}</div>
					</div>
				</div>
			</a>
		</div>
		@endforeach
	</div>
</div>
@endforeach
{{-- The menu has every link; a role with no counts gets them here too, so its
	 home page is not empty. --}}
@if(empty($counts))
<div class="col-lg-12">
	@if($pages)
	<div class="row">
		@foreach($pages as [, $url, $icon, $tone, $label])
		<div class="col-6 col-md-3 mb-3">
			<a href="{{ $url }}" class="text-decoration-none">
				<div class="srd-stat-card">
					<div class="srd-stat-icon {{ $tone }}"><i class="fas {{ $icon }}"></i></div>
					<div class="srd-stat-body">
						<div class="srd-stat-label">{{ $label }}</div>
					</div>
				</div>
			</a>
		</div>
		@endforeach
	</div>
	@else
	<div class="alert alert-info">Your role cannot open any pages yet. Please ask a Superadmin.</div>
	@endif
</div>
@endif
@endsection
