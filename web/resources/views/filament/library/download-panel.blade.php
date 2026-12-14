{{--
    Download on the recording page: the audio, and the transcript in each format for the chosen Show as view. Plain
    links, so the browser downloads them (and PDF opens the print page in a new tab) without a round trip.
--}}
<div class="el-download" x-data="{ view: @js($default) }">
    @if ($audio !== null)
        <section class="el-download-part">
            <h3 class="el-download-heading">{{ __('Audio') }}</h3>
            <div class="el-download-formats">
                <x-filament::button tag="a" :href="$audio['url']" color="gray" size="sm" icon="heroicon-o-musical-note">
                    {{ $audio['label'] }}
                </x-filament::button>
            </div>
        </section>
    @endif

    @if ($links !== [])
        <section class="el-download-part">
            <h3 class="el-download-heading">{{ __('Transcript') }}</h3>
            @if (count($views) > 1)
                <fieldset class="el-download-views">
                    <legend>{{ __('Show as') }}</legend>
                    @foreach ($views as $key => $label)
                        <label class="el-download-view">
                            <input type="radio" name="el-download-view" value="{{ $key }}" x-model="view">
                            <span dir="auto">{{ $label }}</span>
                        </label>
                    @endforeach
                </fieldset>
            @endif
            @foreach ($links as $view => $formats)
                <div class="el-download-formats" data-view="{{ $view }}" x-show="view === @js($view)" @if ($view !== $default) style="display: none" @endif>
                    @foreach ($formats as $format)
                        <x-filament::button tag="a" :href="$format['url']" :target="$format['print'] ? '_blank' : null" color="gray" size="sm"
                            :rel="$format['print'] ? 'noopener' : null">
                            {{ $format['label'] }}
                        </x-filament::button>
                    @endforeach
                </div>
            @endforeach
            <p class="el-download-hint">
                @if ($unsure)
                    {{ __('Words the engine was unsure of keep their mark, as in the transcript.') }}
                @endif
                {{ __("PDF (print) opens a page to save as PDF from the browser's print dialog.") }}
            </p>
        </section>
    @endif

    @if ($pack !== [])
        {{-- Since v1.5: the transcript in the view above with each screen at its moment, for people and for AI. --}}
        <section class="el-download-part" aria-label="{{ __('Meeting pack') }}">
            <h3 class="el-download-heading">{{ __('Meeting pack') }}</h3>
            @foreach ($pack as $view => $formats)
                <div class="el-download-formats" data-pack-view="{{ $view }}" x-show="view === @js($view)" @if ($view !== $default) style="display: none" @endif>
                    @foreach ($formats as $format)
                        <x-filament::button tag="a" :href="$format['url']" :target="$format['print'] ? '_blank' : null" color="gray" size="sm"
                            :rel="$format['print'] ? 'noopener' : null" icon="heroicon-o-rectangle-stack">
                            {{ $format['label'] }}
                        </x-filament::button>
                    @endforeach
                </div>
            @endforeach
            <p class="el-download-hint">
                {{ $screens > 0 ? trans_choice('The transcript with its screen placed at their moments, labelled “[Screen 7 at 14:32]” with what each shows.|The transcript with its :count screens placed at their moments, labelled “[Screen 7 at 14:32]” with what each shows.', $screens, ['count' => $screens]) : __('The transcript with its screens placed at their moments, labelled “[Screen 7 at 14:32]” with what each shows.') }}
                {{ __('The print page opens in a new tab with a Print button; the ZIP holds transcript.md and the pictures.') }}
            </p>
        </section>
    @endif

    @if (($ai ?? []) !== [])
        {{-- Since 2.1 (AIX-01): the transcript and its screens as one package an AI tool reads exactly. --}}
        <section class="el-download-part" aria-label="{{ __('For AI, with screens') }}">
            <h3 class="el-download-heading">{{ __('For AI, with screens') }}</h3>
            <div class="el-download-formats">
                @foreach ($ai as $format)
                    {{-- A new tab: a long recording's waits there while it is made, and the recording page stays. --}}
                    <x-filament::button tag="a" :href="$format['url']" target="_blank" rel="noopener" color="gray" size="sm" icon="heroicon-o-document-arrow-down">
                        {{ $format['label'] }}
                    </x-filament::button>
                @endforeach
            </div>
            <p class="el-download-hint">
                {{ __('Each screen sits in the transcript at the moment it was taken. The ZIP is for AI tools that read files; the PDF is for AI chat apps.') }}
            </p>
        </section>
    @endif
</div>
