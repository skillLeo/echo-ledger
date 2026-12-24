<x-mail::message>
# {{ __('You are invited to :workspace', ['workspace' => $workspace]) }}

@if ($signUp || $join)
{{ __(':inviter invited you to the workspace **:workspace** on :app. What you record there stays yours: nobody in it sees it unless you share it.', ['inviter' => $inviter, 'workspace' => $workspace, 'app' => \App\Support\Brand::name()]) }}
@else
{{ __(':inviter added you to the workspace **:workspace** on :app.', ['inviter' => $inviter, 'workspace' => $workspace, 'app' => \App\Support\Brand::name()]) }}
@endif

@if ($join)
{{ __('Open the link signed in with this email address to join it.') }}

<x-mail::button :url="$url">
{{ __('Join :workspace', ['workspace' => $workspace]) }}
</x-mail::button>

@if ($expires)
{{ __('The invitation works until :expires, once.', ['expires' => $expires]) }}
@endif
@elseif ($signUp)
{{ __('Make your account with this email address to join it.') }}

<x-mail::button :url="$url">
{{ __('Make my account') }}
</x-mail::button>

@if ($expires)
{{ __('The invitation works until :expires.', ['expires' => $expires]) }}
@endif
@else
{{ __('Sign in with this email address to open it. If you have no password yet, :inviter gives you a one-time one, or use "Forgot password?" on the sign-in page.', ['inviter' => $inviter]) }}

<x-mail::button :url="$url">
{{ __('Open :app', ['app' => \App\Support\Brand::name()]) }}
</x-mail::button>
@endif

{{ __('If you did not expect this, you can ignore this email.') }}
</x-mail::message>
