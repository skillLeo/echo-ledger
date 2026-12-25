@extends('share.layout')

@section('title', __('Sign in to open this link'))

@section('content')
    <div class="card">
        <h1>{{ __('Sign in to open this link') }}</h1>
        <p class="muted">{{ __('It was shared with named people. Sign in to :app with the email it was shared with, and it opens.', ['app' => \App\Support\Brand::name()]) }}</p>
        <p class="actions"><a class="button" href="{{ $loginUrl }}">{{ __('Sign in') }}</a></p>
    </div>
@endsection
