@props(['privacy' => null, 'terms' => null])
{{-- The plain-text part of every email (since v1.5): the same name and footer as the HTML part, never Laravel's stock text. --}}
<x-mail::layout>
<x-slot:header>
@brand
</x-slot:header>

{{ $slot }}

@isset($subcopy)
<x-slot:subcopy>
{{ $subcopy }}
</x-slot:subcopy>
@endisset

<x-slot:footer>
@brand · {{ $privacy ?? __('Privacy') }}: {{ url('/privacy') }} · {{ $terms ?? __('Terms') }}: {{ url('/terms') }}
{{ \App\Support\Company::legalName() }} · {{ \App\Support\Company::supportEmail() }}
</x-slot:footer>
</x-mail::layout>
