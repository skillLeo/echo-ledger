<x-mail::message>
# The mail server was changed

{{ $line }} Sign-in codes, password resets and every other email go through it.

If you did not expect this, open Settings › Email, set it back and change the server's password.

<x-mail::button :url="$url">
Open Settings
</x-mail::button>
</x-mail::message>
