@extends('admin.layout')

@section('title', 'Enter your code')
@section('subtitle', 'Sent by ' . ($channel === 'sms' ? 'SMS' : 'email') . ' to ' . $destination)

@section('content')
    <form method="POST" action="{{ route('admin.login.otp.verify.submit') }}" novalidate>
        @csrf
        <div class="mb-4">
            <label for="code" class="form-label">{{ \App\Handlers\OtpHandler::DEFAULT_LENGTH }}-digit code</label>
            <input id="code" name="code" inputmode="numeric" pattern="[0-9]*" maxlength="{{ \App\Handlers\OtpHandler::DEFAULT_LENGTH }}" autocomplete="one-time-code" placeholder="••••••"
                   class="form-control text-center fs-4 font-monospace @error('code') is-invalid @enderror" style="letter-spacing: .5em" required autofocus>
            @error('code')<div class="invalid-feedback">{{ $message }}</div>@enderror
            <div class="form-text">Any code you were sent in the last {{ \App\Handlers\OtpHandler::EXPIRY_MINUTES }} minutes works, once.</div>
        </div>
        <button type="submit" class="btn sa-btn w-100 mb-3">Sign in</button>
    </form>
    <form method="POST" action="{{ route('admin.login.otp.resend') }}" class="mb-3">
        @csrf
        <button type="submit" class="btn sa-btn-ghost w-100" data-countdown="{{ $resendIn }}" data-countdown-label="Send a new code">Send a new code</button>
    </form>
    <div class="text-center"><a href="{{ route('admin.login.otp') }}" class="sa-link small">Use another email or channel</a></div>
@endsection
