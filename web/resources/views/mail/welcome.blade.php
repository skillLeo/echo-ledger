<x-mail::message>
# {{ __('Welcome to :app', ['app' => $app]) }}

{{ __(':app records your calls and meetings and writes them down, in English, Urdu and Roman Urdu, so you can find and ask about anything that was said.', ['app' => $app]) }}

{{ __('Three steps to start:') }}

1. {{ __('**Get the apps** for your phone and computer.') }}
2. {{ __('**Record or upload** your first call or meeting.') }}
3. {{ __('**Ask about it**: what was decided, who said what, what happens next.') }}

<x-mail::button :url="$appsUrl">
{{ __('Get the apps') }}
</x-mail::button>

{{ $planLine }}

{{ __('Questions?') }} [{{ __('Help') }}]({{ $helpUrl }}) · [{{ __('Contact us') }}]({{ $contactUrl }})

<x-mail::subcopy>
{{ __('You get this email once, because you made an account with this address.') }}
</x-mail::subcopy>
</x-mail::message>
