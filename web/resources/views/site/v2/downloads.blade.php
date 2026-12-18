{{-- The v2.0 Download page: today's words and builds in the new design, English or Urdu; each build is a row with its file and SHA-256. --}}
@extends('site.v2.layout')

@section('title', __('Downloads').' · '.\App\Support\Brand::name())
@section('description', __('Get :name for Android, Windows and Mac.', ['name' => \App\Support\Brand::name()]))
@section('languages', 'en ur')

@php
    $size = fn (int $bytes): string => \App\Support\Formats::size($bytes);
@endphp

@section('content')
    <section class="s-page-head">
        <h1 class="s-display">{{ __('Get the apps') }}</h1>
        <p class="s-lead">
            {{ __('Download a build, then check it: the SHA-256 of the file you got must match the one below.') }}
            <span dir="ltr">(Windows: <code class="s-code">certutil -hashfile &lt;file&gt; SHA256</code>; Mac: <code class="s-code">shasum -a 256 &lt;file&gt;</code>)</span>
        </p>
    </section>

    <section class="s-section" aria-labelledby="get-started">
        <h2 id="get-started" class="s-title">{{ __('How to get started') }}</h2>
        <ol class="s-steps">
            @foreach (\App\Support\DownloadsPage::steps() as $step)
                <li>{!! $step !!}</li>
            @endforeach
        </ol>
    </section>

    <section class="s-section" aria-labelledby="builds">
        <h2 id="builds" class="s-title">{{ __('Builds') }}</h2>
        @if ($latest->isEmpty())
            <p class="s-text">{{ __('No builds are published yet.') }}</p>
        @else
            <ul class="s-builds">
                @foreach ($latest as $platform => $release)
                    <li class="s-build">
                        <div class="s-build-main">
                            <h3 class="s-build-name">{{ \App\Support\DownloadsPage::platform(\App\Models\AppRelease::LABELS[$platform]) }}</h3>
                            <p class="s-meta"><bdi>{{ __('Version :version', ['version' => $release->version]) }}</bdi> · <bdi>{{ $size($release->bytes) }}</bdi> · <bdi>{{ $release->published_at->locale(app()->getLocale())->translatedFormat('j M Y') }}</bdi></p>
                            @if ($release->notes)
                                <p class="s-text">{{ $release->notes }}</p>
                            @endif
                            <p class="s-meta">SHA-256 <span class="s-code s-hash">{{ $release->sha256 }}</span></p>
                        </div>
                        <a class="s-btn s-btn-primary" href="{{ route('downloads.file', ['name' => $release->file_name]) }}" download>{{ __('Download') }}</a>
                    </li>
                @endforeach
            </ul>
        @endif
    </section>

    @if ($latest->isNotEmpty())
        <section class="s-section" aria-labelledby="installing">
            <h2 id="installing" class="s-title">{{ __('Installing') }}</h2>
            <ul class="s-bullets">
                @foreach (\App\Support\DownloadsPage::installing() as $line)
                    <li>{!! $line !!}</li>
                @endforeach
            </ul>
        </section>
    @endif

    <section class="s-section" aria-labelledby="where">
        <h2 id="where" class="s-title">{{ __('What works where') }}</h2>
        <ul class="s-bullets">
            @foreach (\App\Support\DownloadsPage::works() as $line)
                <li>{!! $line !!}</li>
            @endforeach
        </ul>
        <p class="s-note">{{ __('Tested so far on phones: Samsung Galaxy S25 Ultra. In the app, Help & diagnostics → Device check says what your phone can do.') }}</p>
    </section>

    @if ($older->isNotEmpty())
        <section class="s-section">
            <details class="s-details">
                <summary>{{ __('Older versions') }}</summary>
                <ul class="s-bullets">
                    @foreach ($older as $release)
                        <li>
                            {{ \App\Support\DownloadsPage::platform(\App\Models\AppRelease::LABELS[$release->platform]) }} <bdi>{{ $release->version }}</bdi>
                            · <a class="s-link" href="{{ route('downloads.file', ['name' => $release->file_name]) }}" download>{{ $release->file_name }}</a>
                            · {{ $size($release->bytes) }}
                            <br><span class="s-code s-hash">{{ $release->sha256 }}</span>
                        </li>
                    @endforeach
                </ul>
            </details>
        </section>
    @endif
@endsection
