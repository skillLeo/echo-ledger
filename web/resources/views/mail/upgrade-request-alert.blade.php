<x-mail::message>
# {{ $alert['title'] }}

{{ $alert['name'] }} ({{ $alert['email'] }}) · {{ $alert['what'] }}

- Amount: {{ $alert['amount'] }}
- Reference: {{ $alert['reference'] }}
@if ($alert['transaction'])
- Transaction ID: {{ $alert['transaction'] }}
@endif
@if ($alert['payer'])
- Payer's name: {{ $alert['payer'] }}
@endif
@if ($alert['promo'])
- Promo code: {{ $alert['promo'] }}
@endif

@if ($alert['note'])
Their message: {{ $alert['note'] }}

@endif
{{ $alert['next'] }}

<x-mail::button :url="$url">
Open upgrade requests
</x-mail::button>
</x-mail::message>
