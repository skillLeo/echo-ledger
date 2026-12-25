{{--
    Old calls as a source, over a project's recordings (MM-15c, App\Livewire\Madad\OldCalls). First the price and one button
    that names it; while they are read how far it is and Stop; then "Which one is you?" with two short lines of each voice.
    Nothing stands here when there is nothing to read, to follow or to answer.
--}}
@php
    use App\Filament\Support\ConsoleDates;
    use App\Filament\Support\Shell;
    use App\Services\TranscriptExporter;
    $sum = fn (float $usd): string => '$'.number_format($usd, 2);
    $dir = fn (string $words): string => TranscriptExporter::isRtl($words) ? 'rtl' : 'ltr';
    $calls = fn (int $count): string => trans_choice(':count call|:count calls', $count, ['count' => number_format($count)]);
    $hasNews = $price['calls'] > 0 || $asked || $failed !== [] || $notice !== null || $followed;
    $isOpen = $hasNews || $questions !== [];
    $zone = app(\App\Services\SettingsRepository::class)->consoleTimezone();
@endphp
<div @if ($waiting > 0) wire:poll.visible.5s @endif>
@if ($isOpen)
    <style>
        @font-face { font-family: "Noto Naskh Arabic"; src: url("{{ asset('fonts/noto-naskh-arabic-arabic.woff2') }}") format("woff2"); font-weight: 400 700; font-display: swap; unicode-range: U+0600-06FF, U+0750-077F, U+0870-0891, U+0897-08E1, U+08E3-08FF, U+200C-200E, U+2010-2011, U+204F, U+2E41, U+FB50-FDFF, U+FE70-FE74, U+FE76-FEFC; }
        .el-old { display: flex; flex-direction: column; border: 1px solid var(--border); border-radius: var(--radius-lg); background: var(--surface); }
        .el-old p, .el-old h3, .el-old h4 { margin: 0; }
        .el-old > section { display: flex; flex-direction: column; gap: var(--space-3); padding: var(--space-4) var(--space-5); }
        .el-old > section + section { border-top: 1px solid var(--border); }
        .el-old .el-old-title { font-size: 1rem; line-height: 1.5rem; font-weight: 600; color: var(--text); }
        .el-old .el-old-muted { font-size: .875rem; line-height: 1.375rem; color: var(--text-muted); }
        .el-old .el-old-title:lang(ur) { line-height: 2.1; }
        .el-old .el-old-muted:lang(ur), .el-old .el-old-told:lang(ur) { line-height: 2; }
        .el-old .el-old-who { display: flex; flex-direction: column; gap: var(--space-1); }
        .el-old .el-old-line { display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: var(--space-3) var(--space-5); }
        .el-old .el-old-line > div:first-child { flex: 1 1 18rem; min-width: 0; display: flex; flex-direction: column; gap: var(--space-1); }
        .el-old .el-old-sum { font-variant-numeric: tabular-nums; color: var(--text); }
        .el-old .el-old-told { display: flex; gap: var(--space-2); align-items: flex-start; font-size: .875rem; line-height: 1.375rem; color: var(--warning); }
        .el-old .el-old-told svg { width: 1.125rem; height: 1.125rem; flex: none; margin-top: .125rem; }
        .el-old .el-old-bar { height: 4px; border-radius: 2px; background: var(--surface-2); overflow: hidden; }
        .el-old .el-old-bar > span { display: block; height: 100%; background: var(--accent); }
        .el-old .el-old-voices { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: var(--space-3); }
        .el-old .el-old-voice { display: flex; flex-direction: column; gap: var(--space-2); min-height: 2.75rem; padding: var(--space-4); text-align: start; border: 1px solid var(--border-strong); border-radius: var(--radius-md); background: transparent; color: var(--text); cursor: pointer; }
        .el-old .el-old-voice:hover { background: var(--surface-2); }
        .el-old .el-old-voice:focus-visible { outline: 2px solid var(--focus, var(--accent)); outline-offset: 2px; }
        .el-old .el-old-voice[disabled] { opacity: .6; cursor: default; }
        .el-old .el-old-said { display: block; width: 100%; font-size: .9375rem; line-height: 1.6; overflow-wrap: anywhere; text-align: start; }
        .el-old .el-old-said:lang(ar) { font-family: "Noto Naskh Arabic", var(--font-sans-stack); font-size: 1.0625rem; line-height: 1.8; }
        .el-old .el-old-said:lang(ur) { font-family: "Noto Nastaliq Urdu", var(--font-sans-stack); line-height: 2.2; }
        .el-old .el-old-me { font-size: .8125rem; font-weight: 600; color: var(--accent-text); }
        @media (max-width: 560px) {
            .el-old > section { padding: var(--space-4); }
            .el-old .el-old-voices { grid-template-columns: minmax(0, 1fr); }
            .el-old .el-old-line > .fi-btn { width: 100%; }
        }
    </style>
    <div class="el-old" data-old-calls>
        @if ($hasNews)
        <section aria-label="{{ __('Earlier calls') }}">
            @if ($asked)
                <div class="el-old-line">
                    <div role="status">
                        <h3 class="el-old-title">{{ __('Reading earlier calls') }}</h3>
                        <p class="el-old-muted">{{ __(':done read, :waiting waiting', ['done' => number_format($done), 'waiting' => number_format($waiting)]) }}</p>
                    </div>
                    <x-filament::button color="gray" wire:click="stop" wire:loading.attr="disabled">{{ __('Stop') }}</x-filament::button>
                </div>
                <div class="el-old-bar" aria-hidden="true"><span style="width: {{ round(100 * $done / ($done + $waiting)) }}%"></span></div>
                @if ($off !== null)
                    <p class="el-old-told"><x-filament::icon icon="heroicon-o-information-circle" aria-hidden="true" /><span>{{ $off['message'] }}</span></p>
                @else
                    <p class="el-old-muted">{{ $waits_for === null ? __('You can leave this page. If you stop, what is read stays.') : __('Calls cannot be read right now. These wait and are tried again.') }}</p>
                @endif
            @elseif ($price['calls'] > 0)
                <div class="el-old-line">
                    <div>
                        <h3 class="el-old-title">{{ __('Read earlier calls') }}</h3>
                        <p class="el-old-muted">{{ __('Madad finds the prices, dates and promises in them, and reminds you in your next call.') }}</p>
                        <p class="el-old-muted el-old-sum" data-old-price>
                            {{ $calls($price['calls']) }} · {{ __(':count min', ['count' => number_format($price['minutes'])]) }} · <bdi>{{ $sum($price['usd']) }}</bdi>
                        </p>
                    </div>
                    @if ($offer !== null)
                        <x-filament::button wire:click="read({{ $offer['calls'] }}, {{ $offer['usd'] }})" wire:loading.attr="disabled" data-old-yes>
                            {{ __('Read :calls for :price', ['calls' => $calls($offer['calls']), 'price' => $sum($offer['usd'])]) }}
                        </x-filament::button>
                    @endif
                </div>
                @if ($off !== null)
                    <p class="el-old-told"><x-filament::icon icon="heroicon-o-information-circle" aria-hidden="true" /><span>{{ $off['message'] }}</span></p>
                @elseif ($offer === null)
                    <p class="el-old-told"><x-filament::icon icon="heroicon-o-information-circle" aria-hidden="true" /><span>{{ __('You have :left of AI credits left this month. That is not enough for the newest call.', ['left' => $sum($credits_left_usd)]) }}</span></p>
                @else
                    <p class="el-old-muted">
                        @if ($offer['calls'] < $price['calls'])
                            {{ __('The newest ones first. The others can follow later.') }}
                        @endif
                        {{ __('It is paid from your AI credits: :left left this month.', ['left' => $sum($credits_left_usd)]) }}
                    </p>
                @endif
            @elseif ($followed || $failed !== [])
                <h3 class="el-old-title">{{ __('Earlier calls') }}</h3>
                <p class="el-old-muted" role="status">{{ trans_choice(':count call is read.|:count calls are read.', $done, ['count' => number_format($done)]) }}{{ $waiting > 0 ? ' '.trans_choice(':count more is being read.|:count more are being read.', $waiting, ['count' => number_format($waiting)]) : '' }}</p>
            @endif
            @foreach ($failed as $one)
                <p class="el-old-muted" data-old-failed="{{ $one['why'] }}">
                    {{ $one['why'] === 'refused'
                        ? trans_choice(':count call could not be read: its words were not accepted.|:count calls could not be read: their words were not accepted.', $one['calls'], ['count' => number_format($one['calls'])])
                        : trans_choice(':count call could not be read. You can try it again.|:count calls could not be read. You can try them again.', $one['calls'], ['count' => number_format($one['calls'])]) }}
                </p>
            @endforeach
            @if ($left_out > 0 && $price['calls'] > 0)
                <p class="el-old-muted">{{ trans_choice(':count uploaded recording is left out, because its day is not known.|:count uploaded recordings are left out, because their day is not known.', $left_out, ['count' => number_format($left_out)]) }}</p>
            @endif
            @if ($notice !== null)
                <p class="el-old-told" role="alert"><x-filament::icon icon="heroicon-o-exclamation-triangle" aria-hidden="true" /><span>{{ $notice }}</span></p>
            @endif
        </section>
        @endif

        @foreach ($questions as $question)
            <section wire:key="who-{{ $question['recording_id'] }}" aria-labelledby="who-{{ $question['recording_id'] }}" data-old-question>
                <div class="el-old-who">
                    <h4 class="el-old-title" id="who-{{ $question['recording_id'] }}">{{ __('Which one is you?') }}</h4>
                    <p class="el-old-muted"><bdi>{{ $question['name'] }}</bdi> · {{ ConsoleDates::dateTime(\Illuminate\Support\Carbon::parse($question['at'])->setTimezone($zone), Shell::timeFormat()) }}</p>
                </div>
                <div class="el-old-voices">
                    @foreach ($question['voices'] as $voice)
                        <button type="button" class="el-old-voice" wire:click="voice(@js($question['recording_id']), @js($voice['voice']), {{ $question['usd'] }})" wire:loading.attr="disabled">
                            <span class="el-old-me">{{ $question['usd'] > 0 ? __('This is me · read again for :price', ['price' => $sum($question['usd'])]) : __('This is me') }}</span>
                            @foreach ($voice['lines'] as $line)
                                <span class="el-old-said" dir="{{ $dir($line['text']) }}" @if ($line['language']) lang="{{ $line['language'] }}" @endif>“{{ $line['text'] }}”</span>
                            @endforeach
                        </button>
                    @endforeach
                </div>
                <div class="el-old-line">
                    <p class="el-old-muted" style="flex: 1 1 18rem">
                        {{ $question['usd'] > 0
                            ? __('Until you say so, nothing in this call counts as agreed. If you choose a voice, it is read once more.')
                            : __('Until you say so, nothing in this call counts as agreed.') }}
                    </p>
                    <x-filament::button color="gray" wire:click="voice('{{ $question['recording_id'] }}', null, 0)" wire:loading.attr="disabled">{{ __('Not sure') }}</x-filament::button>
                </div>
            </section>
        @endforeach
    </div>
@endif
</div>
