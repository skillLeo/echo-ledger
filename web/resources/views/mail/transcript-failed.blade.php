<x-mail::message>
# {{ __('The transcript could not be made') }}

{{ __('The transcript of **:title** could not be made. The recording\'s page says why and, where it helps, has **Retry**.', ['title' => $title]) }}

<x-mail::button :url="$url">
{{ __('Open the recording') }}
</x-mail::button>

{{ __('You get this email because you chose "Notify me when ready" for this recording.') }}
</x-mail::message>
