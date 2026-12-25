{{-- An invite link's page (v1.8 P6.3, JoinController): "Join Acme on EchoLedger". --}}
@extends('site.layout')

@section('title', __('Join :workspace on :brand', ['workspace' => $workspace, 'brand' => $brand]))

@section('content')
    @include('auth.form-styles')
    <div class="account">
        <h1>{{ __('Join :workspace on :brand', ['workspace' => $workspace, 'brand' => $brand]) }}</h1>
        <div class="card">
            <p style="margin: 0;">
                {!! $inviter
                    ? __(':inviter invited you to :workspace as :role.', ['inviter' => '<strong>'.e($inviter).'</strong>', 'workspace' => '<strong>'.e($workspace).'</strong>', 'role' => e($role)])
                    : __('You were invited to :workspace as :role.', ['workspace' => '<strong>'.e($workspace).'</strong>', 'role' => e($role)]) !!}
            </p>
            <p class="hint">{{ __('What you record stays yours: nobody in the team sees it unless you share it. Your own workspace stays private too.') }}</p>
            @if ($user && $member)
                <p style="margin: 0;">{!! __('You are in :workspace already, signed in as :email.', ['workspace' => e($workspace), 'email' => '<strong>'.e($user->email).'</strong>']) !!}</p>
                <div class="actions"><a class="button" href="{{ url('/app') }}">{{ __('Open :workspace', ['workspace' => $workspace]) }}</a></div>
            @elseif ($user)
                <form method="post" action="{{ $action }}">
                    @csrf
                    <p style="margin: 0;">{!! __('Signed in as :email.', ['email' => '<strong>'.e($user->email).'</strong>']) !!}</p>
                    <div class="actions"><button type="submit" class="button">{{ __('Join :workspace', ['workspace' => $workspace]) }}</button></div>
                </form>
            @else
                <div class="actions">
                    @if ($signUp)<a class="button" href="{{ $signUp }}">{{ __('Create your account') }}</a>@endif
                    <a class="button {{ $signUp ? 'secondary' : '' }}" href="{{ $signIn }}">{{ __('I have an account: sign in') }}</a>
                </div>
            @endif
        </div>
    </div>
@endsection
