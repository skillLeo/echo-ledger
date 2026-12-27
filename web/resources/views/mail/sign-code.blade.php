{{-- The code to sign an agreement (App\Mail\SignCodeMail). It names nobody and has no link: whoever asked for it has the page open. --}}
<x-mail::message :privacy="$privacy" :terms="$terms">
<p>{{ $say('mail_text') }}</p>

<x-mail::panel>
<p style="margin: 0; font-size: 30px; line-height: 40px; font-weight: 700; letter-spacing: 6px; text-align: center;" dir="ltr">{{ $digits }}</p>
</x-mail::panel>

<p>{{ $say('mail_minutes') }}</p>

<p>{{ $say('mail_not') }}</p>
</x-mail::message>
