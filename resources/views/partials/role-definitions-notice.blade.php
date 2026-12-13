{{-- Remove once menus and pages read these permissions (step 2). --}}
<div class="alert alert-warning">
	<strong>Not in effect yet.</strong> You can create and edit roles here, but menus and pages do not use these settings yet, and new roles cannot be given to users yet. What you save will apply once that part is ready.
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
