{{-- Downloads (classic site): the steps to start, each system's latest build, installing, and what works where. English or Urdu. --}}
@extends('site.layout')

@section('title', __('Downloads').' · '.\App\Support\Brand::name())
@section('description', __('Get :name for Android, Windows and Mac.', ['name' => \App\Support\Brand::name()]))
@section('languages', 'en ur')

@php
    $size = fn (int $bytes): string => \App\Support\Formats::size($bytes);
@endphp

@section('content')
    <h1>{{ __('Get the apps') }}</h1>
    {{-- How to check a file only once there is one to check; before the first build, what the page is for. --}}
    <p class="muted" style="max-width: 640px;" data-downloads-lead>
        @if ($latest->isEmpty())
            {{ __('Get :name for Android, Windows and Mac.', ['name' => \App\Support\Brand::name()]) }}
        @else
            {{ __('Download a build, then check it: the SHA-256 of the file you got must match the one below.') }}
            <span dir="ltr">(Windows: <code>certutil -hashfile &lt;file&gt; SHA256</code>; Mac: <code>shasum -a 256 &lt;file&gt;</code>)</span>
        @endif
    </p>

    {{-- Since v1.5 (Phase 1C): how to get started, in three steps. --}}
    <section class="card" style="margin-bottom: 24px;" aria-labelledby="get-started">
        <h2 id="get-started">{{ __('How to get started') }}</h2>
        <ol style="margin: 0; padding-inline-start: 20px;">
            @foreach (\App\Support\DownloadsPage::steps() as $step)
                <li @if (! $loop->last) style="margin-bottom: 8px;" @endif>{!! $step !!}</li>
            @endforeach
        </ol>
    </section>

    @if ($latest->isEmpty())
        <div class="card"><p class="muted" style="margin: 0;">{{ __('No builds are published yet.') }}</p></div>
    @else
        @php
            // The Apple chip build has the card; the Intel build is a small line under it, so nobody takes it by mistake.
            // Without an Apple chip build, the Intel build keeps a card of its own.
            $intel = $latest->has(\App\Models\AppRelease::MAC_ARM) ? $latest->get(\App\Models\AppRelease::MAC_INTEL) : null;
            // Owner decision 3: with the Store listing's address set, Windows opens the Store; the installer is a quiet
            // second way with its SHA-256. Unset, the installer keeps the button.
            $store = config('downloads.windows_store_url');
            $viaStore = fn (string $platform): bool => $store !== null && $platform === \App\Models\AppRelease::WINDOWS;
            // Phone builds before 24 December can't be installed over (another signing key): a line by the Android build.
            $reinstall = (bool) config('downloads.android_reinstall_note');
        @endphp
        <div class="grid">
            @foreach ($intel ? $latest->except(\App\Models\AppRelease::MAC_INTEL) : $latest as $platform => $release)
                <section class="card" aria-label="{{ \App\Support\DownloadsPage::platform(\App\Models\AppRelease::LABELS[$platform]) }}">
                    <h2>{{ \App\Support\DownloadsPage::platform(\App\Models\AppRelease::LABELS[$platform]) }}</h2>
                    <p style="margin: 0 0 4px;"><bdi>{{ __('Version :version', ['version' => $release->version]) }}</bdi>@unless ($viaStore($platform)) · <bdi>{{ $size($release->bytes) }}</bdi>@endunless</p>
                    <p class="muted" style="margin: 0 0 12px; font-size: 14px;">{{ $release->published_at->locale(app()->getLocale())->translatedFormat('j M Y') }}</p>
                    @if ($release->notes)
                        <p style="margin: 0 0 12px; font-size: 15px;">{{ $release->notes }}</p>
                    @endif
                    @if ($viaStore($platform))
                        <p><a class="button" href="{{ $store }}" rel="noopener">{{ __('Get it from Microsoft Store') }}</a></p>
                        <div data-windows-installer style="margin-top: 16px; padding-top: 12px; border-top: 1px solid var(--line);">
                            <p class="muted" style="margin: 0 0 4px; font-size: 14px;"><a href="{{ route('downloads.file', ['name' => $release->file_name]) }}" download>{{ __('Download the installer') }}</a> · <bdi>{{ $size($release->bytes) }}</bdi> · SHA-256</p>
                            <p class="mono" style="margin: 0;">{{ $release->sha256 }}</p>
                            <p class="muted" style="margin: 8px 0 0; font-size: 14px;">{{ __('Windows may warn about the installer; the Store version updates itself.') }}</p>
                        </div>
                    @else
                        <p><a class="button" href="{{ route('downloads.file', ['name' => $release->file_name]) }}" download aria-label="{{ __('Download for :platform', ['platform' => \App\Support\DownloadsPage::platform(\App\Models\AppRelease::LABELS[$platform])]) }}">{{ __('Download') }}</a></p>
                        <p class="muted" style="margin: 0; font-size: 13px;">SHA-256</p>
                        <p class="mono" style="margin: 0;">{{ $release->sha256 }}</p>
                    @endif
                    @if ($reinstall && $platform === \App\Models\AppRelease::ANDROID)
                        <p class="muted" data-android-reinstall style="margin: 16px 0 0; padding-top: 12px; border-top: 1px solid var(--line); font-size: 14px;">{{ __('Installed :app on Android before 24 December? Let its recordings finish uploading, then uninstall it and install this one. Uploaded recordings stay safe on the server.', ['app' => \App\Support\Brand::name()]) }}</p>
                    @endif
                    @if ($intel && $platform === \App\Models\AppRelease::MAC_ARM)
                        <div data-intel-build style="margin-top: 16px; padding-top: 12px; border-top: 1px solid var(--line);">
                            <p class="muted" style="margin: 0 0 4px; font-size: 14px;">{{ __('Older Intel Mac?') }} <a href="{{ route('downloads.file', ['name' => $intel->file_name]) }}" download>{{ __('Download the Intel version') }}</a></p>
                            <p class="muted" style="margin: 0; font-size: 13px;"><bdi>{{ __('Version :version', ['version' => $intel->version]) }}</bdi> · <bdi>{{ $size($intel->bytes) }}</bdi> · SHA-256</p>
                            <p class="mono" style="margin: 0;">{{ $intel->sha256 }}</p>
                        </div>
                    @endif
                </section>
            @endforeach
        </div>

        <section class="card" style="margin-top: 24px;">
            <h2>{{ __('Installing') }}</h2>
            <ul class="muted" style="margin: 0; padding-inline-start: 20px;">
                @foreach (\App\Support\DownloadsPage::installing() as $line)
                    <li>{!! $line !!}</li>
                @endforeach
            </ul>
        </section>
    @endif

    <section class="card" style="margin-top: 24px;" aria-label="{{ __('What works where') }}">
        <h2>{{ __('What works where') }}</h2>
        <ul class="muted" style="margin: 0; padding-inline-start: 20px;">
            @foreach (\App\Support\DownloadsPage::works() as $line)
                <li>{!! $line !!}</li>
            @endforeach
        </ul>
        <p class="muted" style="margin: 12px 0 0; font-size: 14px;">{{ __('Tested so far on phones: Samsung Galaxy S25 Ultra. In the app, Help & diagnostics → Device check says what your phone can do.') }}</p>
    </section>

    @if ($older->isNotEmpty())
        <section style="margin-top: 24px;">
            <details class="card">
                <summary>{{ __('Older versions') }}</summary>
                <ul style="margin: 12px 0 0; padding-inline-start: 20px;">
                    @foreach ($older as $release)
                        <li style="margin-bottom: 8px;">
                            {{ \App\Support\DownloadsPage::platform(\App\Models\AppRelease::LABELS[$release->platform]) }} <bdi>{{ $release->version }}</bdi>
                            · <a href="{{ route('downloads.file', ['name' => $release->file_name]) }}" download>{{ $release->file_name }}</a>
                            · {{ $size($release->bytes) }}
                            <br><span class="mono muted">{{ $release->sha256 }}</span>
                        </li>
                    @endforeach
                </ul>
            </details>
        </section>
    @endif
@endsection
