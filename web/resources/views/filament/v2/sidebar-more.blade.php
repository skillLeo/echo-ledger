{{--
    The items the person hid (sidebar_custom): ⋯ More after the rail's items, never lost. It carries Activity's count
    when Activity is among them, and is the place you are on when one of them is. Their shortcuts still work.
--}}
@php
    $shown = collect($keys)->map(fn (string $key): array => $places[$key])->filter(fn (array $place): bool => $place['url'] !== null)->values();
    $count = in_array('activity', $keys, true) ? ($places['activity']['badge'] ?? null) : null;
    $on = $shown->contains(fn (array $place): bool => (bool) $place['active']);
@endphp
<li data-sidebar-more>
    <x-filament::dropdown placement="right-start" teleport wire:key="v2-rail-more-menu">
        <x-slot name="trigger">
            <button type="button" @class(['v2-rail-item', 'is-on' => $on]) @if ($on) aria-current="page" @endif data-rail-more tabindex="-1" title="{{ __('More') }}"
                aria-label="{{ $count !== null ? __('More, Activity :count', ['count' => $count]) : __('More') }}">
                <span class="v2-rail-icon"><x-el.v2.icon name="more" /></span>
                <span class="v2-rail-label">{{ __('More') }}</span>
                @if ($count !== null)
                    <span class="v2-rail-badge" aria-hidden="true">{{ $count }}</span>
                @endif
            </button>
        </x-slot>
        <x-filament::dropdown.list>
            @foreach ($shown as $place)
                <x-filament::dropdown.list.item tag="a" :href="$place['url']" data-more-item="{{ $place['key'] }}">
                    <span class="v2-sb-more-item"><x-el.v2.icon :name="$place['icon']" /><span>{{ $place['label'] }}</span>@if ($place['badge'] !== null)<span class="v2-sb-more-badge">{{ $place['badge'] }}</span>@endif</span>
                </x-filament::dropdown.list.item>
            @endforeach
        </x-filament::dropdown.list>
    </x-filament::dropdown>
</li>
