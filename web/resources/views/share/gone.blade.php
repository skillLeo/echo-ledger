@extends('share.layout')

@section('title', __('Link not available'))

@section('content')
    <div class="card">
        <h1>{{ __('This link is no longer available') }}</h1>
        <p class="muted">{{ __('It may have expired or been removed. Ask the person who shared it for a new link.') }}</p>
    </div>
@endsection
