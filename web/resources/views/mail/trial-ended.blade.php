<x-mail::message>
# {{ __('Your :plan trial has ended', ['plan' => $trialPlan]) }}

{{ __('You are on :plan now. Your recordings stay. Upgrade any time to get :trial back.', ['plan' => $plan, 'trial' => $trialPlan]) }}

<x-mail::button :url="$url">
{{ __('See plans') }}
</x-mail::button>
</x-mail::message>
