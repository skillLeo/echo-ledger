<x-mail::message>
# {{ __('Your move to :plan is cancelled', ['plan' => $plan]) }}

{{ $byTeam ? __('Our team cancelled the change to :plan.', ['plan' => $plan]) : __('The change to :plan was cancelled in your workspace.', ['plan' => $plan]) }} {{ __('You stay on :current. Nothing is deleted. If you paid for :plan, reply to this email and we will refund it.', ['current' => $current, 'plan' => $plan]) }}

@if ($reply)
<x-mail::panel>
{{ $reply }}
</x-mail::panel>
@endif

<x-mail::button :url="$url">
{{ __('Open :app', ['app' => \App\Support\Brand::name()]) }}
</x-mail::button>
</x-mail::message>
