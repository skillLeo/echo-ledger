@extends('site.layout')

@section('title', __('Sign in a device').' · '.\App\Support\Brand::name())

@section('content')
    @include('auth.form-styles')
    <div class="account">
        {{-- In the console's language; the device and the address keep their own direction. --}}
        <h1>{{ __('Sign in :brand on :device?', ['brand' => \App\Support\Brand::name(), 'device' => $params['name']]) }}</h1>
        <form method="post" action="{{ route('device.sign-in.approve') }}" class="card">
            @csrf
            @foreach (['code_challenge', 'code_challenge_method', 'state', 'redirect_uri', 'name', 'platform'] as $field)
                <input type="hidden" name="{{ $field }}" value="{{ $params[$field] }}">
            @endforeach
            <p style="margin: 0;">{!! __($workspace ? 'The :brand app on :device (:platform) will sign in as :email and record into :workspace.' : 'The :brand app on :device (:platform) will sign in as :email.', ['brand' => e(\App\Support\Brand::name()), 'device' => '<strong>'.e($params['name']).'</strong>', 'platform' => e($platform), 'email' => '<strong><bdi>'.e($email).'</bdi></strong>', 'workspace' => '<strong>'.e((string) $workspace).'</strong>']) !!}</p>
            <p class="hint">{{ __('Approve only if you started this sign-in in the app yourself, just now. You can revoke the device at any time under Account → Devices.') }}</p>
            @if ($proof !== null)
                {{-- The app keeps a lasting token: confirm it's you first, unless this browser did in the last 10 minutes. --}}
                <label>
                    {{ match ($proof) { 'otp' => __('Code from your authenticator app'), 'email_code' => __('Code from your email'), default => __('Your password') } }}
                    <input @if ($proof === 'password') type="password" autocomplete="current-password" @else type="text" autocomplete="one-time-code" dir="ltr" @endif
                        name="proof" required autofocus maxlength="255">
                </label>
                @if ($proof === 'email_code')
                    <p class="hint">
                        {{ $codeSent ? __('Sent to :email. It works for 10 minutes.', ['email' => $email]) : __('We email the code to :email when you ask for it.', ['email' => $email]) }}
                        <button type="submit" name="send_code" value="1" formnovalidate style="background: none; border: 0; padding: 0; color: var(--accent); font: inherit; cursor: pointer; text-decoration: underline;">{{ $codeSent ? __('Send another code') : __('Email me a code') }}</button>
                    </p>
                @elseif ($proof === 'otp')
                    <p class="hint">{{ __('Or one of your recovery codes.') }}</p>
                @endif
                @error('proof')
                    <p class="error" role="alert">{{ $message }}</p>
                @enderror
            @endif
            <div class="actions">
                <button type="submit" class="button">{{ __('Sign in') }}</button>
                <button type="submit" name="cancel" value="1" formnovalidate class="button secondary">{{ __('Cancel') }}</button>
            </div>
        </form>
        <form method="post" action="{{ route('filament.app.auth.logout') }}" style="margin-top: 12px;">
            @csrf
            <button type="submit" style="background: none; border: 0; padding: 0; color: var(--accent); font: inherit; cursor: pointer; text-decoration: underline;">{{ __('Not you? Use another account') }}</button>
        </form>
    </div>
@endsection
