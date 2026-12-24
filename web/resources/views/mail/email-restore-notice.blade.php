<x-mail::message>
@if ($restored)
# {{ __('The account went back to its previous address') }}

{{ __('The :app account that used this address uses **:address** again: someone opened the "Put my address back" link sent there. This address no longer signs in. Every device was signed out, and the account\'s password, passkeys, Google and two-step sign-in were reset.', ['app' => \App\Support\Brand::name(), 'address' => $oldAddress]) }}

{{ __('If that was not you or someone you trust, contact support: reply to this email, or use Help → Contact support on the :app website.', ['app' => \App\Support\Brand::name()]) }}
@else
# {{ __('Your previous address can undo this change') }}

{{ __('Your :app account now uses this address. The address it had before, **:address**, got a link that can put it back for 7 days. Until then the address cannot be changed again from the apps.', ['app' => \App\Support\Brand::name(), 'address' => $oldAddress]) }}

{{ __('If you made this change, there is nothing to do. If that previous address is no longer yours, contact support: reply to this email, or use Help → Contact support on the :app website.', ['app' => \App\Support\Brand::name()]) }}
@endif
</x-mail::message>
