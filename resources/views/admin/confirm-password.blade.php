@extends('admin.layout')

@section('bare', true)
@section('title', 'Confirm password')
@section('subtitle', 'This action changes how the platform runs')

@section('content')
    <form method="POST" action="{{ route('admin.password.confirm.store') }}" novalidate>
        @csrf
        <p class="small sa-muted">Signed in as <span class="fw-semibold">{{ auth('admin')->user()->email }}</span>. Re-enter your password; it is not asked again for 15 minutes.</p>
        <div class="mb-4">
            <label for="password" class="form-label">Password</label>
            <input id="password" type="password" name="password" placeholder="••••••••••••"
                   class="form-control @error('password') is-invalid @enderror" required autofocus autocomplete="current-password">
            @error('password')<div class="invalid-feedback">{{ $message }}</div>@enderror
        </div>
        <button type="submit" class="btn sa-btn w-100 mb-3">Confirm</button>
        <div class="text-center"><a href="{{ url()->previous(route('admin.dashboard')) }}" class="sa-link small">Cancel</a></div>
    </form>
@endsection
