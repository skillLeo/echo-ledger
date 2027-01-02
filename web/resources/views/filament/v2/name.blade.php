{{-- A file's name: its beginning gets shorter, its end stays ("WhatsApp Vi… 09.14.22 (1)", OnTheWay::halves). --}}
@php([$head, $tail] = \App\Filament\Support\OnTheWay::halves($name))
<span class="v2-name-head">{{ $head }}</span>@if ($tail !== '')<span class="v2-name-tail">{{ $tail }}</span>@endif
