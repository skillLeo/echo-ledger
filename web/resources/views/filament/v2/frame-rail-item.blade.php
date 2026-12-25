{{--
    One place in the rail: its icon over its short name, the badge (the Library's needs-you count, Activity's) or the
    amber dot (Settings' while something needs setting up, DES-07: Setup & health is in Settings; said with its name,
    "Settings, needs setup"; in plain PHP, so no item carries block markers for it), and the shortcut in the tooltip
    (⌘1…⌘6, Ctrl off a Mac). The selected one is a soft accent tint. A click on a place you are not in opens where you
    left it; on the one you are in it starts that place over (elV2Frame.railClick). A place this console can't open
    shows with its reason, never hidden. The rail is one Tab stop (FIX-06): the place you are on takes Tab, the others
    -1, and the arrows move through them (resources/js/a11y-core.cjs). Recordings dragged over Projects show its panel,
    where they can be let go on a project.
--}}
@php
    $tip = $place['shortcut'] === null ? $place['label'] : $place['label'].' ('.($mac ? '⌘' : 'Ctrl ').$place['shortcut'].')';
    $dot = (bool) ($place['dot'] ?? false);
    // The person's own sidebar (sidebar_custom): a place added since they last looked has a dot, said ", new".
    $fresh = (bool) ($fresh ?? false);
@endphp
@if ($place['url'] !== null)
    <a href="{{ $place['url'] }}" @class(['v2-rail-item', 'is-on' => $place['active']]) @if ($place['active']) aria-current="page" @endif
        title="{{ $tip }}"@if ($dot) aria-label="{{ __(':name, needs setup', ['name' => $place['label']]) }}"@endif data-module="{{ $place['key'] }}" data-rail="{{ $place['key'] }}"@if ($place['shortcut'] !== null) data-rail-shortcut="{{ $place['shortcut'] }}"@endif tabindex="{{ $place['active'] ? '0' : '-1' }}"
        x-on:click="railClick($event, @js($place['key']))" x-effect="expanded($el, @js($place['key']))"@if ($place['key'] === 'projects') x-on:dragenter="dragPeek('projects')"@endif>
        <span class="v2-rail-icon"><x-el.v2.icon :name="$place['icon']" :filled="$place['active']" /><?php if ($dot): ?><span class="v2-rail-dot" aria-hidden="true"></span><?php endif; ?><?php if ($fresh): ?><span class="v2-rail-new" aria-hidden="true" data-rail-new></span><?php endif; ?></span>
        <span class="v2-rail-label"><?php if (($place['short'] ?? $place['label']) !== $place['label']): ?><span aria-hidden="true">{{ $place['short'] }}</span><span class="v2-sr">{{ $place['label'] }}</span><?php else: ?>{{ $place['label'] }}<?php endif; ?><?php if ($fresh): ?><span class="v2-sr">{{ __(', new') }}</span><?php endif; ?></span>
        @if ($place['badge'] !== null)
            {{-- After the name, so it reads "Activity, needs you: 4"; drawn on the icon's corner. --}}
            <span class="v2-rail-badge"><span class="v2-sr">{{ __(', needs you:') }} </span>{{ $place['badge'] }}</span>
        @endif
    </a>
@else
    <span class="v2-rail-item is-off" aria-disabled="true" title="{{ $place['reason'] }}" data-module="{{ $place['key'] }}">
        <span class="v2-rail-icon"><x-el.v2.icon :name="$place['icon']" /></span>
        <span class="v2-rail-label"><?php if (($place['short'] ?? $place['label']) !== $place['label']): ?><span aria-hidden="true">{{ $place['short'] }}</span><span class="v2-sr">{{ $place['label'] }}</span><?php else: ?>{{ $place['label'] }}<?php endif; ?></span>
    </span>
@endif
