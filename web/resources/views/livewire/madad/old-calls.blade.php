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
    $hasNews = $price['calls'] > 0 || $asked || $failed !== [] || $too_long > 0 || $notice !== null || $followed;
    $isOpen = $hasNews || $questions !== [];
    $zone = app(\App\Services\SettingsRepository::class)->consoleTimezone();
@endphp
<div @if ($waiting > 0) wire:poll.visible.5s @endif>
@if ($isOpen)
    @include('livewire.madad.old-style')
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
            @elseif ($followed || $failed !== [] || $too_long > 0)
                <h3 class="el-old-title">{{ __('Earlier calls') }}</h3>
                @if ($followed || $failed !== [] || $done > 0)
                <p class="el-old-muted" role="status">{{ trans_choice(':count call is read.|:count calls are read.', $done, ['count' => number_format($done)]) }}{{ $waiting > 0 ? ' '.trans_choice(':count more is being read.|:count more are being read.', $waiting, ['count' => number_format($waiting)]) : '' }}</p>
                @endif
            @endif
            @foreach ($failed as $one)
                <p class="el-old-muted" data-old-failed="{{ $one['why'] }}">
                    {{ $one['why'] === 'refused'
                        ? trans_choice(':count call could not be read: its words were not accepted.|:count calls could not be read: their words were not accepted.', $one['calls'], ['count' => number_format($one['calls'])])
                        : trans_choice(':count call could not be read. You can try it again.|:count calls could not be read. You can try them again.', $one['calls'], ['count' => number_format($one['calls'])]) }}
                </p>
            @endforeach
            @if ($too_long > 0)
                <p class="el-old-muted" data-old-long>{{ trans_choice(':count call is too long to be read to its end.|:count calls are too long to be read to their end.', $too_long, ['count' => number_format($too_long)]) }}</p>
            @endif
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
