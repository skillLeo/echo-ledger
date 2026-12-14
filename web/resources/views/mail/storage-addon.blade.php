<x-mail::message>
@if ($rtl)
<div dir="rtl" style="text-align:right">
@endif

# {{ $heading }}

@foreach ($lines as $line)
{{ $line }}

@endforeach
@if ($reply)
<x-mail::panel>
{{ $reply }}
</x-mail::panel>
@endif

<x-mail::button :url="$url">
{{ $button }}
</x-mail::button>

@if ($rtl)
</div>
@endif
</x-mail::message>
