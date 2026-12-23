@extends('site.layout')

@section('title', __('Connect an app').' · '.\App\Support\Brand::name())

@section('signed-in-as', $email)

@section('content')
    @include('auth.form-styles')
    <div class="account">
        {{-- In the console's language; the app, the address and the hosts keep their own direction (bdi). --}}
        <h1>{{ __('Allow :app to read your :brand recordings?', ['app' => $name, 'brand' => \App\Support\Brand::name()]) }}</h1>
        <div class="card">
            <p style="margin: 0;">{!! __($workspace ? ':app will read as :email in :workspace:' : ':app will read as :email:', ['app' => '<strong>'.e($name).'</strong>', 'email' => '<strong><bdi>'.e($email).'</bdi></strong>', 'workspace' => '<strong>'.e((string) $workspace).'</strong>']) !!}</p>
            <ul style="margin: 0; padding-left: 20px;">
                @foreach ($scopes as $scope)
                    <li>{{ __($scope) }}</li>
                @endforeach
                <li>{{ __('Nothing of other people, unless they sent it to you.') }}</li>
            </ul>
            @if ($hosts !== [])
                <p class="hint">{!! __('After you choose, the browser goes back to :hosts.', ['hosts' => '<strong>'.implode(', ', array_map(fn (string $host): string => '<bdi>'.e($host).'</bdi>', $hosts)).'</strong>']) !!}</p>
            @endif
            <p class="hint">{{ __('Allow only if you are adding :brand in Claude or ChatGPT yourself, just now. You can disconnect it at any time in Settings › Devices › Ask an AI assistant.', ['brand' => \App\Support\Brand::name()]) }}</p>
            <div class="actions">
                <form method="post" action="{{ route('passport.authorizations.approve') }}">
                    @csrf
                    <input type="hidden" name="auth_token" value="{{ $authToken }}">
                    <button type="submit" class="button">{{ __('Allow') }}</button>
                </form>
                <form method="post" action="{{ route('passport.authorizations.deny') }}">
                    @csrf
                    @method('DELETE')
                    <input type="hidden" name="auth_token" value="{{ $authToken }}">
                    <button type="submit" class="button secondary">{{ __('Cancel') }}</button>
                </form>
            </div>
        </div>
        <form method="post" action="{{ route('filament.app.auth.logout') }}" style="margin-top: 12px;">
            @csrf
            <button type="submit" style="background: none; border: 0; padding: 0; color: var(--accent); font: inherit; cursor: pointer; text-decoration: underline;">{{ __('Not you? Use another account') }}</button>
        </form>
    </div>
@endsection
