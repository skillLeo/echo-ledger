<x-mail::message>
@if ($approved && ($startsOn ?? null))
# {{ __('You move to :plan on :from', ['plan' => $plan, 'from' => $startsOn]) }}

{{ __('Your current plan stays as it is until then.') }} {{ $until ? __(':plan starts on :from and lasts until :until.', ['plan' => $plan, 'from' => $startsOn, 'until' => $until]) : __(':plan starts on :from.', ['plan' => $plan, 'from' => $startsOn]) }} {{ __('Nothing is deleted: if your recordings take more space than :plan has, new recordings wait on your device until you free up space or get more storage.', ['plan' => $plan]) }}

@if ($reply)
<x-mail::panel>
{{ $reply }}
</x-mail::panel>
@endif
@elseif ($approved)
# {{ __('You are on :plan now', ['plan' => $plan]) }}

{{ $until ? __('Thank you! Everything in :plan is on in your apps and the console until :until. Open the app again if it still shows a lock.', ['plan' => $plan, 'until' => $until]) : __('Thank you! Everything in :plan is on in your apps and the console. Open the app again if it still shows a lock.', ['plan' => $plan]) }}

@if ($reply)
<x-mail::panel>
{{ $reply }}
</x-mail::panel>
@endif
@else
# {{ __('About your request for :plan', ['plan' => $plan]) }}

{{ __('We could not switch :plan on this time.', ['plan' => $plan]) }}

@if ($reply)
<x-mail::panel>
{{ $reply }}
</x-mail::panel>
@endif

{{ __('Reply to this email if you have a question.') }}
@endif

<x-mail::button :url="$url">
{{ __('Open :app', ['app' => \App\Support\Brand::name()]) }}
</x-mail::button>
</x-mail::message>
