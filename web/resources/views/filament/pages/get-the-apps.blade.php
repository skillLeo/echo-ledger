{{-- "Get the apps" after the web sign-up (since v1.6): the newest builds, then the console. --}}
<div style="display:grid;gap:1rem">
    <x-filament::section>
        <x-slot name="heading">{{ __('Download') }}</x-slot>
        @if ($releases === [])
            <p>{!! __('The apps are on the :link as soon as they are published.', ['link' => '<a class="underline" href="'.e(route('downloads')).'">'.e(__('downloads page')).'</a>']) !!}</p>
        @else
            @php
                // As on the downloads page: the Mac with an Apple chip has the row, and the Intel build is a small line under
                // it, so nobody takes it by mistake (on an Apple chip it runs through Rosetta, which macOS 28 drops).
                $intel = isset($releases[\App\Models\AppRelease::MAC_ARM]) ? ($releases[\App\Models\AppRelease::MAC_INTEL] ?? null) : null;
                // Also as there: with the Store listing set, Windows opens the Store and the installer is a small line
                // (owner decision 3); while it's on, the Android row says older phone builds must be uninstalled first.
                $store = config('downloads.windows_store_url');
                $reinstall = (bool) config('downloads.android_reinstall_note');
            @endphp
            <ul style="display:grid;gap:.75rem">
                @foreach ($intel ? \Illuminate\Support\Arr::except($releases, \App\Models\AppRelease::MAC_INTEL) : $releases as $platform => $release)
                    <li style="display:flex;justify-content:space-between;align-items:center;gap:1rem;flex-wrap:wrap">
                        <span><strong>{{ __($labels[$platform] ?? $platform) }}</strong> · {{ __('version :version', ['version' => $release->version]) }}</span>
                        @if ($store !== null && $platform === \App\Models\AppRelease::WINDOWS)
                            <x-filament::button tag="a" size="sm" color="gray" icon="heroicon-o-arrow-top-right-on-square" :href="$store" rel="noopener">{{ __('Get it from Microsoft Store') }}</x-filament::button>
                        @else
                            <x-filament::button tag="a" size="sm" color="gray" icon="heroicon-o-arrow-down-tray" :href="route('downloads.file', ['name' => $release->file_name])" :aria-label="__('Download for :platform', ['platform' => __($labels[$platform] ?? $platform)])">{{ __('Download') }}</x-filament::button>
                        @endif
                    </li>
                    @if ($store !== null && $platform === \App\Models\AppRelease::WINDOWS)
                        <li style="margin-top:-.25rem;font-size:.875rem;color:var(--text-muted)" data-windows-installer><a class="underline" href="{{ route('downloads.file', ['name' => $release->file_name]) }}">{{ __('Download the installer') }}</a> · {{ __('Windows may warn about the installer; the Store version updates itself.') }}</li>
                    @endif
                    @if ($reinstall && $platform === \App\Models\AppRelease::ANDROID)
                        <li style="margin-top:-.25rem;font-size:.875rem;color:var(--text-muted)" data-android-reinstall>{{ __('Installed :app on Android before 24 December? Let its recordings finish uploading, then uninstall it and install this one. Uploaded recordings stay safe on the server.', ['app' => \App\Support\Brand::name()]) }}</li>
                    @endif
                    @if ($intel && $platform === \App\Models\AppRelease::MAC_ARM)
                        <li style="margin-top:-.25rem;font-size:.875rem;color:var(--text-muted)" data-intel-build>{{ __('Older Intel Mac?') }} <a class="underline" href="{{ route('downloads.file', ['name' => $intel->file_name]) }}">{{ __('Download the Intel version') }}</a> · {{ __('version :version', ['version' => $intel->version]) }}</li>
                    @endif
                @endforeach
            </ul>
            <p style="margin-top:.75rem;font-size:.875rem;color:var(--text-muted)">{!! __('Every build, with its size and fingerprint: :link.', ['link' => '<a class="underline" href="'.e(route('downloads')).'">'.e(__('downloads page')).'</a>']) !!}</p>
        @endif
    </x-filament::section>
    <x-filament::section>
        <x-slot name="heading">{{ __('Then') }}</x-slot>
        <ol style="display:grid;gap:.5rem;list-style:decimal;padding-inline-start:1.25rem">
            <li>{{ __('Open the app and enter your email.') }}</li>
            <li>{{ __('Type the code we email you. That is it: no password needed.') }}</li>
            {{-- Only where the plan transcribes with the person's own key and none is saved yet (BW-03). --}}
            @if (($settings = \App\Filament\Support\SettingsContext::current()) !== null && $settings->flag('free_or_key') && ! $settings->flag('key'))
                <li><a class="underline" href="{{ \App\Filament\Auth\EditProfile::settingsUrl('transcription-key') }}">{{ __('This plan transcribes with your own Groq key. Add it in Settings › Transcription key.') }}</a></li>
            @endif
        </ol>
        <div style="margin-top:1rem">
            <x-filament::button tag="a" :href="\App\Filament\Pages\Dashboard::getUrl()">{{ __('Continue to :brand', ['brand' => \App\Support\Brand::name()]) }}</x-filament::button>
        </div>
    </x-filament::section>
</div>
