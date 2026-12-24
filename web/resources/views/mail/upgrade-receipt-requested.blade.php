<x-mail::message>
# {{ __('We need another receipt for :plan', ['plan' => $plan]) }}

{{ __('We looked at the receipt for your request :reference and need another one before we can switch :plan on.', ['reference' => $reference, 'plan' => $plan]) }}

<x-mail::panel>
{{ $note }}
</x-mail::panel>

{{ __('Open your request in the app or the console, add the receipt and press Send. Your request stays open in the meantime.') }}

<x-mail::button :url="$url">
{{ __('Open :app', ['app' => \App\Support\Brand::name()]) }}
</x-mail::button>
</x-mail::message>
