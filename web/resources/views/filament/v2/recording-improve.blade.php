{{--
    The one line over the transcript about improving it (RTX-01), as the apps' ImproveBanner: offer Improve on a quick
    transcript; how far it is, with Cancel; that it is ready; or that it failed and why, with Try again or the Groq key's
    settings (ImprovesTranscript::improveLine). Polls only while a run waits or runs. Not a live region: the hidden
    status under it says the start and the end, never each percent.
--}}
@php($line = $this->improveLine())
@if ($line !== null)
    <div class="v2-banner v2-improve" data-improve="{{ $line['kind'] }}" @if ($line['kind'] === 'running') wire:poll.3s="refreshImprove" @endif>
        <x-el.v2.icon :name="match ($line['kind']) { 'done' => 'check', 'failed' => 'alert', default => 'sparkle' }" />
        <div class="v2-improve-text">
            @switch ($line['kind'])
                @case ('quick')
                    <span>{{ __('This is a quick transcript. Make a better one?') }}</span>
                    @break
                @case ('running')
                    <span>{{ __('Improving transcript… :percent%', ['percent' => $line['progress']]) }}</span>
                    @if ($this->improveCancelFailed)
                        <span class="v2-help">{{ __('Couldn\'t stop it.') }} {{ __('Try again in a moment.') }}</span>
                    @endif
                    @break
                @case ('done')
                    <span>{{ __('Better transcript ready') }}</span>
                    @break
                @default
                    <span>{{ __('Couldn\'t improve the transcript. Your current transcript is safe.') }}</span>
                    @if (filled($line['why'] ?? null))
                        <span class="v2-help" dir="auto">{{ $line['why'] }}</span>
                    @endif
            @endswitch
        </div>
        @if ($line['kind'] === 'quick')
            <button type="button" class="v2-btn v2-btn-secondary" wire:click="mountAction('improve')">{{ __('Improve') }}</button>
        @elseif ($line['kind'] === 'running' && $line['cancellable'])
            <button type="button" class="v2-btn v2-btn-secondary" wire:click="cancelImprove" wire:loading.attr="disabled" wire:target="cancelImprove" data-improve-cancel>
                <span wire:loading.remove wire:target="cancelImprove">{{ __('Cancel') }}</span>
                <span wire:loading wire:target="cancelImprove">{{ __('Cancelling…') }}</span>
            </button>
        @elseif ($line['kind'] === 'failed' && ($line['key'] ?? null) !== null)
            <a class="v2-btn v2-btn-secondary" href="{{ $this->improveKeyUrl() }}">{{ $line['key'] === 'check' ? __('Check my Groq key') : __('Add my Groq key') }}</a>
        @elseif ($line['kind'] === 'failed' && ($line['retry'] ?? false))
            <button type="button" class="v2-btn v2-btn-secondary" wire:click="retryImprove" wire:loading.attr="disabled" wire:target="retryImprove" data-improve-retry>
                <span wire:loading.remove wire:target="retryImprove">{{ __('Try again') }}</span>
                <span wire:loading wire:target="retryImprove">{{ __('Starting…') }}</span>
            </button>
        @endif
    </div>
@endif
<div class="v2-sr" role="status" aria-live="polite" aria-atomic="true" data-improve-said>{{ match (true) {
    ($line['kind'] ?? null) === 'running' && $this->improveActed => __('Improving transcript…'),
    ($line['kind'] ?? null) === 'done' && $this->improveWatched => __('Better transcript ready'),
    ($line['kind'] ?? null) === 'failed' && $this->improveWatched => __('Couldn\'t improve the transcript. Your current transcript is safe.'),
    $this->improveStopped => __('Stopped. Your transcript is unchanged.'),
    default => '',
} }}</div>
