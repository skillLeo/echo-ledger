@extends('site.layout')

@section('title', __('Confirm it is you').' · '.\App\Support\Brand::name())

@section('content')
    @include('auth.form-styles')
    <div class="account">
        <h1>{{ $link ? __('Link Google to your account') : __('One more step') }}</h1>
        <form method="post" action="{{ route('auth.google.confirm.store') }}" class="card">
            @csrf
            @if ($link)
                <p style="margin: 0;">{!! __('An :brand account already uses :email. To sign in with Google from now on, confirm it is yours.', ['brand' => e(\App\Support\Brand::name()), 'email' => '<strong>'.e($email).'</strong>']) !!}</p>
            @else
                <p style="margin: 0;">{!! __('Your account :email has two-step sign-in.', ['email' => '<strong>'.e($email).'</strong>']) !!}</p>
            @endif
            @if ($twoFactor)
                <label>{{ __('Code from your authenticator app, or a recovery code') }}
                    <input type="text" name="code" inputmode="text" autocomplete="one-time-code" dir="ltr" required autofocus maxlength="64">
                </label>
            @else
                <label>{{ __('Your :brand password', ['brand' => \App\Support\Brand::name()]) }}
                    <input type="password" name="password" autocomplete="current-password" required autofocus>
                </label>
            @endif
            @if (! empty($error))
                <p class="error" role="alert">{{ $error }}</p>
            @endif
            <div class="actions">
                <button type="submit" class="button">{{ $link ? __('Link and sign in') : __('Sign in') }}</button>
                <a href="{{ url('/app/login') }}">{{ __('Cancel') }}</a>
            </div>
        </form>
    </div>
@endsection
