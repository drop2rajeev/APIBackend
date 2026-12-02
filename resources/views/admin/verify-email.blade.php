@extends('admin.layout')

@section('bare', true)
@section('title', 'Verify your email')
@section('subtitle', 'One last step before the control centre')

@section('content')
    <p class="sa-muted mb-4">
        We sent a verification link to <span class="text-white fw-semibold">{{ auth('admin')->user()->email }}</span>.
        Open it to activate your admin access. The link is valid for 60 minutes.
    </p>
    <form method="POST" action="{{ route('admin.verification.send') }}" class="mb-3">
        @csrf
        <button type="submit" class="btn sa-btn w-100">Resend verification link</button>
    </form>
    <form method="POST" action="{{ route('admin.logout') }}" class="text-center">
        @csrf
        <button type="submit" class="btn btn-link sa-link small p-0">Log out</button>
    </form>
@endsection
