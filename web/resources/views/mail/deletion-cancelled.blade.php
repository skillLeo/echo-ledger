<x-mail::message>
# {{ __('Your account is kept') }}

{{ __('You chose "Keep my account" when you signed in to the :app app, so your account is no longer being deleted. Your recordings, transcripts and projects stay as they were.', ['app' => \App\Support\Brand::name()]) }}

{{ __('If this wasn\'t you, sign in on the console, change your password and choose "Sign out everywhere" in Settings.') }}
</x-mail::message>
