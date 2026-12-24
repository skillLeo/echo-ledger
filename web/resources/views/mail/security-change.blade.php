{{-- The lines are the translator's own; every value put into them (:where, :name, :names) is plain text from
     SecurityChangeMail::plain(), so they print as they are. --}}
<x-mail::message>
# {{ $heading }}

@if ($change === 'two_factor_on')
{!! __('Two-step sign-in was turned on for your account :where.', ['where' => $whereText]) !!}
@elseif ($change === 'two_factor_off')
{!! __('Two-step sign-in was turned off for your account :where. Signing in now needs only your password or an email code.', ['where' => $whereText]) !!}
@elseif ($change === 'recovery_codes')
{!! __('New recovery codes were made for your account :where. The old ones no longer work.', ['where' => $whereText]) !!}
@elseif ($change === 'password_changed')
{!! __('The password of your account was changed :where.', ['where' => $whereText]) !!}
@elseif ($change === 'google_unlinked')
{!! __('Google was unlinked from your account :where. Google no longer signs you in.', ['where' => $whereText]) !!}
@elseif ($change === 'two_step_guessed')
{!! __('Someone got your password or an email code right when signing in to your account, then typed :count wrong codes from your authenticator app. Two-step sign-in kept them out.', ['count' => $guesses]) !!}
@elseif ($change === 'app_connected')
{!! __('**:name** was connected to your account and can now read your recordings and their transcripts.', ['name' => $deviceText]) !!}
@elseif ($change === 'google_linked')
{!! __('A Google account was linked to your account :where. It can now sign you in.', ['where' => $whereText]) !!}
@elseif ($change === 'passkey_removed')
@if ($passkeyText !== null)
{!! __('A passkey named “:name” was removed from your account :where. It no longer signs you in.', ['name' => $passkeyText, 'where' => $whereText]) !!}
@else
{!! __('A passkey was removed from your account :where. It no longer signs you in.', ['where' => $whereText]) !!}
@endif
@elseif ($change === 'password_reset')
{!! __('The password of your account was reset with "Forgot password?". Everyone who was signed in is signed out now, on every browser, phone and computer.') !!}

@if (count($removedText) === 1)
{!! __('For your safety, its passkey :name was removed too. Add a passkey again in Sign-in & security if you use one.', ['name' => $removedText[0]]) !!}
@elseif (count($removedText) > 1)
{!! __('For your safety, its :count passkeys were removed too: :names. Add the ones you use again in Sign-in & security.', ['count' => count($removedText), 'names' => implode(', ', $removedText)]) !!}
@endif
@if ($googleUnlinked)

{!! __('Google was unlinked too, so only your new password signs you in now. To sign in with Google again, link it in Sign-in & security.') !!}
@endif
@elseif ($passkeyText !== null)
{!! __('A passkey named “:name” was added to your account :where.', ['name' => $passkeyText, 'where' => $whereText]) !!}
@else
{!! __('A passkey was added to your account :where.', ['where' => $whereText]) !!}
@endif

@if ($change === 'app_connected')
{!! __('If this was you, there is nothing to do. If it was not, open Devices, disconnect it under Connected apps, change your password and sign out everywhere.') !!}
@elseif ($change === 'two_step_guessed')
{!! __('If this was not you, someone has your password or can read your email. Change your email\'s password and your password now, then sign out everywhere in Sign-in & security. After :max wrong codes, your password stops signing you in for up to a day; an email code still works.', ['max' => $dailyMax]) !!}
@elseif ($change === 'password_reset')
{!! __('If this was you, there is nothing else to do. If it was not, someone can read your email: change your email\'s password first, then use "Forgot password?" again.') !!}
@else
{!! __('If this was you, there is nothing to do. If it was not, someone has your device and your password: open Sign-in & security, undo the change, change your password and sign out everywhere.') !!}
@endif

<x-mail::button :url="$securityUrl">
{{ $change === 'app_connected' ? __('Open Devices') : __('Open Sign-in & security') }}
</x-mail::button>
</x-mail::message>
