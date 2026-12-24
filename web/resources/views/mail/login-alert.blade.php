<x-mail::message>
# {{ __('New sign-in to your account') }}

{{ __('**:what** signed in to your :app account on :when.', ['what' => $what, 'app' => \App\Support\Brand::name(), 'when' => $when]) }}

<x-mail::table>
| | |
|---|---|
| {{ __('Where') }} | {{ $what }} |
| {{ __('When') }} | {{ $when }} |
@if ($ip)
| {{ __('Address') }} | <span dir="ltr">{{ $ip }}{{ $country ? ' ('.$country.')' : '' }}</span> |
@endif
</x-mail::table>

{{ __('If this was you, there is nothing to do. If it was not, open your devices, revoke it and change your password.') }}

<x-mail::button :url="$devicesUrl">
{{ __('Open my devices') }}
</x-mail::button>
</x-mail::message>
