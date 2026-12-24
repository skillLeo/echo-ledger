<x-mail::message>
# {{ __('Confirm your email') }}

{{ __('Open the link below to confirm this address for your :app account. Until it is confirmed, the console and the apps cannot sign you in.', ['app' => \App\Support\Brand::name()]) }}

<x-mail::button :url="$url">
{{ __('Confirm my email') }}
</x-mail::button>

{{ __('The link works for :minutes minutes. If you did not make an :app account, you can ignore this email.', ['minutes' => $minutes, 'app' => \App\Support\Brand::name()]) }}
</x-mail::message>
