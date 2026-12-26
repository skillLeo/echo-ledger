{{--
    The link to a page after a call (App\Mail\PageAfterCallMail), picture 38 of the design. The person's own words stand in blocks of
    HTML with no empty line in them, so nothing in them is read as Markdown; they are escaped, and a link in them was refused before.
--}}
@php
    $lines = fn (string $text): string => implode('<br>', array_map(e(...), explode("\n", $text)));
@endphp
<x-mail::message :privacy="$say('mail_privacy')" :terms="$say('mail_terms')">
<p>{!! $lines($words) !!}</p>

<x-mail::panel>
<p style="margin: 0;">{{ $say('mail_box') }}<br><strong>{{ $say('mail_ask') }}</strong></p>
</x-mail::panel>

<x-mail::button :url="$url">
{{ $say('mail_open') }}
</x-mail::button>

<p>{{ $say('mail_foot') }}</p>

<p>{{ $say('mail_unknown') }}</p>
</x-mail::message>
