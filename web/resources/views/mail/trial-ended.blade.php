<x-mail::message>
# {{ __('Your :plan trial has ended', ['plan' => $trialPlan]) }}

@if ($days !== null)
{{ __('You are on :plan now. Recordings older than :days days move to Trash; we email you 3 days before, and anything you keep forever stays. Upgrade any time to get :trial back.', ['plan' => $plan, 'days' => $days, 'trial' => $trialPlan]) }}
@else
{{ __('You are on :plan now. Your recordings stay. Upgrade any time to get :trial back.', ['plan' => $plan, 'trial' => $trialPlan]) }}
@endif

<x-mail::button :url="$url">
{{ __('See plans') }}
</x-mail::button>
</x-mail::message>
