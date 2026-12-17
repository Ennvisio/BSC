@extends('layouts.admin-master')
@section('main-content')
<div class="col-12">
	<div class="card">
		<div class="card-header pv-card-hader">
			<strong class="pptitle">Roles</strong>
			<button type="button" class="btn btn-primary" data-toggle="modal" data-target="#role-add-modal"><i class="fas fa-plus-square"></i> Add New Role</button>
		</div>
		<div class="card-body">
			@include('partials.role-definitions-notice')
			<div class="table-responsive">
				<table class="table table-bordered">
					<thead>
						<tr>
							<th>Role</th>
							<th>Department</th>
							<th>Type</th>
							<th>Users</th>
							<th>Permissions</th>
							<th>Status</th>
							<th class="action">Action</th>
						</tr>
					</thead>
					<tbody>
						@foreach($roles as $role)
						<tr>
							<td>{{ $role->name }}</td>
							<td>{{ $role->departmentLabel() }}</td>
							<td>{{ $role->is_builtin ? 'Built-in' : 'Custom' }}</td>
							<td>{{ $userCounts[$role->code] ?? 0 }}</td>
							{{-- On its own line: an echo straight after the closing directive is printed as code. --}}
							@php $tickable = array_diff(\App\Support\PermissionCatalog::keysFor($role->department, ! $role->is_builtin), array_keys(\App\Support\PermissionCatalog::RAISE_SIDES)); @endphp
							<td>{{ $role->isLocked() ? 'Full access' : count(array_intersect($role->permissions, $tickable)).' of '.count($tickable) }}</td>
							<td><span class="badge {{ $role->is_active ? 'badge-success' : 'badge-secondary' }}">{{ $role->is_active ? 'Active' : 'Off' }}</span></td>
							<td class="action">
								<a class="btn btn-info" href="{{ route('role-definitions.edit', $role) }}" title="{{ $role->isLocked() ? 'View' : 'Edit' }} {{ $role->name }}"><i class="fas {{ $role->isLocked() ? 'fa-eye' : 'fa-edit' }}"></i></a>
							</td>
						</tr>
						@endforeach
					</tbody>
				</table>
			</div>
		</div>
	</div>
</div>

<div class="modal fade" id="role-add-modal" tabindex="-1" role="dialog" aria-labelledby="role-add-title" aria-hidden="true">
	<div class="modal-dialog" role="document">
		<div class="modal-content">
			<form method="POST" action="{{ route('role-definitions.store') }}">
				@csrf
				<div class="modal-header">
					<h5 class="modal-title" id="role-add-title">Add New Role</h5>
					<button type="button" class="close" data-dismiss="modal" aria-label="Close"><span aria-hidden="true">&times;</span></button>
				</div>
				<div class="modal-body">
					<div class="form-group">
						<label for="role-name">Role name</label>
						<input type="text" class="form-control" id="role-name" name="name" maxlength="60" value="{{ old('name') }}" required>
					</div>
					<div class="form-group">
						<label for="role-department">Department</label>
						<select class="form-control" id="role-department" name="department" required>
							<option value="">Choose a department</option>
							@foreach(\App\RoleDefinition::DEPARTMENTS as $value => $label)
							<option value="{{ $value }}" @selected(old('department') === $value)>{{ $label }}</option>
							@endforeach
						</select>
						<small class="form-text text-muted">This cannot be changed later. Ship roles only see their own vessel and can never delete records.</small>
					</div>
					<div class="form-group mb-0">
						<label for="role-copy">Copy permissions from (optional)</label>
						<select class="form-control" id="role-copy" name="copy_from">
							<option value="">Start with none</option>
							@foreach($roles as $role)
							<option value="{{ $role->id }}" @selected((string) old('copy_from') === (string) $role->id)>{{ $role->name }}</option>
							@endforeach
						</select>
						<small class="form-text text-muted">Only permissions the chosen department may have are copied.</small>
					</div>
				</div>
				<div class="modal-footer">
					<button type="button" class="btn btn-secondary" data-dismiss="modal">Cancel</button>
					<button type="submit" class="btn btn-primary">Create Role</button>
				</div>
			</form>
		</div>
	</div>
</div>
@endsection
