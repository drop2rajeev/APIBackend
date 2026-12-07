@extends('admin.layout')

@section('title', 'Sign in with a code')
@section('subtitle', 'We send a ' . \App\Handlers\OtpHandler::DEFAULT_LENGTH . '-digit one-time code')

@section('content')
    <form method="POST" action="{{ route('admin.login.otp.send') }}" novalidate>
        @csrf
        <div class="mb-3">
            <label for="email" class="form-label">Admin email</label>
            <input id="email" type="email" name="email" value="{{ old('email', session('admin_otp.email')) }}" placeholder="you@company.com"
                   class="form-control @error('email') is-invalid @enderror" required autofocus autocomplete="username">
            @error('email')<div class="invalid-feedback">{{ $message }}</div>@enderror
        </div>
        <div class="mb-4">
            <span class="form-label d-block">Send the code by</span>
            @foreach ($channels as $channel)
                <div class="form-check form-check-inline">
                    <input class="form-check-input" type="radio" name="channel" id="channel-{{ $channel }}" value="{{ $channel }}" @checked(old('channel', $channels[0]) === $channel)>
                    <label class="form-check-label" for="channel-{{ $channel }}">{{ $channel === 'sms' ? 'SMS to my mobile' : 'Email' }}</label>
                </div>
            @endforeach
            @error('channel')<div class="small mt-1" style="color: var(--sa-danger)">{{ $message }}</div>@enderror
        </div>
        <button type="submit" class="btn sa-btn w-100 mb-3">Send code</button>
        <div class="text-center"><a href="{{ route('admin.login') }}" class="sa-link small">Sign in with password instead</a></div>
    </form>
@endsection
