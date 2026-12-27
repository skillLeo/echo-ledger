{{-- `privacy` and `terms`: their names in a language that the site itself does not have (a page after a call in Arabic). --}}
@props(['privacy' => null, 'terms' => null])
<x-mail::layout>
{{-- Header --}}
<x-slot:header>
<x-mail::header :url="config('app.url')">
@brand
</x-mail::header>
</x-slot:header>

{{-- Body --}}
{!! $slot !!}

{{-- Subcopy --}}
@isset($subcopy)
<x-slot:subcopy>
<x-mail::subcopy>
{!! $subcopy !!}
</x-mail::subcopy>
</x-slot:subcopy>
@endisset

{{-- Footer: the legal pages (since v1.5), named in the email's language; in Urdu the line runs right to left. Under it
     the company that sends the email and where to write (config/echoledger.php `site`, App\Support\Company). --}}
<x-slot:footer>
<x-mail::footer>
@if (\App\Support\Translation\IsolatingTranslator::isRtl(app()->getLocale()))
<span dir="rtl">@brand · [{{ $privacy ?? __('Privacy') }}]({{ url('/privacy') }}) · [{{ $terms ?? __('Terms') }}]({{ url('/terms') }})</span>
@else
@brand · [{{ $privacy ?? __('Privacy') }}]({{ url('/privacy') }}) · [{{ $terms ?? __('Terms') }}]({{ url('/terms') }})
@endif

<span dir="ltr" data-mail-company>{{ \App\Support\Company::legalName() }} · [{{ \App\Support\Company::supportEmail() }}](mailto:{{ \App\Support\Company::supportEmail() }})</span>
</x-mail::footer>
</x-slot:footer>
</x-mail::layout>
