@extends('auth.passwords.shell')

@section('title', 'Reset password')

@section('form')
<h2>Reset password</h2>
<div class="sub">Enter your email address and we will send you a link to set a new password.</div>

@if (session('status'))
<div class="login-status" role="status">{{ session('status') }}</div>
@endif

<form method="POST" action="{{ route('password.email') }}" novalidate>
	@csrf

	<div class="login-field">
		<label for="email">Email address</label>
		<div class="login-input-wrap">
			<i class="fas fa-envelope field-icon"></i>
			<input id="email" type="email" class="{{ $errors->has('email') ? 'is-invalid' : '' }}"
				name="email" value="{{ old('email') }}" placeholder="you@example.com" required autofocus>
		</div>
		@if ($errors->has('email'))
		<div class="login-error">{{ $errors->first('email') }}</div>
		@endif
	</div>

	<button type="submit" class="login-submit">Send reset link</button>
</form>
@endsection
