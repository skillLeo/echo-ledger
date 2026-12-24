<x-mail::message>
# Refund due

{{ $refund['name'] }} ({{ $refund['email'] }}) cancelled their move to {{ $refund['plan'] }} before it started. They paid {{ $refund['amount'] }} for it (reference {{ $refund['reference'] }}). Their workspace stays on its plan.

Refund the payment, then reply to them to say it is on its way.

<x-mail::button :url="$url">
Open their page
</x-mail::button>
</x-mail::message>
