<x-mail::message>
# {{ $heading }}

@if ($change === 'two_factor_on')
Two-step sign-in was turned on for your account {!! $whereText !!}.
@elseif ($change === 'two_factor_off')
Two-step sign-in was turned off for your account {!! $whereText !!}. Signing in now needs only your password or an email code.
@elseif ($change === 'recovery_codes')
New recovery codes were made for your account {!! $whereText !!}. The old ones no longer work.
@elseif ($change === 'password_changed')
The password of your account was changed {!! $whereText !!}.
@elseif ($change === 'google_unlinked')
Google was unlinked from your account {!! $whereText !!}. Google no longer signs you in.
@elseif ($change === 'app_connected')
**{!! $deviceText !!}** was connected to your account and can now read your recordings and their transcripts.
@elseif ($change === 'google_linked')
A Google account was linked to your account {!! $whereText !!}. It can now sign you in.
@elseif ($change === 'passkey_removed')
A passkey{!! $passkeyText !== null ? ' named “'.$passkeyText.'”' : '' !!} was removed from your account {!! $whereText !!}. It no longer signs you in.
@elseif ($change === 'password_reset')
The password of your account was reset with "Forgot password?". Everyone who was signed in is signed out now, on every browser, phone and computer.

@if (count($removedText) === 1)
For your safety, its passkey {!! $removedText[0] !!} was removed too. Add a passkey again in Sign-in & security if you use one.
@elseif (count($removedText) > 1)
For your safety, its {{ count($removedText) }} passkeys were removed too: {!! implode(', ', $removedText) !!}. Add the ones you use again in Sign-in & security.
@endif
@if ($googleUnlinked)

Google was unlinked too, so only your new password signs you in now. To sign in with Google again, link it in Sign-in & security.
@endif
@elseif ($passkeyText !== null)
A passkey named “{!! $passkeyText !!}” was added to your account {!! $whereText !!}.
@else
A passkey was added to your account {!! $whereText !!}.
@endif

@if ($change === 'app_connected')
If this was you, there is nothing to do. If it was not, open Devices, disconnect it under Connected apps, change your password and sign out everywhere.
@elseif ($change === 'password_reset')
If this was you, there is nothing else to do. If it was not, someone can read your email: change your email's password first, then use "Forgot password?" again.
@else
If this was you, there is nothing to do. If it was not, someone has your device and your password: open Sign-in & security, undo the change, change your password and sign out everywhere.
@endif

<x-mail::button :url="$securityUrl">
{{ $change === 'app_connected' ? 'Open Devices' : 'Open Sign-in & security' }}
</x-mail::button>
</x-mail::message>
