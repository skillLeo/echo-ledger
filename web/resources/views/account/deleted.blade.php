@extends('site.frame')

@section('title', __('Account deletion scheduled').' · '.\App\Support\Brand::name())

@section('content')
    @include('auth.form-styles')
    <div class="account">
        <h1>{{ __('Your account will be deleted') }}</h1>
        <div class="card">
            <p style="margin: 0;">{!! __('It is erased on :date, with everything only it owns. You are signed out everywhere, and the email with this date is on its way.', ['date' => '<strong>'.e($date).'</strong>']) !!}</p>
            <p class="hint">{!! __('Changed your mind? Sign in before then and choose "Keep my account".') !!}</p>
            <div class="actions"><a class="button secondary" href="{{ url('/app/login') }}">{{ __('Sign in') }}</a></div>
        </div>
    </div>
@endsection
