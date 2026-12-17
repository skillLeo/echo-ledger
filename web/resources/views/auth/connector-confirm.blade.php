{{--
    Before the Allow page of Claude or ChatGPT (QA-H03 follow-up): the app would keep a lasting token to the recordings,
    so the person confirms it is them first, with what AccountProof accepts for the account. The proof counts 10 minutes.
--}}
@extends('site.layout')

@section('title', __('Confirm it’s you').' · '.\App\Support\Brand::name())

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
                <p class="hint">{{ __('Sent to :email. It works for 10 minutes.', ['email' => $email]) }}</p>
            @elseif ($kind === 'otp')
                <p class="hint">{{ __('Or one of your recovery codes.') }}</p>
            @endif
            @error('proof')
                <p class="error" role="alert">{{ $message }}</p>
            @enderror
            <div class="actions">
                <button type="submit" class="button">{{ __('Continue') }}</button>
                <a href="{{ url('/app') }}">{{ __('Cancel') }}</a>
            </div>
        </form>
    </div>
@endsection
