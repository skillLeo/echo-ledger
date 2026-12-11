<x-mail::message>
# {{ $heading }}

{{ $summary }}

@foreach ($lines as $line)
{{ $line }}

@endforeach
You get this email at most once a calendar day while it goes on. Once it is fixed, press "{{ $fixed }}" on the alert in the
admin console; it comes back with the next refused live session.

<x-mail::button :url="$main['url']" color="error">
{{ $main['label'] }}
</x-mail::button>

@if ($other !== null)
[{{ $other['label'] }}]({{ $other['url'] }}) · [Open the admin console]({{ $adminUrl }})
@else
[Open the admin console]({{ $adminUrl }})
@endif
</x-mail::message>
