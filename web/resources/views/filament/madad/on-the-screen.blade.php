{{--
    One captioned call after it ended (MA-12c, App\Filament\Pages\Madad\OnTheScreen): how many lines differ first, then each
    line as it stood on the screen beside the transcript. A difference is marked by a line under the words, a background and,
    for a screen reader, a word; never by colour alone. The direction is set from the words themselves: `dir="auto"` would take
    it from the hidden word before a difference.
--}}
@php
    use App\Filament\Resources\CaptureSessions\CaptureSessionResource;
    use App\Filament\Support\ConsoleDates;
    use App\Filament\Support\Shell;
    use App\Services\TranscriptExporter;
    $dir = fn (string $words): string => TranscriptExporter::isRtl($words) ? 'rtl' : 'ltr';
    // The words of a place carry no language: Urdu's own letters say it, or the transcript they are from.
    $langOf = fn (string $words): string => $dir($words) === 'ltr' ? 'en' : (preg_match('/[ٹڈڑںےۓہھگچپژکی]/u', $words) === 1 || str_starts_with((string) $spoken, 'ur') ? 'ur' : 'ar');
    $sides = ['screen' => __('On the screen'), 'best' => __('In the transcript')];
@endphp
<x-filament-panels::page>
    <style>
        /* Urdu in Nastaliq, Arabic in Naskh, as in the transcript of a recording. */
        @font-face { font-family: "Noto Naskh Arabic"; src: url("{{ asset('fonts/noto-naskh-arabic-arabic.woff2') }}") format("woff2"); font-weight: 400 700; font-display: swap; unicode-range: U+0600-06FF, U+0750-077F, U+0870-0891, U+0897-08E1, U+08E3-08FF, U+200C-200E, U+2010-2011, U+204F, U+2E41, U+FB50-FDFF, U+FE70-FE74, U+FE76-FEFC; }
        .el-beside { display: flex; flex-direction: column; gap: var(--space-5); max-width: 72rem; }
        .el-beside p { margin: 0; }
        .el-beside .el-b-muted { color: var(--text-muted); }
        .el-beside .el-b-sum { display: flex; flex-direction: column; gap: var(--space-2); padding: var(--space-5); border: 1px solid var(--border); border-radius: var(--radius-lg); background: var(--surface); }
        .el-beside .el-b-count { font-size: 1.5rem; line-height: 1.4; font-weight: 600; color: var(--text); font-variant-numeric: tabular-nums; }
        .el-beside .el-b-fact { font-weight: 600; color: var(--danger); }
        .el-beside ol { list-style: none; margin: 0; padding: 0; border: 1px solid var(--border); border-radius: var(--radius-lg); background: var(--surface); overflow: hidden; }
        .el-beside .el-b-row { display: grid; grid-template-columns: 7rem minmax(0, 1fr) minmax(0, 1fr); gap: var(--space-2) var(--space-5); padding: var(--space-4) var(--space-5); }
        .el-beside .el-b-row + .el-b-row { border-top: 1px solid var(--border); }
        .el-beside .el-b-who { display: flex; flex-direction: column; align-items: flex-start; font-size: .8125rem; min-width: 0; overflow-wrap: anywhere; }
        .el-beside .el-b-time { display: inline-flex; align-items: center; gap: var(--space-1); min-height: 1.75rem; color: var(--accent-text); font-weight: 500; font-variant-numeric: tabular-nums; border-radius: var(--radius-sm); }
        .el-beside .el-b-time svg { width: .875rem; height: .875rem; flex: none; }
        .el-beside .el-b-label { font-size: .75rem; color: var(--text-muted); margin-bottom: var(--space-1); }
        .el-beside .el-b-text { line-height: 1.7; overflow-wrap: anywhere; text-align: start; }
        .el-beside .el-b-small { margin-top: var(--space-1); font-size: .8125rem; color: var(--text-muted); }
        .el-beside :is(.el-b-text, .el-b-small):lang(ar) { font-family: "Noto Naskh Arabic", var(--font-sans-stack); }
        .el-beside :is(.el-b-text, .el-b-small):lang(ur) { font-family: "Noto Nastaliq Urdu", var(--font-sans-stack); line-height: 2.2; }
        .el-beside .el-b-text:lang(ar) { font-size: var(--el-text-arabic-transcript-size); }
        .el-beside .el-b-small:lang(ar) { font-size: .875rem; line-height: 1.7; }
        .el-beside mark { color: inherit; background: color-mix(in srgb, var(--warning-fill) 28%, transparent); text-decoration: underline 2px var(--warning); text-underline-offset: .25em; text-decoration-skip-ink: none; border-radius: 3px; padding: 0 .125rem; }
        .el-beside .el-b-note { grid-column: 2 / -1; display: flex; align-items: center; gap: var(--space-2); font-size: .8125rem; color: var(--text-muted); }
        .el-beside .el-b-note svg { width: 1rem; height: 1rem; flex: none; }
        .el-beside .el-b-note.el-is-fact { color: var(--danger); font-weight: 500; }
        .el-beside .el-b-check { display: flex; flex-direction: column; gap: var(--space-4); padding: var(--space-5); border: 1px solid var(--border); border-radius: var(--radius-lg); background: var(--surface); }
        .el-beside .el-b-check h2 { margin: 0; font-size: 1.125rem; line-height: 1.5; font-weight: 600; color: var(--text); }
        .el-beside .el-b-check h2:lang(ur) { margin-bottom: var(--space-3); }
        .el-beside .el-b-check ol { border: 0; border-radius: 0; display: flex; flex-direction: column; gap: var(--space-4); overflow: visible; }
        .el-beside .el-b-point { display: grid; grid-template-columns: 7rem minmax(0, 1fr); gap: var(--space-2) var(--space-5); align-items: start; padding-top: var(--space-4); border-top: 1px solid var(--border); }
        .el-beside .el-b-kind { margin-bottom: var(--space-2); font-weight: 500; color: var(--text); }
        .el-beside .el-b-choices { display: flex; flex-wrap: wrap; gap: var(--space-3); }
        .el-beside .el-b-choice { display: flex; flex-direction: column; align-items: flex-start; gap: var(--space-1); flex: 1 1 12rem; min-width: 0; min-height: 2.75rem; padding: var(--space-3) var(--space-4); border: 1px solid var(--border); border-radius: var(--radius-md); background: transparent; color: var(--text); font: inherit; text-align: start; cursor: pointer; }
        @media (hover: hover) { .el-beside .el-b-choice:hover { border-color: var(--accent); background: var(--accent-soft); } }
        .el-beside .el-b-choice.el-is-neither { flex: 0 0 auto; justify-content: center; color: var(--text-muted); }
        /* A value stands on the page's side, also when it takes two lines in the other direction. */
        .el-beside .el-b-choice b { font-size: 1.125rem; line-height: 1.6; font-weight: 600; overflow-wrap: anywhere; text-align: left; }
        [dir="rtl"] .el-beside .el-b-choice b { text-align: right; }
        .el-beside .el-b-choice b:lang(ar) { font-family: "Noto Naskh Arabic", var(--font-sans-stack); }
        .el-beside .el-b-choice b:lang(ur) { font-family: "Noto Nastaliq Urdu", var(--font-sans-stack); line-height: 2.2; }
        .el-beside .el-b-choice[disabled] { opacity: .6; cursor: default; }
        .el-beside .el-b-done { display: flex; flex-wrap: wrap; align-items: center; gap: var(--space-2) var(--space-3); min-height: 5rem; font-size: .875rem; color: var(--text-muted); }
        .el-beside .el-b-done button { min-height: 1.75rem; border: 0; background: transparent; color: var(--accent-text); font: inherit; font-weight: 500; cursor: pointer; }
        @media (max-width: 720px) {
            .el-beside .el-b-point { grid-template-columns: minmax(0, 1fr); }
            .el-beside .el-b-choices { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); }
            .el-beside .el-b-choice.el-is-neither { grid-column: 1 / -1; align-items: center; }
            .el-beside .el-b-row { grid-template-columns: minmax(0, 1fr); padding: var(--space-4); }
            .el-beside .el-b-who { flex-direction: row; align-items: center; gap: var(--space-2); }
            .el-beside .el-b-note { grid-column: 1; }
        }
    </style>
    <div class="el-beside">
        <p class="el-b-muted">
            <bdi>{{ $recording->displayTitle() }}</bdi> · <span class="whitespace-nowrap">{{ ConsoleDates::dateTime($recording->started_at->copy()->setTimezone($tz), Shell::timeFormat()) }}</span>
        </p>

        @if ($check['state'] === 'waiting')
            <div class="el-b-sum" wire:poll.10s.visible><p role="status">{{ __('The numbers and dates are being compared. They come here by themselves.') }}</p></div>
        @elseif ($check['points'] !== [] || $check['answered'] > 0)
            <section class="el-b-check" aria-labelledby="el-check-name" data-check>
                <div>
                    <h2 id="el-check-name">{{ $check['points'] === [] ? __('Everything here is checked') : __('Which one is right?') }}</h2>
                    <p class="el-b-muted" role="status">{{ $check['points'] === [] ? __('Thank you. Nothing in the transcript was changed.') : trans_choice(':count place to listen to again. Press the one that is right.|:count places to listen to again. Press the one that is right.', count($check['points']), ['count' => count($check['points'])]) }}</p>
                </div>
                @if ($places !== [])
                    <ol>
                        @foreach ($places as $id)
                            @php
                                $point = $asked[$id] ?? null;
                                $place = $point ?? $answered[$id];
                                $clock = TranscriptExporter::clock($place['at_ms']);
                            @endphp
                            <li class="el-b-point" wire:key="place-{{ $id }}" data-place="{{ $id }}">
                                <div class="el-b-who">
                                    <a class="el-b-time" href="{{ CaptureSessionResource::getUrl('view', ['record' => $recording, 't' => $place['at_ms']]) }}" aria-label="{{ __('Play from here') }}, {{ $clock }}">
                                        <x-filament::icon icon="heroicon-m-play" aria-hidden="true" /><bdi>{{ $clock }}</bdi>
                                    </a>
                                    <span class="el-b-muted" dir="auto">{{ $who($place) }}</span>
                                </div>
                                <div role="group" aria-label="{{ trim(($kinds[$place['kind']] ?? '').', '.$clock, ', ') }}">
                                    @isset($kinds[$place['kind']])
                                        <p class="el-b-kind">{{ $kinds[$place['kind']] }}</p>
                                    @endisset
                                    @if ($point === null)
                                        <p class="el-b-done" wire:key="done-{{ $id }}">
                                            <span>{{ ['screen' => __('The captions were right'), 'transcript' => __('The transcript was right'), 'neither' => __('Neither was right')][$place['right']] }}</span>
                                            <button type="button" wire:click="takeBack('{{ $id }}')" wire:loading.attr="disabled" wire:target="answer, takeBack" aria-label="{{ __('Undo') }}, {{ $clock }}">{{ __('Undo') }}</button>
                                        </p>
                                    @else
                                        <div class="el-b-choices" wire:key="choices-{{ $id }}">
                                            @foreach (['screen' => __('On the screen'), 'transcript' => __('In the transcript')] as $one => $label)
                                                <button type="button" class="el-b-choice" wire:click="answer('{{ $id }}', '{{ $one }}')" wire:loading.attr="disabled" wire:target="answer, takeBack">
                                                    <span class="el-b-label">{{ $label }}</span>
                                                    @if ($point[$one] === null)
                                                        <span class="el-b-muted">{{ __('Nothing here') }}</span>
                                                    @else
                                                        <b dir="{{ $dir($point[$one]) }}" lang="{{ $langOf($point[$one]) }}">{{ $point[$one] }}</b>
                                                    @endif
                                                </button>
                                            @endforeach
                                            <button type="button" class="el-b-choice el-is-neither" wire:click="answer('{{ $id }}', 'neither')" wire:loading.attr="disabled" wire:target="answer, takeBack">{{ __('Neither') }}</button>
                                        </div>
                                    @endif
                                </div>
                            </li>
                        @endforeach
                    </ol>
                @endif
            </section>
        @endif

        @if (! $ready)
            <div class="el-b-sum"><p>{{ __('The transcript is not ready yet. Open this page again when it is.') }}</p></div>
        @elseif ($tooLong)
            <div class="el-b-sum"><p>{{ __('This call is too long to show both beside each other.') }}</p></div>
        @else
            <div class="el-b-sum" data-beside-sum>
                <p class="el-b-count">{{ $different === 0 ? __('The captions and the transcript say the same.') : __('Different lines: :count of :total', ['count' => number_format($different), 'total' => number_format($total)]) }}</p>
                @if ($facts > 0)
                    <p class="el-b-fact">{{ __('In :count of them a number, a date, a name or a “not” is different, and the captions had shown it as sure.', ['count' => number_format($facts)]) }}</p>
                @elseif ($different > 0)
                    <p>{{ __('No number, date, name or “not” is different that the captions had shown as sure.') }}</p>
                @endif
                @if ($different > 0)
                    <p class="el-b-muted">{{ __('The transcript is made after the call from the whole recording, so it usually hears better. Play the line to be sure.') }}</p>
                @endif
            </div>

            <span class="el-seg" style="align-self:flex-start" role="group" aria-label="{{ __('Lines to show') }}">
                <button type="button" wire:click="show(false)" aria-pressed="{{ $all ? 'false' : 'true' }}">{{ __('Only different lines') }}</button>
                <button type="button" wire:click="show(true)" aria-pressed="{{ $all ? 'true' : 'false' }}">{{ __('All lines') }}</button>
            </span>

            @if ($rows !== [])
                <ol data-beside-rows>
                    @foreach ($rows as $row)
                        @php $clock = TranscriptExporter::clock($row['at']); @endphp
                        <li class="el-b-row" wire:key="row-{{ $all ? 'a' : 'd' }}-{{ $loop->index }}" @if ($row['note']) data-note="{{ $row['note'] }}" @endif>
                            <div class="el-b-who">
                                <a class="el-b-time" href="{{ CaptureSessionResource::getUrl('view', ['record' => $recording, 't' => $row['at']]) }}" aria-label="{{ __('Play from here') }}, {{ $clock }}">
                                    <x-filament::icon icon="heroicon-m-play" aria-hidden="true" /><bdi>{{ $clock }}</bdi>
                                </a>
                                <span class="el-b-muted" dir="auto">{{ $who($row) }}</span>
                            </div>
                            @foreach ($sides as $side => $label)
                                <div>
                                    <p class="el-b-label">{{ $label }}</p>
                                    @if ($row[$side] === null)
                                        <p class="el-b-muted">{{ __('Nothing here') }}</p>
                                    @else
                                        <p class="el-b-text" dir="{{ $dir(implode(' ', array_column($row[$side], 0))) }}" lang="{{ $row['lang'] }}">@foreach ($row[$side] as [$words, $differs])@if ($differs)<mark><span class="sr-only" lang="{{ app()->getLocale() }}">{{ __('Different:') }} </span>{{ $words }}</mark>@else{{ $words }}@endif {{-- the space between two pieces --}}@endforeach</p>
                                    @endif
                                    @if ($side === 'screen' && $row['translation'] !== null)
                                        <p class="el-b-small" dir="{{ $dir($row['translation']['text']) }}" lang="{{ $row['translation']['lang'] }}">{{ $row['translation']['text'] }}</p>
                                    @endif
                                </div>
                            @endforeach
                            @if ($row['note'] === 'fact')
                                <p class="el-b-note el-is-fact"><x-filament::icon icon="heroicon-o-exclamation-triangle" aria-hidden="true" />{{ __('Check this one: a number, a date, a name or a “not”.') }}</p>
                            @elseif ($row['note'] === 'marked')
                                <p class="el-b-note"><x-filament::icon icon="heroicon-o-flag" aria-hidden="true" />{{ __('The captions had marked this place themselves.') }}</p>
                            @endif
                        </li>
                    @endforeach
                </ol>
            @endif
            @if ($left > 0)
                <x-filament::button color="gray" wire:click="more" style="align-self:center">{{ __('Show more') }}</x-filament::button>
            @endif
        @endif
    </div>
</x-filament-panels::page>
