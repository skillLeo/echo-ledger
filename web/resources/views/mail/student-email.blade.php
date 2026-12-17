<x-mail::message>
# {{ __('Confirm your university email') }}

{{ __('Open the link to confirm this address. Then you get :percent% off :plan for :months months.', ['percent' => $percent, 'plan' => $plan, 'months' => $months]) }}

<x-mail::button :url="$url">
{{ __('Confirm my university email') }}
</x-mail::button>

{{ __('The link works for :hours hours. If you did not ask for this, you can ignore this email.', ['hours' => $hours]) }}
</x-mail::message>
