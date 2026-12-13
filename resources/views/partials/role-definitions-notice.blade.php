{{-- Remove once roles are sent to ships (dynamic roles, step 3). --}}
<div class="alert alert-info">
	A change applies from the next page a user opens. Roles are not sent to ships yet: a vessel that uses its own onboard server keeps the default access of the built-in roles, and its crew cannot be given a new role.
</div>
@if(session('message'))
<div class="alert alert-info">{{ session('message') }}</div>
@endif
@if($errors->any())
<div class="alert alert-danger">
	@foreach($errors->all() as $error)
	<div>{{ $error }}</div>
	@endforeach
</div>
@endif
