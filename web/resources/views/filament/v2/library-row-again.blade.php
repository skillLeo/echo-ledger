{{-- One Try again, under the time of a recording that failed: its transcription, where another try can help (OnTheWay::canTryAgain), or the view it opens in. --}}
<button type="button" class="v2-way-act is-main" x-on:click.prevent.stop="$el.disabled = true; $wire.{{ $action }}('{{ $row['id'] }}').finally(() => { $el.disabled = false })"
    aria-label="{{ __('Try again') }}: {{ $row['title'] }}" {{ $action === 'retryViews' ? 'data-retry-views' : 'data-try-again' }}="{{ $row['id'] }}">{{ __('Try again') }}</button>
