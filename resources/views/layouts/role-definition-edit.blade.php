@extends('layouts.admin-master')
@section('main-content')
@php
	$locked = $role->isLocked();
	$chosen = $errors->any() && old('_form') === 'permissions' ? (array) old('permissions', []) : $role->permissions;
	$sides = \App\Support\PermissionCatalog::RAISE_SIDES;
	$side = $errors->any() && old('_form') === 'permissions' ? old('raise_side') : (array_values(array_intersect(array_keys($sides), $role->permissions))[0] ?? null);
	$actions = ['created' => 'Created', 'updated' => 'Changed', 'reset' => 'Reset to default', 'activated' => 'Switched on', 'deactivated' => 'Switched off'];
@endphp
<style>
	.role-modules{ display:grid; grid-template-columns:repeat(auto-fill, minmax(320px, 1fr)); gap:16px; }
	.role-module{ border:1px solid var(--srd-border); border-radius:var(--srd-radius); padding:14px 16px; margin:0; min-width:0; }
	.role-module legend{ font-size:14px; font-weight:600; width:auto; padding:0 6px; margin:0; }
	.role-module label{ display:flex; gap:9px; align-items:flex-start; margin:0; padding:5px 0; font-weight:400; cursor:pointer; }
	.role-module input{ margin-top:4px; flex:none; }
	#raise-side{ margin:4px 0 0 22px; padding-left:12px; border-left:2px solid var(--srd-border); }
	.role-module small{ color:var(--srd-muted); }
</style>
<div class="col-12">
	<div class="card">
		<div class="card-header pv-card-hader">
			<strong class="pptitle">{{ $role->name }}</strong>
			<a class="btn btn-secondary" href="{{ route('role-definitions.index') }}"><i class="fas fa-arrow-left"></i> All Roles</a>
		</div>
		<div class="card-body">
			@include('partials.role-definitions-notice')
			<p class="text-muted">
				{{ $role->departmentLabel() }}, {{ $role->is_builtin ? 'built-in' : 'custom' }} role, {{ $userCount }} {{ $userCount === 1 ? 'user' : 'users' }}.
				@if(! $role->is_active) This role is switched off. @endif
				@if($locked) The Super Admin role always has full access and cannot be changed. @endif
				@if($role->department === 'ship') Ship roles only see their own vessel and can never delete records. @endif
			</p>

			<form method="POST" action="{{ route('role-definitions.update', $role) }}" id="role-form">
				@csrf
				<input type="hidden" name="_form" value="permissions">
				@unless($role->is_builtin)
				<div class="form-group" style="max-width:420px;">
					<label for="role-name">Role name</label>
					<input type="text" class="form-control" id="role-name" name="name" maxlength="60" value="{{ old('name', $role->name) }}" required>
				</div>
				@endunless

				<div class="role-modules">
					@foreach($modules as $module => $permissions)
					<fieldset class="role-module">
						<legend>{{ $module }}</legend>
						@foreach(array_diff_key($permissions, $sides) as $key => $permission)
						@php $keep = in_array($key, $kept, true); @endphp
						<label>
							<input type="checkbox" name="permissions[]" value="{{ $key }}" data-requires="{{ $permission['requires'] }}" @checked($locked || $keep || in_array($key, $chosen, true)) @disabled($locked || $keep)>
							<span>{{ $permission['label'] }}
								@if($keep && ! $locked)<br><small>Always on: this role acts on these requisitions.</small>@endif
							</span>
						</label>
						@endforeach
						@if(isset($permissions['raise.deck']))
						<div id="raise-side" role="radiogroup" aria-label="Which side it raises requisitions for">
							@foreach(array_keys($sides) as $key)
							<label>
								<input type="radio" name="raise_side" value="{{ $key }}" @checked($side === $key)>
								<span>{{ $permissions[$key]['label'] }}</span>
							</label>
							@endforeach
							<small>A user with this role also confirms receipt of what the role raised.</small>
						</div>
						@endif
					</fieldset>
					@endforeach
				</div>

				<p class="text-muted mt-3">Approving requisitions, creating users and managing roles are fixed and cannot be ticked here. @if($role->is_builtin) So is raising requisitions: Chief Officer and Second Engineer always can. @endif</p>
				@unless($locked)
				<button type="submit" class="btn btn-primary"><i class="fas fa-check-square"></i> Save Role</button>
				@endunless
			</form>

			@if($role->is_builtin && ! $locked)
			<form method="POST" action="{{ route('role-definitions.reset', $role) }}" class="mt-3" onsubmit="return confirm('Put this role back to its default access?');">
				@csrf
				<button type="submit" class="btn btn-secondary"><i class="fas fa-undo"></i> Reset to Default</button>
			</form>
			@elseif(! $role->is_builtin)
			<form method="POST" action="{{ route('role-definitions.toggle', $role) }}" class="mt-3">
				@csrf
				<button type="submit" class="btn btn-secondary">{{ $role->is_active ? 'Switch Role Off' : 'Switch Role On' }}</button>
			</form>
			@endif
		</div>
	</div>

	<div class="card">
		<div class="card-header pv-card-hader"><strong class="pptitle">Recent Changes</strong></div>
		<div class="card-body">
			@if($history->isEmpty())
			<p class="text-muted mb-0">This role has not been changed.</p>
			@else
			<div class="table-responsive">
				<table class="table table-bordered mb-0">
					<thead><tr><th>When</th><th>Who</th><th>Action</th><th>Details</th></tr></thead>
					<tbody>
						@foreach($history as $change)
						<tr>
							<td>{{ $change->created_at->format('d M Y, h:i A') }}</td>
							<td>{{ $change->user_name }}</td>
							<td>{{ $actions[$change->action] ?? $change->action }}</td>
							<td>
								@if(! empty($change->changes['name']))<div>Renamed from {{ $change->changes['name'][0] }} to {{ $change->changes['name'][1] }}</div>@endif
								@foreach(['added' => 'Added', 'removed' => 'Removed'] as $kind => $word)
								@if(! empty($change->changes[$kind]))<div>{{ $word }}: {{ implode('; ', array_map([\App\Support\PermissionCatalog::class, 'label'], $change->changes[$kind])) }}</div>@endif
								@endforeach
							</td>
						</tr>
						@endforeach
					</tbody>
				</table>
			</div>
			@endif
		</div>
	</div>
</div>
<script>
	// The Deck or Engine choice only matters once the role may raise something.
	function showRaiseSide() {
		var block = document.getElementById('raise-side');
		if (block) { block.hidden = !document.querySelector('#role-form input[value="requisitions.raise"]:checked, #role-form input[value="service_requisitions.raise"]:checked'); }
	}
	showRaiseSide();
	// Ticking "edit" ticks the "view" it needs; unticking "view" unticks what
	// needs it. The server applies the first rule again when saving.
	document.getElementById('role-form').addEventListener('change', function (event) {
		var box = event.target;
		if (box.type !== 'checkbox') { return; }
		this.querySelectorAll('input[type=checkbox]').forEach(function (other) {
			if (other.disabled) { return; }
			if (box.checked && other.value === box.dataset.requires) { other.checked = true; }
			if (!box.checked && other.dataset.requires === box.value) { other.checked = false; }
		});
		showRaiseSide();
	});
</script>
@endsection
