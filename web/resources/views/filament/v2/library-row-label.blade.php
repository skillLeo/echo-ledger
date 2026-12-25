{{-- One label's colour dot on a Library row (named for screen readers); the button around it shows only that label's recordings. --}}
<button type="button" class="v2-label-quick" aria-label="{{ __('Show only the :label label', ['label' => $label['name']]) }}" title="{{ __('Show only the :label label', ['label' => $label['name']]) }}"
    x-on:click.prevent.stop="$wire.quickFilter('labels', @js(mb_strtolower($label['name'])))" data-quick-label="{{ mb_strtolower($label['name']) }}"><span class="v2-label-dot {{ $label['class'] }}" role="img" aria-label="{{ __('Label: :name', ['name' => $label['name']]) }}" title="{{ $label['name'] }}"
    data-label-dot="{{ $label['name'] }}" @if ($label['own'] !== null) style="--label-own: {{ $label['own'] }}" @endif></span></button>
