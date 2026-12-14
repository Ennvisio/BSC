@extends('auth.passwords.shell')

@section('title', 'Set a new password')

@section('form')
<h2>Set a new password</h2>
<div class="sub">Choose a new password for your account.</div>

<form method="POST" action="{{ route('password.update') }}" novalidate>
	@csrf
	<input type="hidden" name="token" value="{{ $token }}">

	<div class="login-field">
		<label for="email">Email address</label>
		<div class="login-input-wrap">
			<i class="fas fa-envelope field-icon"></i>
			<input id="email" type="email" class="{{ $errors->has('email') ? 'is-invalid' : '' }}"
				name="email" value="{{ $email ?? old('email') }}" placeholder="you@example.com" required autofocus>
		</div>
		@if ($errors->has('email'))
		<div class="login-error">{{ $errors->first('email') }}</div>
		@endif
	</div>

	<div class="login-field">
		<label for="password">New password</label>
		<div class="login-input-wrap">
			<i class="fas fa-lock field-icon"></i>
			<input id="password" type="password" class="{{ $errors->has('password') ? 'is-invalid' : '' }}"
				name="password" required autocomplete="new-password">
		</div>
		@if ($errors->has('password'))
		<div class="login-error">{{ $errors->first('password') }}</div>
		@endif
	</div>

	<div class="login-field">
		<label for="password-confirm">Confirm new password</label>
		<div class="login-input-wrap">
			<i class="fas fa-lock field-icon"></i>
			<input id="password-confirm" type="password" name="password_confirmation" required autocomplete="new-password">
		</div>
	</div>

	<button type="submit" class="login-submit">Save new password</button>
</form>
@endsection
