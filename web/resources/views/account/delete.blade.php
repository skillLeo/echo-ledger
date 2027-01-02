@extends('site.frame')

@section('title', __('Delete your account').' · '.\App\Support\Brand::name())

@section('content')
    @include('auth.form-styles')
    <div class="account">
        <h1>{{ __('Delete your account') }}</h1>
        @if ($user === null)
            <div class="card">
                <p style="margin: 0;">{{ __('Deleting your :brand account erases, after 7 days, everything only it owns: your recordings with their audio, transcripts and screens, your projects with their files and notes, and your devices.', ['brand' => \App\Support\Brand::name()]) }} {{ __('A recording you sent that a teammate saved stays with that teammate.') }}</p>
                <p class="hint">{!! __('Until then you can change your mind: sign in and choose "Keep my account". To keep a copy first, use Settings → Privacy & data → Export my data in the console.') !!}</p>
                <div class="actions"><a class="button" href="{{ route('account.delete', ['sign_in' => 1]) }}">{{ __('Sign in to continue') }}</a></div>
            </div>
        @elseif ($user->isBeingDeleted())
            <div class="card">
                <p style="margin: 0;">{!! __('The account :email will be erased on :date.', ['email' => '<strong>'.e($user->email).'</strong>', 'date' => '<strong>'.e($date).'</strong>']) !!}</p>
                <p class="hint">{!! __('Changed your mind? Open the console and choose "Keep my account".') !!}</p>
                <div class="actions"><a class="button secondary" href="{{ url('/app') }}">{{ __('Open the console') }}</a></div>
            </div>
        @else
            <form method="post" action="{{ route('account.delete.store') }}" class="card">
                @csrf
                <p style="margin: 0;">{!! __('You are signed in as :email. In 7 days this account is erased with its recordings, transcripts, screens, files, projects and devices. You are signed out everywhere now.', ['email' => '<strong>'.e($user->email).'</strong>']) !!}</p>
                @if ($user->hasTwoFactor())
                    <label>{{ __('Code from your authenticator app, or a recovery code') }}
                        <input type="text" name="code" autocomplete="one-time-code" dir="ltr" required maxlength="64">
                    </label>
                @elseif (! empty($googleConfirmed))
                    <p class="hint">{{ __('Confirmed with your Google account.') }}</p>
                @elseif (! empty($byEmail))
                    {{-- No password of its own: Google first where it is linked, or a code by email, which only its button sends. --}}
                    @if (! empty($googleUrl))
                        <div class="actions"><a class="button secondary" href="{{ $googleUrl }}">{{ __('Confirm with Google') }}</a></div>
                        <p class="hint" style="text-align: center;">{{ __('or') }}</p>
                    @endif
                    <label>{{ __('Code from your email') }}
                        <input type="text" name="code" autocomplete="one-time-code" dir="ltr" required maxlength="64">
                    </label>
                    <p class="hint">
                        {{ ! empty($codeSent) ? __('Sent to :email. It works for 10 minutes.', ['email' => $user->email]) : __('We email the code to :email when you ask for it.', ['email' => $user->email]) }}
                        <button type="submit" form="el-delete-code" style="background: none; border: 0; padding: 0; color: var(--accent); font: inherit; cursor: pointer; text-decoration: underline;">{{ ! empty($codeSent) ? __('Send another code') : __('Email me a code') }}</button>
                    </p>
                @else
                    <label>{{ __('Your password') }}
                        <input type="password" name="password" autocomplete="current-password" required>
                    </label>
                    @if ($user->google_id !== null)
                        <p class="hint">{{ __('Made your account with Google and never set a password?') }}
                            @if (! empty($googleUrl))
                                {!! __(':link instead.', ['link' => '<a href="'.e($googleUrl).'">'.e(__('Confirm with Google')).'</a>']) !!}
                            @else
                                {!! __('Sign out, then use "Forgot password?" on the sign-in page to set one.') !!}
                            @endif
                        </p>
                    @endif
                @endif
                <label class="check"><input type="checkbox" name="understood" value="1" required> <span>{{ __('I understand that after 7 days this cannot be undone.') }}</span></label>
                @if (! empty($error))
                    <p class="error" role="alert">{{ $error }}@if (! empty($workspaceUrl)) <a href="{{ $workspaceUrl }}">{{ __('Open the Workspace page') }}</a>@endif</p>
                @endif
                @if ($errors->any())
                    <p class="error" role="alert">{{ $errors->first() }}</p>
                @endif
                <div class="actions">
                    <button type="submit" class="button danger">{{ __('Delete my account') }}</button>
                    <a href="{{ url('/app') }}">{{ __('Cancel') }}</a>
                </div>
            </form>
            @if (! empty($byEmail))
                <form id="el-delete-code" method="post" action="{{ route('account.delete.code') }}">
                    @csrf
                </form>
            @endif
        @endif
    </div>
@endsection
