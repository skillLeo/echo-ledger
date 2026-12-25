@extends('share.layout')

@section('title', __('Password needed'))

@section('content')
    <div class="card">
        <h1>{{ ($project ?? false) ? __('These recordings are protected') : __('This transcript is protected') }}</h1>
        <p class="muted">{{ ($project ?? false) ? __('Enter the password you were given to see them.') : __('Enter the password you were given to read it.') }}</p>
        <form method="post" action="{{ $action }}">
            @csrf
            <label for="password" class="muted">{{ __('Password') }}</label>
            <input id="password" name="password" type="password" autocomplete="current-password" required autofocus>
            @if ($error)
                <p class="error" role="alert">{{ $error }}</p>
            @endif
            <button type="submit">{{ ($project ?? false) ? __('Open recordings') : __('Open transcript') }}</button>
        </form>
    </div>
@endsection
