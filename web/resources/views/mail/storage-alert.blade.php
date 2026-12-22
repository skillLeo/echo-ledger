<x-mail::message>
@if ($rtl)
<div dir="rtl" style="text-align:right">
@endif

# {{ $heading }}

{{ $intro }}

<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="margin:8px 0 4px 0;border-collapse:collapse" data-storage-bar>
<tr>
<td style="background:#E4E4E0;border-radius:6px;padding:0;height:10px">
<div style="width:{{ number_format($percent, 1, '.', '') }}%;background:{{ $color }};height:10px;border-radius:6px"></div>
</td>
</tr>
</table>

**{{ $usedLine }}**

{{ $next }}

<x-mail::button :url="$freeUpUrl">
{{ $freeUpLabel }}
</x-mail::button>

<x-mail::button :url="$moreUrl" color="secondary">
{{ $moreLabel }}
</x-mail::button>

<x-mail::subcopy>
{{ $why }}
</x-mail::subcopy>

@if ($rtl)
</div>
@endif
</x-mail::message>
