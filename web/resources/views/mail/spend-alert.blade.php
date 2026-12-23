<x-mail::message>
# {{ $title }}

{{ $line }} This is an alert only: nothing stops. You hear about {{ $customer ? 'each customer' : 'this' }} at most once in 24 hours.

<x-mail::button :url="$url">
{{ $customer ? 'Open their page' : 'Open Server usage' }}
</x-mail::button>
</x-mail::message>
