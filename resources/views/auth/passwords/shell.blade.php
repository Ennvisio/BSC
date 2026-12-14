<!doctype html>
{{-- Shared page for the two password screens, built from the same
	 css/login.css pieces as auth/login.blade.php so they look like the
	 same product and work on phones. A page provides @section('title')
	 and @section('form'). --}}
<html lang="en">
<head>
	<meta charset="utf-8">
	<meta name="viewport" content="width=device-width, initial-scale=1">
	<meta name="csrf-token" content="{{ csrf_token() }}">
	<link rel="apple-touch-icon" href="{{url('/images/logo.png')}}">
	<link rel="shortcut icon" href="{{url('/images/logo.png')}}">
	<title>@yield('title') — Bangladesh Shipping Corporation</title>

	<link rel="stylesheet" href="{{ asset('/assets/vendor/fonts/public-sans.css') }}">
	<link href="{{ asset('/assets/vendor/fontawesome/css/all.css') }}" rel="stylesheet">
	<link rel="stylesheet" href="{{url('/css/login.css')}}?v={{ file_exists(base_path('css/login.css')) ? filemtime(base_path('css/login.css')) : 1 }}">
</head>
<body>
	<div class="login-shell">
		<div class="login-brand">
			<div class="login-brand-inner">
				<div class="login-brand-mark"><img src="{{url('/images/logo.png')}}" alt="Logo"></div>
				<span class="bn">বাংলাদেশ শিপিং কর্পোরেশন</span>
				<h1>Bangladesh Shipping Corporation</h1>
				<p>Ship Repair Department — fleet requisitions, surveys, certificates, and vessel records in one place.</p>
				<span class="tag"><i class="fas fa-ship mr-1"></i> Ship Repair Dept.</span>
			</div>
		</div>

		<div class="login-form-side">
			<div class="login-card">
				@yield('form')

				<a class="login-forgot login-back" href="{{ route('login') }}">Back to sign in</a>
				<div class="login-foot">&copy; {{ date('Y') }} Bangladesh Shipping Corporation</div>
			</div>
		</div>
	</div>
</body>
</html>
