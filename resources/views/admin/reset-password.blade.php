@extends('admin.layout')

@section('title', 'Reset password')
@section('subtitle', 'Enter the code sent to your email and choose a new password')

@section('content')
    <form method="POST" action="{{ route('admin.password.update') }}" novalidate>
        @csrf
        <p class="small sa-muted mb-3">Code sent to <strong>{{ $email }}</strong> if it belongs to an active admin.</p>
        <div class="mb-3">
            <label for="code" class="form-label">Reset code</label>
            <input id="code" type="text" name="code" inputmode="numeric" maxlength="10"
                   class="form-control @error('code') is-invalid @enderror" required autofocus autocomplete="one-time-code">
            @error('code')<div class="invalid-feedback">{{ $message }}</div>@enderror
        </div>
        <div class="mb-3">
            <label for="password" class="form-label">New password</label>
            <input id="password" type="password" name="password" placeholder="12+ characters"
                   class="form-control @error('password') is-invalid @enderror" required autocomplete="new-password">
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
            <a href="{{ route('admin.password.request') }}" class="sa-link small">Request a new code</a>
            <span class="sa-muted small mx-1">·</span>
            <a href="{{ route('admin.login') }}" class="sa-link small">Back to login</a>
        </div>
    </form>
@endsection
