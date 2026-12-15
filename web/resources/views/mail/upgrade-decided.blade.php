<x-mail::message>
@if ($approved && ($startsOn ?? null))
# You move to {{ $plan }} on {{ $startsOn }}

Your current plan stays as it is until then. {{ $plan }} starts on {{ $startsOn }}{{ $until ? ' and lasts until '.$until : '' }}. Nothing is deleted: if your recordings take more space than {{ $plan }} has, new recordings wait on your device until you free up space or get more storage.

@if ($reply)
<x-mail::panel>
{{ $reply }}
</x-mail::panel>
@endif
@elseif ($approved)
# You are on {{ $plan }} now

Thank you! Everything in {{ $plan }} is on in your apps and the console{{ $until ? ' until '.$until : '' }}. Open the app again if it still shows a lock.

@if ($reply)
<x-mail::panel>
{{ $reply }}
</x-mail::panel>
@endif
@else
# About your request for {{ $plan }}

We could not switch {{ $plan }} on this time.

@if ($reply)
<x-mail::panel>
{{ $reply }}
</x-mail::panel>
@endif

Reply to this email if you have a question.
@endif

<x-mail::button :url="$url">
Open @brand
</x-mail::button>
</x-mail::message>
