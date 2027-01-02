{{-- Get started on a person's first day above the new Library (App\Filament\Resources\CaptureSessions\Widgets\FirstDayWidget): what EchoLedger is for, the steps, and the sample recording. --}}
<x-filament-widgets::widget>
    @if ($steps !== null)
        @php
            $sampleDone = collect($steps)->firstWhere('id', 'sample')['done'] ?? false;
            $sampleHeading = __('Sample recording');
            $sampleLine = __("A made-up call, to show what you get after each call. It isn't in your library.");
        @endphp
        {{-- While a file is on its way under it (elImporting says so, el-way) the card is one line, and its Upload counts as done. --}}
        <section class="el-card el-first-day" aria-labelledby="first-day-title" data-first-day
            x-data="{ way: @js($way), begun: @js($way), open: false, counts: @js($counts), get folded() { return this.way && ! this.open } }"
            x-on:el-way.window="way = $event.detail.rows > 0; begun = $event.detail.begun" x-bind:class="{ 'is-folded': folded }"
            x-on:modal-closed="if ($event.detail.id === 'el-sample-recording' && ! {{ $sampleDone ? 'true' : 'false' }}) $wire.sampleSeen()">
            <div class="el-first-day-head">
                <h2 id="first-day-title" class="el-card-title">{{ __('Get started') }}</h2>
                <span class="el-caption el-first-day-count" x-bind:hidden="! folded" x-text="begun ? counts.begun : counts.now" @if (! $way) hidden @endif data-first-day-count>{{ $counts['begun'] }}</span>
                <button type="button" class="el-text-btn" x-bind:hidden="! way" x-on:click="open = ! open" x-bind:aria-expanded="folded ? 'false' : 'true'" aria-controls="first-day-more"
                    x-text="folded ? @js(__('Show all')) : @js(__('Show less'))" @if (! $way) hidden @endif data-first-day-open>{{ __('Show all') }}</button>
                <button type="button" class="el-icon-btn" wire:click="hide" aria-label="{{ __('Hide Get started') }}" title="{{ __('Hide Get started') }}">
                    @svg('heroicon-o-x-mark', ['aria-hidden' => 'true'])
                </button>
            </div>

            <div id="first-day-more" class="el-first-day-more" x-bind:hidden="folded" @if ($way) hidden @endif>
            @if ($ask)
                <div class="el-first-day-ask">
                    <div role="group" aria-labelledby="first-day-question" class="el-first-day-question">
                        <p id="first-day-question" class="el-first-day-question-text" dir="auto">{{ __('What will you use :brand for?', ['brand' => \App\Support\Brand::name()]) }}</p>
                        <div class="el-first-day-choices">
                            @foreach ($uses as $use)
                                <button type="button" class="el-first-day-choice" wire:click="answer('{{ $use['id'] }}')" wire:loading.attr="disabled" data-use="{{ $use['id'] }}">
                                    <span class="el-first-day-choice-icon">@svg($use['icon'], ['aria-hidden' => 'true'])</span>
                                    <span class="el-first-day-choice-title" dir="auto">{{ $use['title'] }}</span>
                                    <span class="el-caption" dir="auto">{{ $use['line'] }}</span>
                                </button>
                            @endforeach
                        </div>
                    </div>
                    <button type="button" class="el-text-btn el-first-day-skip" wire:click="notNow">{{ __('Not now') }}</button>
                </div>
            @endif

            <ol class="el-first-day-steps" aria-label="{{ __('Get started') }}">
                @foreach ($steps as $i => $step)
                    @php($mayBegin = $step['id'] === 'first' && ! $step['done'])
                    <li @class(['el-first-day-step', 'is-done' => $step['done']]) data-step="{{ $step['id'] }}" @if ($mayBegin) x-bind:class="{ 'is-done': begun }" @endif>
                        <span class="el-first-day-number" aria-hidden="true">
                            @if ($step['done'])
                                @svg('heroicon-m-check', ['aria-hidden' => 'true'])
                            @elseif ($mayBegin)
                                <span x-bind:hidden="! begun" hidden>@svg('heroicon-m-check', ['aria-hidden' => 'true'])</span><span x-bind:hidden="begun">{{ $i + 1 }}</span>
                            @else
                                {{ $i + 1 }}
                            @endif
                        </span>
                        <span class="el-first-day-step-main">
                            <span class="el-first-day-step-title" dir="auto">{{ $step['title'] }}</span>
                            <span class="el-caption" @if ($mayBegin) x-text="begun ? @js(__('Done')) : @js(__('To do'))" @endif>{{ $step['done'] ? __('Done') : __('To do') }}</span>
                        </span>
                        @if ($step['id'] === 'sample')
                            {{-- The sample can be opened again while the card shows. --}}
                            <button type="button" @class(['el-pill', 'el-pill-sm', 'el-pill-primary' => ! $step['done']]) x-on:click="$dispatch('open-modal', { id: 'el-sample-recording' })">{{ $step['action'] }}</button>
                        @elseif (! $step['done'])
                            @if ($step['url'] !== null)
                                <a class="el-pill el-pill-sm el-pill-primary" href="{{ $step['url'] }}">{{ $step['action'] }}</a>
                            @else
                                <button type="button" class="el-pill el-pill-sm el-pill-primary" x-bind:hidden="begun" x-on:click="$dispatch('el-upload-pick')">{{ $step['action'] }}</button>
                            @endif
                        @endif
                    </li>
                @endforeach
            </ol>
            </div>

            {{-- A made-up call, the apps' own (SampleRecording): never in the library, search or the server. --}}
            <x-filament::modal id="el-sample-recording" width="lg" :heading="$sampleHeading" :description="$sampleLine">
                <div class="el-sample" data-sample-recording>
                    <p class="el-sample-meta el-caption">
                        @svg('heroicon-o-phone', ['aria-hidden' => 'true'])
                        <span dir="auto">{{ __('WhatsApp call with Bilal · 1 min') }}</span>
                    </p>
                    <section class="el-sample-part" aria-labelledby="el-sample-summary">
                        <h3 id="el-sample-summary" class="el-sample-heading">{{ __('Summary') }}</h3>
                        <p class="el-sample-text" dir="auto">{{ __("Ayesha and Bilal agreed that the shop's new website goes live on 15 January. Bilal sends the product photos by Friday; Ayesha shares the price list on Monday.") }}</p>
                    </section>
                    <section class="el-sample-part" aria-labelledby="el-sample-actions">
                        <h3 id="el-sample-actions" class="el-sample-heading">{{ __('Action items') }}</h3>
                        <ul class="el-sample-actions">
                            @foreach (['Bilal: send the product photos by Friday', 'Ayesha: share the price list on Monday', 'Both: check the website together on 14 January'] as $item)
                                <li>@svg('heroicon-m-check', ['aria-hidden' => 'true'])<span dir="auto">{{ __($item) }}</span></li>
                            @endforeach
                        </ul>
                    </section>
                    <section class="el-sample-part" aria-labelledby="el-sample-transcript">
                        <h3 id="el-sample-transcript" class="el-sample-heading">{{ __('Transcript') }}</h3>
                        <ol class="el-sample-lines">
                            @foreach ([
                                ['me', '0:00', 'Bilal, thanks for calling. Shall we fix the date for the website?'],
                                ['bilal', '0:06', 'Yes. Can it go live on 15 January?'],
                                ['me', '0:11', 'That works if I have the product photos by Friday.'],
                                ['bilal', '0:17', "I'll send them by Friday, no problem."],
                                ['me', '0:22', "Great. I'll share the price list on Monday, and we check it together on the 14th."],
                            ] as [$who, $at, $text])
                                <li class="el-sample-line">
                                    <span class="el-sample-line-head">
                                        <span class="el-sample-who">{{ $who === 'me' ? __('Me') : __('Bilal') }}</span>
                                        <span class="el-sample-at el-caption" dir="ltr">{{ $at }}</span>
                                    </span>
                                    <span class="el-sample-text" dir="auto">{{ __($text) }}</span>
                                </li>
                            @endforeach
                        </ol>
                    </section>
                </div>
            </x-filament::modal>
        </section>

        <style>
            /* Its own row under the trial line, not a chip beside it (the Library's header lines sit side by side). */
            .fi-sc:has(> .fi-sc-liberated > .fi-wi-widget > .el-first-day) > .fi-sc-liberated > .fi-wi-widget:has(> .el-first-day),
            .fi-sc:has(> .fi-wi-widget > .el-first-day) > .fi-wi-widget:has(> .el-first-day) { flex: 1 1 100%; width: 100%; }
            .el-first-day, .el-first-day-more { display: flex; flex-direction: column; gap: var(--space-3); }
            .el-first-day [hidden] { display: none !important; }
            .el-first-day-head { display: flex; align-items: center; gap: var(--space-3); }
            .el-first-day-head > .el-icon-btn { margin-inline-start: auto; }
            .el-first-day-head > .el-caption { margin: 0; }
            .el-first-day.is-folded { padding-block: var(--space-2); }
            .el-first-day-number > span { display: inline-flex; }
            .el-first-day-head .el-card-title { margin: 0; }
            .el-first-day-ask { display: flex; flex-direction: column; align-items: flex-start; gap: var(--space-2); }
            .el-first-day-question { display: flex; flex-direction: column; gap: var(--space-2); width: 100%; }
            .el-first-day-question-text { margin: 0; font-size: 16px; line-height: 24px; }
            .el-first-day-choices { display: grid; grid-template-columns: repeat(auto-fit, minmax(12rem, 1fr)); gap: var(--space-2); }
            .el-first-day-choice { display: grid; grid-template-columns: auto 1fr; grid-template-rows: auto auto; column-gap: var(--space-3); row-gap: 2px; align-items: center; align-content: center;
                padding: var(--space-3); border: 1px solid var(--border); border-radius: var(--radius-md); background-color: transparent; text-align: start; cursor: pointer;
                transition: border-color var(--motion-fast, .15s), background-color var(--motion-fast, .15s); }
            .el-first-day-choice:hover { border-color: var(--accent); background-color: var(--accent-soft); }
            .el-first-day-choice:focus-visible { outline: 2px solid var(--accent); outline-offset: 2px; }
            .el-first-day-choice-icon { grid-row: span 2; display: inline-flex; color: var(--accent-text); }
            .el-first-day-choice-icon > svg { width: 22px; height: 22px; }
            .el-first-day-choice-title { font-size: 14px; font-weight: 600; }
            .el-first-day-choice .el-caption { margin: 0; }
            .el-first-day-steps { display: flex; flex-direction: column; margin: 0; padding: 0; list-style: none; }
            .el-first-day-step { display: flex; align-items: center; gap: var(--space-3); padding: var(--space-2) 0; border-top: 1px solid var(--border); }
            .el-first-day-step:first-child { border-top: 0; }
            .el-first-day-number { display: inline-flex; flex: none; align-items: center; justify-content: center; width: 24px; height: 24px; border-radius: var(--radius-full);
                border: 1px solid var(--border); font-size: 12px; font-weight: 600; color: var(--text-muted); }
            .el-first-day-step.is-done .el-first-day-number { border-color: transparent; background-color: var(--accent-soft); color: var(--accent-text); }
            .el-first-day-number > svg { width: 14px; height: 14px; }
            .el-first-day-step-main { display: flex; flex: 1; flex-direction: column; min-width: 0; }
            .el-first-day-step-title { font-size: 14px; font-weight: 500; }
            .el-first-day-step.is-done .el-first-day-step-title { color: var(--text-muted); }
            .el-first-day-step-main .el-caption { margin: 0; }
            .el-sample { display: flex; flex-direction: column; gap: var(--space-4); }
            .el-sample-meta { display: flex; align-items: center; gap: var(--space-2); margin: 0; }
            .el-sample-meta > svg { width: 16px; height: 16px; }
            .el-sample-part { display: flex; flex-direction: column; gap: var(--space-2); }
            .el-sample-heading { margin: 0; font-size: 14px; font-weight: 600; }
            .el-sample-text { margin: 0; font-size: 14px; line-height: 20px; }
            .el-sample-actions { display: flex; flex-direction: column; gap: 4px; margin: 0; padding: 0; list-style: none; }
            .el-sample-actions > li { display: flex; align-items: flex-start; gap: var(--space-2); font-size: 14px; line-height: 20px; }
            .el-sample-actions > li > svg { flex: none; width: 16px; height: 16px; margin-top: 3px; color: var(--accent-text); }
            .el-sample-lines { display: flex; flex-direction: column; gap: var(--space-2); margin: 0; padding: 0; list-style: none; }
            .el-sample-line { display: flex; flex-direction: column; gap: 2px; }
            .el-sample-line-head { display: flex; align-items: baseline; gap: var(--space-2); }
            .el-sample-who { font-size: 13px; font-weight: 600; }
            .el-sample-at { margin: 0; }
        </style>
    @endif
</x-filament-widgets::widget>
