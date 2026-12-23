{{-- The end of an Ask answer (PR-H08, RatesAnswers): a thumbs up and down, and "Report this answer" until it is reported. --}}
<div class="v2-answer-foot">
    <div class="v2-answer-rate" role="group" aria-label="{{ __('Rate this answer') }}">
        <button type="button" class="v2-icon-btn v2-rate-btn" wire:click="rate('up')" wire:loading.attr="disabled" wire:target="rate"
            aria-pressed="{{ $this->rating === 'up' ? 'true' : 'false' }}" aria-label="{{ __('Good answer') }}" title="{{ __('Good answer') }}">
            <x-el.v2.icon name="thumb-up" :filled="$this->rating === 'up'" />
        </button>
        <button type="button" class="v2-icon-btn v2-rate-btn" wire:click="rate('down')" wire:loading.attr="disabled" wire:target="rate"
            aria-pressed="{{ $this->rating === 'down' ? 'true' : 'false' }}" aria-label="{{ __('Bad answer') }}" title="{{ __('Bad answer') }}">
            <x-el.v2.icon name="thumb-down" :filled="$this->rating === 'down'" />
        </button>
    </div>
    @if ($this->reported)
        <p class="v2-answer-reported" role="status"><x-el.v2.icon name="check" /> {{ __('Reported. Thanks for telling us.') }}</p>
    @else
        <button type="button" class="v2-answer-report" wire:click="mountAction('reportAnswer')">
            <x-el.v2.icon name="flag" /> {{ __('Report this answer') }}
        </button>
    @endif
</div>
