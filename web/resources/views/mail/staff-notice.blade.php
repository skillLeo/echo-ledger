<x-mail::message>
# {{ $notice['title'] }}

{{ $notice['body'] }}

<x-mail::button :url="$url">
{{ $notice['button'] }}
</x-mail::button>
</x-mail::message>
