@extends('admin.layout')

@section('title', 'Reset password')
@section('subtitle', 'Choose a new password')

@section('content')
    <form method="POST" action="{{ route('admin.password.update') }}" novalidate>
        @csrf
        <input type="hidden" name="token" value="{{ $token }}">
        <div class="mb-3">
            <label for="email" class="form-label">Admin email</label>
            <input id="email" type="email" name="email" value="{{ old('email', $email) }}"
                   class="form-control @error('email') is-invalid @enderror" required autocomplete="username">
            @error('email')<div class="invalid-feedback">{{ $message }}</div>@enderror
        </div>
        <div class="mb-3">
            <label for="password" class="form-label">New password</label>
            <input id="password" type="password" name="password" placeholder="12+ characters"
                   class="form-control @error('password') is-invalid @enderror" required autofocus autocomplete="new-password">
            @error('password')<div class="invalid-feedback">{{ $message }}</div>@enderror
            <div class="form-text sa-muted">At least 12 characters with upper and lower case, a number and a symbol.</div>
        </div>
        <div class="mb-4">
            <label for="password_confirmation" class="form-label">Confirm new password</label>
            <input id="password_confirmation" type="password" name="password_confirmation"
                   class="form-control" required autocomplete="new-password">
        </div>
        <button type="submit" class="btn sa-btn w-100 mb-3">Reset password</button>
        <div class="text-center">
            <a href="{{ route('admin.login') }}" class="sa-link small">Back to login</a>
        </div>
    </form>
@endsection
