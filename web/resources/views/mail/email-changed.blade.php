<x-mail::message>
# {{ __('Your email address was changed') }}

{{ __('The email address of your :app account is now **:address**. This address no longer signs you in or gets the account\'s emails.', ['app' => \App\Support\Brand::name(), 'address' => $newAddress]) }}

@if ($url)
{{ __('If this wasn\'t you, put your address back. It needs no sign-in and works for :days days from the change. It signs out every phone, computer and browser, removes every passkey, Google and two-step sign-in, and stops the password: we then email you a link to choose a new one. Until then the address cannot be changed again from the apps:', ['days' => $linkDays]) }}

<x-mail::button :url="$url">
{{ __('Put my address back') }}
</x-mail::button>
@else
{{ __('The change was confirmed with the account\'s two-step sign-in. If this wasn\'t you, contact support: reply to this email, or use Help → Contact support on the :app website, and say which address the account had.', ['app' => \App\Support\Brand::name()]) }}
@endif
</x-mail::message>
