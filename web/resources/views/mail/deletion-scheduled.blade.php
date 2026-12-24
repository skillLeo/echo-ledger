<x-mail::message>
# {{ __('Your account will be deleted') }}

{{ __('You asked to delete your :app account. On **:date** we erase it with everything only it owns: recordings, transcripts, screens, files, projects and devices. This cannot be undone.', ['app' => \App\Support\Brand::name(), 'date' => $date]) }}

{{ __('Changed your mind? Sign in before then and choose "Keep my account".') }}

<x-mail::button :url="$keepUrl">
{{ __('Keep my account') }}
</x-mail::button>

{{ __('Until then you are signed out everywhere, and signing in only offers to keep the account.') }}
</x-mail::message>
