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
        {{-- How to check a file only once there is one to check; before the first build, what the page is for. --}}
        <p class="s-lead" data-downloads-lead>
            @if ($latest->isEmpty())
                {{ __('Get :name for Android, Windows and Mac.', ['name' => \App\Support\Brand::name()]) }}
            @else
                {{ __('Download a build, then check it: the SHA-256 of the file you got must match the one below.') }}
                <span dir="ltr">(Windows: <code class="s-code">certutil -hashfile &lt;file&gt; SHA256</code>; Mac: <code class="s-code">shasum -a 256 &lt;file&gt;</code>)</span>
            @endif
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
            @php
                // A Mac with an Apple chip is the Mac people have now: its build has the card, and the Intel build is a
                // small line under it, so nobody takes it by mistake (on an Apple chip it runs through Rosetta, which
                // macOS 28 drops). Without an Apple chip build, the Intel build keeps a card of its own.
                $intel = $latest->has(\App\Models\AppRelease::MAC_ARM) ? $latest->get(\App\Models\AppRelease::MAC_INTEL) : null;
                // Owner decision 3: with the Store listing's address set, Windows opens the Store (it updates itself, and
                // Windows trusts it); the installer is a quiet second way with its SHA-256. Unset, the installer keeps the button.
                $store = config('downloads.windows_store_url');
                $viaStore = fn (string $platform): bool => $store !== null && $platform === \App\Models\AppRelease::WINDOWS;
                // Phone builds before 24 December can't be installed over (another signing key): a line by the Android build.
                $reinstall = (bool) config('downloads.android_reinstall_note');
            @endphp
            <ul class="s-builds">
                @foreach ($intel ? $latest->except(\App\Models\AppRelease::MAC_INTEL) : $latest as $platform => $release)
                    <li class="s-build">
                        <div class="s-build-main">
                            <h3 class="s-build-name">{{ \App\Support\DownloadsPage::platform(\App\Models\AppRelease::LABELS[$platform]) }}</h3>
                            <p class="s-meta"><bdi>{{ __('Version :version', ['version' => $release->version]) }}</bdi> · @unless ($viaStore($platform))<bdi>{{ $size($release->bytes) }}</bdi> · @endunless<bdi>{{ $release->published_at->locale(app()->getLocale())->translatedFormat('j M Y') }}</bdi></p>
                            @if ($release->notes)
                                <p class="s-text">{{ $release->notes }}</p>
                            @endif
                            @unless ($viaStore($platform))
                                <p class="s-meta">SHA-256 <span class="s-code s-hash">{{ $release->sha256 }}</span></p>
                            @endunless
                        </div>
                        @if ($viaStore($platform))
                            <a class="s-btn s-btn-primary" href="{{ $store }}" rel="noopener">{{ __('Get it from Microsoft Store') }}</a>
                            <div class="s-build-alt" data-windows-installer>
                                <p class="s-meta"><a href="{{ route('downloads.file', ['name' => $release->file_name]) }}" download>{{ __('Download the installer') }}</a> · <bdi>{{ $size($release->bytes) }}</bdi></p>
                                <p class="s-meta">SHA-256 <span class="s-code s-hash">{{ $release->sha256 }}</span></p>
                                <p class="s-meta">{{ __('Windows may warn about the installer; the Store version updates itself.') }}</p>
                            </div>
                        @else
                            <a class="s-btn s-btn-primary" href="{{ route('downloads.file', ['name' => $release->file_name]) }}" download aria-label="{{ __('Download for :platform', ['platform' => \App\Support\DownloadsPage::platform(\App\Models\AppRelease::LABELS[$platform])]) }}">{{ __('Download') }}</a>
                        @endif
                        @if ($reinstall && $platform === \App\Models\AppRelease::ANDROID)
                            <p class="s-build-alt s-meta" data-android-reinstall>{{ __('Installed :app on Android before 24 December? Let its recordings finish uploading, then uninstall it and install this one. Uploaded recordings stay safe on the server.', ['app' => \App\Support\Brand::name()]) }}</p>
                        @endif
                        @if ($intel && $platform === \App\Models\AppRelease::MAC_ARM)
                            <div class="s-build-alt" data-intel-build>
                                <p class="s-meta">{{ __('Older Intel Mac?') }} <a href="{{ route('downloads.file', ['name' => $intel->file_name]) }}" download>{{ __('Download the Intel version') }}</a></p>
                                <p class="s-meta"><bdi>{{ __('Version :version', ['version' => $intel->version]) }}</bdi> · <bdi>{{ $size($intel->bytes) }}</bdi> · SHA-256 <span class="s-code s-hash">{{ $intel->sha256 }}</span></p>
                            </div>
                        @endif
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
