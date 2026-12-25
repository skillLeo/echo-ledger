@extends('share.layout')

@section('title', __('Confirm your email'))

@section('content')
    <div class="card">
        <h1>{{ __('Confirm your email to open this link') }}</h1>
        <p class="muted">{{ __('It was shared with :email. Before it opens, show that this address is yours: :app sends a link to it, and opening that link brings you back here.', ['email' => $email, 'app' => \App\Support\Brand::name()]) }}</p>
        <form method="post" action="{{ $action }}">
            @csrf
            <button type="submit">{{ __('Send me the link') }}</button>
        </form>
    </div>
@endsection
