@extends('layouts.admin-master')
@section('main-content')
<div class="col-lg-12 col-md-12">
	<style>
	.item_name_wrapper {
		position: relative;
	}

	.item_name_wrapper img.field-loader {
		position: absolute;
		width: 25px;
		height: auto;
		right: 3px;
		display: none; 
		top: 50%;
		margin-top: -12.5px;
		padding: 0;
	}
</style>
@if(session('message'))
<div class="alert alert-info">{{ session('message') }}</div>
@endif
{{-- Only present when HomeController@index built the dashboard for
	 chief-officer/second-engineer - Pending/Approved/Received Requisition
	 reuse this same view for every ship role without passing $stats, so
	 they render exactly as before. --}}
@isset($stats)
@php
	// The officers who raise requisitions, and the Master, get an extra "Delivered" card in each
	// row (supplied / work done, waiting on their confirmation - what used to
	// be labelled Approved), so four a row. "Received" = confirmed on board.
	$raiser = in_array(auth()->user()->role->role, array_merge(\App\Order::RAISER_ROLES, ['master']), true);
	$cardCol = $raiser ? 'col-6 col-md-3 mb-3' : 'col-6 col-md-4 mb-3';
@endphp
@if(!empty($serviceStats))
<div class="srd-stat-section"><i class="fas fa-list-alt"></i> Item Requisition</div>
@endif
{{-- No mb-3 on the row: every card column already carries one. --}}
<div class="row">
	<div class="{{ $cardCol }}">
		<a href="{{url('/pending/requisition')}}" class="text-decoration-none">
			<div class="srd-stat-card">
				<div class="srd-stat-icon is-blue"><i class="fas fa-hourglass-half"></i></div>
				<div class="srd-stat-body">
					<div class="srd-stat-label">Pending</div>
					<div class="srd-stat-value">{{ $stats['in_progress'] }}</div>
				</div>
			</div>
		</a>
	</div>
	@if($raiser)
	<div class="{{ $cardCol }}">
		<a href="{{url('/delivered/requisition')}}" class="text-decoration-none">
			<div class="srd-stat-card">
				<div class="srd-stat-icon is-green"><i class="fas fa-check-circle"></i></div>
				<div class="srd-stat-body">
					<div class="srd-stat-label">Delivered</div>
					<div class="srd-stat-value">{{ $stats['delivered'] }}</div>
				</div>
			</div>
		</a>
	</div>
	@endif
	<div class="{{ $cardCol }}">
		<a href="{{url('/received/requisition')}}" class="text-decoration-none">
			<div class="srd-stat-card">
				<div class="srd-stat-icon is-indigo"><i class="fas fa-inbox"></i></div>
				<div class="srd-stat-body">
					<div class="srd-stat-label">Received</div>
					<div class="srd-stat-value">{{ $stats['received'] }}</div>
				</div>
			</div>
		</a>
	</div>
	<div class="{{ $cardCol }}">
		<a href="{{ route('rejected.requisition') }}" class="text-decoration-none">
			<div class="srd-stat-card">
				<div class="srd-stat-icon is-pink"><i class="fas fa-times-circle"></i></div>
				<div class="srd-stat-body">
					<div class="srd-stat-label">Rejected</div>
					<div class="srd-stat-value">{{ $stats['rejected'] }}</div>
				</div>
			</div>
		</a>
	</div>
@if(!empty($serviceStats))
</div>
{{-- Service requisitions are a separate module from item ones, so they get
	 their own labelled row (each card links to the matching list). --}}
<div class="srd-stat-section"><i class="fas fa-wrench"></i> Service Requisition</div>
<div class="row">
	<div class="{{ $cardCol }}">
		<a href="{{ route('service-requisition.pending') }}" class="text-decoration-none">
			<div class="srd-stat-card">
				<div class="srd-stat-icon is-blue"><i class="fas fa-hourglass-half"></i></div>
				<div class="srd-stat-body">
					<div class="srd-stat-label">Pending</div>
					<div class="srd-stat-value">{{ $serviceStats['pending'] }}</div>
				</div>
			</div>
		</a>
	</div>
	@if($raiser)
	<div class="{{ $cardCol }}">
		<a href="{{ route('service-requisition.index', ['status' => 'delivered']) }}" class="text-decoration-none">
			<div class="srd-stat-card">
				<div class="srd-stat-icon is-green"><i class="fas fa-check-circle"></i></div>
				<div class="srd-stat-body">
					<div class="srd-stat-label">Delivered</div>
					<div class="srd-stat-value">{{ $serviceStats['awaiting_confirmation'] }}</div>
				</div>
			</div>
		</a>
	</div>
	@endif
	<div class="{{ $cardCol }}">
		<a href="{{ route('service-requisition.approved') }}" class="text-decoration-none">
			<div class="srd-stat-card">
				<div class="srd-stat-icon is-indigo"><i class="fas fa-inbox"></i></div>
				<div class="srd-stat-body">
					<div class="srd-stat-label">Received</div>
					<div class="srd-stat-value">{{ $serviceStats['approved'] }}</div>
				</div>
			</div>
		</a>
	</div>
	<div class="{{ $cardCol }}">
		<a href="{{ route('service-requisition.rejected') }}" class="text-decoration-none">
			<div class="srd-stat-card">
				<div class="srd-stat-icon is-pink"><i class="fas fa-times-circle"></i></div>
				<div class="srd-stat-body">
					<div class="srd-stat-label">Rejected</div>
					<div class="srd-stat-value">{{ $serviceStats['rejected'] }}</div>
				</div>
			</div>
		</a>
	</div>
</div>
<div class="srd-stat-section"><i class="fas fa-cubes"></i> Vessel Catalog</div>
<div class="row">
@endif
	<div class="col-6 col-md-4 mb-3">
		<a href="{{url('/catalog/browse')}}" class="text-decoration-none">
			<div class="srd-stat-card">
				<div class="srd-stat-icon is-indigo"><i class="fas fa-cubes"></i></div>
				<div class="srd-stat-body">
					<div class="srd-stat-label">Catalog Items</div>
					<div class="srd-stat-value">{{ $stats['items'] }}</div>
				</div>
			</div>
		</a>
	</div>
	@permitted('stock.view')
	<div class="col-6 col-md-4 mb-3">
		<a href="{{url('/catalog/browse')}}" class="text-decoration-none">
			<div class="srd-stat-card">
				<div class="srd-stat-icon is-pink"><i class="fas fa-exclamation-triangle"></i></div>
				<div class="srd-stat-body">
					<div class="srd-stat-label">Low Stock Items</div>
					<div class="srd-stat-value">{{ $stats['low_stock'] }}</div>
				</div>
			</div>
		</a>
	</div>
	@endpermitted
</div>
@endisset

@if(isset($drafts) && $drafts->count() > 0)
<div class="col-lg-6 col-xl-12">
	<div class="card">
		<div class="card-header pv-card-hader">
			<strong class="pptitle">My Draft Requisitions</strong>
		</div>
		<div class="card-body">
			<table class="table table-bordered">
				<thead>
					<tr>
						<th>Title</th>
						<th>Port</th>
						<th>Category</th>
						<th></th>
					</tr>
				</thead>
				<tbody>
					@foreach($drafts as $draft)
					<tr>
						<td>{{ $draft->title }}</td>
						<td>{{ $draft->port_name }}</td>
						<td>{{ $draft->category->name ?? '—' }}</td>
						<td>
							@if(empty($draft->category_id))
							<a href="{{ route('requisition.step2', $draft) }}" class="btn btn-sm btn-info" style="color:#fff;">Continue - Add Items</a>
							@else
							<a href="{{ route('requisition.step3', $draft) }}" class="btn btn-sm btn-info" style="color:#fff;">Continue - Review &amp; Submit</a>
							@endif
						</td>
					</tr>
					@endforeach
				</tbody>
			</table>
		</div>
	</div>
</div>
@endif
<div class="col-lg-6 col-xl-12">
	<div class="card">
		<div class="card-header pv-card-hader">
			{{-- Pending / Approved / Delivered all render this same view, so the
				 heading has to say which bucket this is - otherwise the three
				 pages are indistinguishable. --}}
			<strong class="pptitle">
				{{ $listTitle ?? 'Requisition List' }} of
				<span style="color:red;display: inline-block;padding-left: 5px;">
					{{auth()->user()->role->vessel->name}}
				</span>
			</strong>
			<div class="right-buttons">	
				@if(auth()->user()->role->role=='operator')	
				<a href="{{url('/create/order')}}" class="btn btn-success">
					<i class="fas fa-plus-square"></i> Add New Requisition
				</a>
				@endif
				<button class="btn btn-info btn-bvprint" onClick="order_list();">
					<i class="fa fa-print"></i>  Print
				</button>
			</div>
		</div>
		<!-- /card-hader -->
		<!-- card-body -->
		<div class="card-body">
			@php $serverPaged = $orders instanceof \Illuminate\Pagination\LengthAwarePaginator; @endphp
			@if($serverPaged)@include('partials.server-list-controls', ['orders' => $orders, 'position' => 'top', 'q' => $q ?? '', 'perPage' => $perPageChoice ?? '15'])@endif
			{{-- data-server-paginated: rows are paged by the server, so DataTables
				 must leave this table alone (see partials.body-scripts). The id
				 stays "example" either way - the Print button (order_list(), in
				 print-pdf-custom.js) reads this table by that id - so $plainOrders
				 (the dashboard's Latest 5 box) opts out with data-no-datatable
				 instead, same effect as data-server-paginated: a plain static
				 table, like My Draft Requisitions above it. --}}
			<table id="example" class="table table-bordered dt-responsive srd-cards" style="width: 100%;" @if($serverPaged) data-server-paginated="1" @endif @if($plainOrders ?? false) data-no-datatable="1" @endif>
				<thead>
					<th data-card="hide">#</th>
					<th data-card="title">Req. No</th>
					<th data-card="hide">Category</th>
					<th>Vessel Name</th>
					<th>Req. Date</th>
					<th>Port</th>
					<th>Stage</th>
					<th>Created By</th>
					<!-- <th class="action">Action</th> -->
				</thead>
				<tbody>
					@if(!empty($orders))
					@foreach($orders as $order)
					<tr id="order-{{$order->id}}">
						<td class="sl_no"> <b class="serial"> {{ $serverPaged ? $orders->firstItem() + $loop->index : $loop->iteration }}</b> </td>
						<td>
							<a href="{{url('/order/detail/'.$order->id)}}" class="req_no_link">
								{{!empty($order->req_no)?$order->req_no:''}}
							</a>
						</td>
						<td>{{!empty($order->category->name)?$order->category->name:''}}</td>
						<td>{{!empty($order->vessel->name)?$order->vessel->name:''}}</td>
						<td>{{!empty($order->req_date)?$order->req_date:''}}</td>
						<td>{{!empty($order->port_name)?$order->port_name:''}}</td>
						<td><span class="badge {{ $order->currentStageLabel() === 'Partly Received' ? 'badge-warning' : 'badge-info' }}">{{ $order->currentStageLabel() }}</span></td>
						<td>{{ $order->creator->name ?? '' }}</td>
					</tr>
					@endforeach
					@endif
				</tbody>
			</table>
			@if($serverPaged)@include('partials.server-list-controls', ['orders' => $orders, 'position' => 'bottom'])@endif
		</div>
	</div>
</div>

<!-- Edit order Template Modal -->
<div class="modal fade" id="edit_template_modal" tabindex="-1" role="dialog" aria-labelledby="" aria-hidden="true">
	<div class="modal-dialog modal-lg">
		<div class="modal-content">
			<div class="modal-header" style="background-color: #579eb9; padding: 10px 0;">
				<legend style="color:#fff; text-align: center; margin-bottom:0;"><i class="far fa-edit"></i> &nbsp; Update order </legend>
				<button style="color: #fff;" type="button" class="close" data-dismiss="modal" aria-label="Close">
					<span aria-hidden="true" style="padding:10px 10px 0 0;">&times;</span>
				</button>
			</div>
			<form id="order_edit_form" class="form">
				@csrf
				<!-- Modal body -->
				<div class="modal-body">
					<div class="row justify-content-center form-group">
						<div class="col-md-11 alert alert-danger alert-dismissible fade show form_error" style="display:none" role="alert">
							<strong>Error Submission!!</strong> Please correct following info and resubmit. 
							<label>    </label>
							<button type="button" class="close close_error_alert">
								<span aria-hidden="true">&times;</span>
							</button>
						</div>
					</div>

					<div class="row justify-content-center form-group">
						<div class="col-md-3">
							<label for="Category_Name">Category Name: </label>
						</div>
						<div class="col-md-7">
							<select class="form-control Category_Name" name="Category_Name">
								<option selected="" value="" class='cat_opt'>-- Choose Category --</option>
								@if(!empty($categories))
								@foreach($categories as $category)
								<option value="{{$category->id}}" class='cat_opt'>{{$category->name}}</option>
								@endforeach
								@endif
							</select>
						</div>
					</div>

					<div class="row justify-content-center form-group">
						<div class="col-md-3">
							<label for="order_Name">order Name: </label>
						</div>
						<div class="col-md-7">
							<input type="text" class="form-control order_Name" name="order_Name">
						</div>
					</div>
					<div class="row justify-content-center form-group">
						<div class="col-md-3">
							<label for="impa_code">Impa Code No: </label>
						</div>
						<div class="col-md-7">
							<input type="number" class="form-control impa_code" name="Impa_Code_No">
						</div>
					</div>
					<div class="row justify-content-center form-group">
						<div class="col-md-3">
							<label for="measurement_unit">Measurement Unit: </label>
						</div>
						<div class="col-md-7">
							<input type="text" class="form-control measurement_unit" name="Measurement_Unit">
							<input type="hidden" class="form-control order_id" name="order_id">
						</div>
					</div>
				</div>
				<div class="modal-footer">
					<button type="button" class="btn btn-danger" data-dismiss="modal">Cancel</button>
					<button type="submit" class="btn btn-primary">Update order</button>
				</div>
			</form>
		</div>
	</div>
</div>
@include('pdf.logo-base64')
</div> 

@endsection
