<x-mail::message>
# {{ __('Reset your password') }}

{{ __('Someone (we hope you) asked to reset the password of your :app account.', ['app' => \App\Support\Brand::name()]) }}

<x-mail::button :url="$url">
{{ __('Choose a new password') }}
</x-mail::button>

{{ __('The link works for :minutes minutes and only once. If you did not ask for it, ignore this email: your password stays as it is.', ['minutes' => $minutes]) }}
</x-mail::message>
