<x-mail::message>
# Your move to {{ $plan }} now starts on {{ $from }}

Our team extended {{ $current }} for your workspace, so the change you asked for starts later: {{ $plan }} starts on {{ $from }}{{ $until ? ' and lasts until '.$until : '' }}. Until then you keep {{ $current }}. Nothing is deleted.

<x-mail::button :url="$url">
Open @brand
</x-mail::button>
</x-mail::message>
