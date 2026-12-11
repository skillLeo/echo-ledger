{{-- Shared's tabs (UX-05): With me · By me, and on By me what kind of sharing (My links · Request links · Sent to people). --}}
@php
    $tabs = \App\Filament\Support\SharedTabs::tabs($page);
    $onByMe = collect($tabs)->contains(fn (array $tab): bool => $tab['key'] === 'by-me' && $tab['active']);
    $kinds = $onByMe ? \App\Filament\Support\SharedTabs::byMe($page) : [];
@endphp
<div class="v2-shared-tabs" data-shared-tabs>
    @include('filament.v2.page-tabs', ['tabs' => $tabs])
    @if (count($kinds) > 1)
        <nav class="v2-tabs v2-page-tabs v2-sub-tabs" aria-label="{{ __('By me') }}" data-shared-kinds>
            @foreach ($kinds as $kind)
                <a href="{{ $kind['url'] }}" @class(['v2-tab', 'is-on' => $kind['active']]) @if ($kind['active']) aria-current="page" @endif data-shared-kind="{{ $kind['key'] }}">{{ $kind['label'] }}</a>
            @endforeach
        </nav>
    @endif
</div>
