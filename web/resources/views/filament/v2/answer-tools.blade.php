{{--
    Under an Ask answer, as the apps' Ask (AskV2.tsx): Copy answer, done in the browser ("Copied" once it is), and Clear
    the answer (RatesAnswers::clearAnswer). Keyed by the answer, so a new one starts afresh.
--}}
<div class="v2-answer-tools" x-data="{ copied: false }" wire:key="answer-tools-{{ md5($text) }}">
    <button type="button" class="v2-answer-copy" data-copy-answer
        x-on:click="navigator.clipboard.writeText(@js($text)).then(() => copied = true, () => copied = false)">
        <x-el.v2.icon name="copy" />
        <span x-text="copied ? @js(__('Copied')) : @js(__('Copy answer'))">{{ __('Copy answer') }}</span>
    </button>
    <button type="button" class="v2-icon-btn" wire:click="clearAnswer" aria-label="{{ __('Clear the answer') }}" title="{{ __('Clear the answer') }}" data-clear-answer>
        <x-el.v2.icon name="close" />
    </button>
</div>
