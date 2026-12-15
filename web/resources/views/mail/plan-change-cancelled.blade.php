<x-mail::message>
# Your move to {{ $plan }} is cancelled

{{ $byTeam ? 'Our team cancelled the change to '.$plan.'.' : 'The change to '.$plan.' was cancelled in your workspace.' }} You stay on {{ $current }}. Nothing is deleted. If you paid for {{ $plan }}, reply to this email and we will refund it.

@if ($reply)
<x-mail::panel>
{{ $reply }}
</x-mail::panel>
@endif

<x-mail::button :url="$url">
Open @brand
</x-mail::button>
</x-mail::message>
