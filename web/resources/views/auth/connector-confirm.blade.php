{{--
    Before the Allow page of Claude or ChatGPT (QA-H03 follow-up): the app would keep a lasting token to the recordings,
    so the person confirms it is them first, with what AccountProof accepts for the account. The proof counts 10 minutes.
--}}
@extends('site.layout')

@section('title', __('Confirm it’s you').' · '.\App\Support\Brand::name())

@section('signed-in-as', $email)

@section('content')
    @include('auth.form-styles')
    <div class="account">
        <h1>{{ __('Confirm it’s you') }}</h1>
        <form method="post" action="{{ route('connector.confirm') }}" class="card">
            @csrf
            <input type="hidden" name="back" value="{{ $back }}">
            <p style="margin: 0;">{{ __(':app wants to read your recordings. To connect it, confirm it is you.', ['app' => $name]) }}</p>
            <label>
                @if ($kind === 'otp')
                    {{ __('Code from your authenticator app') }}
                @elseif ($kind === 'email_code')
                    {{ __('Code from your email') }}
                @else
                    {{ __('Your password') }}
                @endif
                <input @if ($kind === 'password') type="password" autocomplete="current-password" @else type="text" autocomplete="one-time-code" dir="ltr" @endif
                    name="proof" required autofocus maxlength="255">
            </label>
            @if ($kind === 'email_code')
                <p class="hint">
                    @if ($codeSent)
                        {{ __('Sent to :email. It works for 10 minutes.', ['email' => $email]) }}
                    @else
                        {{ __('We email the code to :email when you ask for it.', ['email' => $email]) }}
                    @endif
                    <button type="submit" form="el-connector-code" style="background: none; border: 0; padding: 0; color: var(--accent); font: inherit; cursor: pointer; text-decoration: underline;">{{ $codeSent ? __('Send another code') : __('Email me a code') }}</button>
                </p>
            @elseif ($kind === 'otp')
                <p class="hint">{{ __('Or one of your recovery codes.') }}</p>
            @endif
            @error('proof')
                <p class="error" role="alert">{{ $message }}</p>
            @enderror
            <div class="actions">
                <button type="submit" class="button">{{ __('Continue') }}</button>
                {{-- Cancel is the consent page's Deny: the app hears no, as when Cancel is pressed there. --}}
                <button type="submit" form="el-connector-deny" class="button secondary">{{ __('Cancel') }}</button>
            </div>
        </form>
        <form id="el-connector-deny" method="post" action="{{ route('passport.authorizations.deny') }}">
            @csrf
            @method('DELETE')
            <input type="hidden" name="auth_token" value="{{ $authToken }}">
        </form>
        @if ($kind === 'email_code')
            <form id="el-connector-code" method="post" action="{{ route('connector.code') }}">
                @csrf
                <input type="hidden" name="back" value="{{ $back }}">
            </form>
        @endif
    </div>
@endsection
