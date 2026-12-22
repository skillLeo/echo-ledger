<x-mail::message>
@if ($rtl)
<div dir="rtl" style="text-align:right">
@endif

# {{ $heading }}

@foreach ($lines as $line)
{{ $line }}

@endforeach
{{ $trashLine }}

{{ $keep }}

<x-mail::button :url="$recordingsUrl">
{{ $recordingsLabel }}
</x-mail::button>

<x-mail::button :url="$settingsUrl" color="secondary">
{{ $settingsLabel }}
</x-mail::button>

<x-mail::subcopy>
{{ $why }}
</x-mail::subcopy>

@if ($rtl)
</div>
@endif
</x-mail::message>
