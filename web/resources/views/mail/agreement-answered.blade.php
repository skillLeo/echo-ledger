<x-mail::message>
# {{ __('An answer came to your agreement') }}

{{ __('Someone with the link answered. Open the project to read it.') }}

<x-mail::button :url="$openUrl">
{{ __('Open') }}
</x-mail::button>
</x-mail::message>
