{{-- A new address from Google (GoogleController::adult): one tick, then its account is made. --}}
@extends('site.layout')

@section('title', __('Create your account').' · '.\App\Support\Brand::name())

@section('content')
    @include('auth.form-styles')
    <div class="account">
        <h1>{{ __('Create your account') }}</h1>
        <form method="post" action="{{ route('auth.google.adult.store') }}" class="card">
            @csrf
            <p style="margin: 0;">{!! __('New account for :email', ['email' => '<strong>'.e($email).'</strong>']) !!}</p>
            <label class="check"><input type="checkbox" name="adult" value="1" required autofocus> <span>{{ __('I am 18 or older') }}</span></label>
            @if (! empty($error))
                <p class="error" role="alert">{{ $error }}</p>
            @endif
            <div class="actions">
                <button type="submit" class="button">{{ __('Create my account') }}</button>
                <a href="{{ url('/app/login') }}">{{ __('Cancel') }}</a>
            </div>
        </form>
    </div>
@endsection
