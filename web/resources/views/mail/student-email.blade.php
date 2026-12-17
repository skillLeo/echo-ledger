<x-mail::message>
# {{ __('Confirm your university email') }}

{{ __('Open the link to confirm this address. Then you get :percent% off :plan for :months months.', ['percent' => $percent, 'plan' => $plan, 'months' => $months]) }}

<x-mail::button :url="$url">
{{ __('Confirm my university email') }}
</x-mail::button>

{{ __('You asked for this from the :brand account :account. The link works for :hours hours, signed in to that account.', ['brand' => \App\Support\Brand::name(), 'account' => $account, 'hours' => $hours]) }}

{{ __("If this wasn't you, ignore this email: nothing changes, and the link works for no other account.") }}
</x-mail::message>
