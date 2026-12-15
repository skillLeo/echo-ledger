<x-mail::message>
# Refund due

{{ $name }} ({{ $email }}) cancelled their move to {{ $plan }} before it started. They paid {{ $amount }} for it (reference {{ $reference }}). Their workspace stays on its plan.

Refund the payment, then reply to them to say it is on its way.

<x-mail::button :url="$url">
Open their page
</x-mail::button>
</x-mail::message>
