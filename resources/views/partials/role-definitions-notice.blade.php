<div class="alert alert-info">
	A change applies from the next page a user opens. A vessel that uses its own onboard server gets the change at its next sync, and keeps the old access until then.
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
