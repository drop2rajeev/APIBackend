@extends('admin.layout')

@section('title', 'Forgot password')
@section('subtitle', 'Get a password reset link by email')

@section('content')
    <form method="POST" action="{{ route('admin.password.email') }}" novalidate>
        @csrf
        <div class="mb-4">
            <label for="email" class="form-label">Admin email</label>
            <input id="email" type="email" name="email" value="{{ old('email') }}" placeholder="you@company.com"
                   class="form-control @error('email') is-invalid @enderror" required autofocus autocomplete="username">
            @error('email')<div class="invalid-feedback">{{ $message }}</div>@enderror
        </div>
        <button type="submit" class="btn sa-btn w-100 mb-3">Send reset link</button>
        <div class="text-center">
            <a href="{{ route('admin.login') }}" class="sa-link small">Back to login</a>
        </div>
    </form>
@endsection
