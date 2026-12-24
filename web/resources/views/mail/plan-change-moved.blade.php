<x-mail::message>
# {{ __('Your move to :plan now starts on :from', ['plan' => $plan, 'from' => $from]) }}

@if ($until)
{{ __('Our team extended :current for your workspace, so the change you asked for starts later: :plan starts on :from and lasts until :until. Until then you keep :current. Nothing is deleted.', ['current' => $current, 'plan' => $plan, 'from' => $from, 'until' => $until]) }}
@else
{{ __('Our team extended :current for your workspace, so the change you asked for starts later: :plan starts on :from. Until then you keep :current. Nothing is deleted.', ['current' => $current, 'plan' => $plan, 'from' => $from]) }}
@endif

<x-mail::button :url="$url">
{{ __('Open :app', ['app' => \App\Support\Brand::name()]) }}
</x-mail::button>
</x-mail::message>
