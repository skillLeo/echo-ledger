<x-mail::message>
# {{ $heading ?? ($signUp ? __('Your code to create your account') : __('Your code to sign in')) }}

{{ __('Enter this code in :app:', ['app' => \App\Support\Brand::name()]) }}

<x-mail::panel>
<span class="code" dir="ltr">{{ $code }}</span>
</x-mail::panel>

@if (! empty($url))
{{ __('Or confirm it here:') }}

<x-mail::button :url="$url">
{{ __('Confirm this address') }}
</x-mail::button>

@endif
{{ __('It works for :minutes minutes, once.', ['minutes' => $minutes]) }}
@if ($signIn ?? true)
{{ __('If you did not ask for it, you can ignore this email: nobody can sign in without the code.') }}
@elseif (! empty($url))
{{ __('If you did not ask for it, you can ignore this email: the address is not changed without the code or the button.') }}
@else
{{ __('If you did not ask for it, someone may know your password: change it in :app\'s Settings.', ['app' => \App\Support\Brand::name()]) }}
@endif
</x-mail::message>
