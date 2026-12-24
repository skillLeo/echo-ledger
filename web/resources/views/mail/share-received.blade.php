<x-mail::message>
# {{ $project ? __(':sender sent you a project', ['sender' => $sender]) : __(':sender sent you a recording', ['sender' => $sender]) }}

@if ($senderEmail)
{{ __('Sent from the account :email.', ['email' => $senderEmail]) }}

@endif
{{ __('**:what** is waiting for you under Shared with me. Open it, or save a copy to your own library.', ['what' => $what]) }}

@if ($note)
<x-mail::panel>
{{ $note }}
</x-mail::panel>
@endif

<x-mail::button :url="$url">
{{ __('Open Shared with me') }}
</x-mail::button>
</x-mail::message>
