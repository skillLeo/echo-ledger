<x-mail::message>
# {{ __('Your transcript is ready') }}

{{ __('The transcript of **:title** is ready to read, copy and share.', ['title' => $title]) }}

<x-mail::button :url="$url">
{{ __('Open the recording') }}
</x-mail::button>

@if ($asked ?? false)
{{ __('You get this email because you chose "Notify me when ready" for this recording.') }}
@else
{{ __('You get this email because "Email me when a transcript is ready" is on in your profile.') }}
@endif
</x-mail::message>
