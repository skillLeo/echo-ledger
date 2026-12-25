<x-mail::message>
# {!! $headingText !!}

{!! $whereText !!}

@if ($excerptText !== null)
<x-mail::panel>
{!! $excerptText !!}
</x-mail::panel>
@endif

<x-mail::button :url="$openUrl">
{{ __('Open') }}
</x-mail::button>
</x-mail::message>
