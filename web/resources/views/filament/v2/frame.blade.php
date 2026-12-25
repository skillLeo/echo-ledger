{{--
    The console's three levels of navigation (docs/PLAN_NAV_3_LEVELS.md, the desktop's layout): the RAIL (the logo, which
    opens Home; ● Record; Library, Projects, Assistant, Ask and Activity; at its foot Help, Settings and the avatar; Setup &
    health is one of Settings' groups, DES-07), then the PANEL of the place you are in (its views and collections; ⊟ or
    ⌘\ hides it, its edge sets its width, and both are remembered for each place), then the page with its own tabs.
    Under the flyout width (--el-breakpoint-flyout) the panel folds away and a rail icon opens it over the page, closing
    once something is chosen; on a phone the whole frame is the menu's drawer. Settings › Appearance › Compact rail
    (data-compact-rail) shows the rail's icons without their names, as in the apps; each keeps its name in its tooltip
    and for assistive tools. Right to left the rail and the panel are
    on the right. It keeps Filament's sidebar contract (filamentSidebar, $store.sidebar: open = the panel shown beside
    the page). The keys and the memory are elV2Frame's (filament.v2.frame-script, resources/js/frame-core.cjs).
--}}
@php
    use App\Filament\Support\ConsoleV2Nav;
    use App\Filament\Support\NavFrame;
    use Illuminate\Support\Number;

    $rail = NavFrame::rail();
    $here = $rail['here'];
    $places = collect($rail['places'])->keyBy('key');
    // The person's own sidebar (sidebar_custom, 2.0.0-cg): their order, Help among the items, the hidden ones in More,
    // names under icons or icons only; Customize mode (right-click on the rail) is filament.v2.sidebar-custom.
    $sidebar = $rail['sidebar'];
    $compactRail = $sidebar !== null ? ! $sidebar['names'] : \App\Filament\Support\Shell::preferences()['compact_rail'];
    $upload = ConsoleV2Nav::upload();
    $mac = str_contains((string) request()->userAgent(), 'Mac OS X');
    $panels = collect(['library', 'projects', 'live', 'ask', 'activity', 'settings'])->filter(fn (string $key): bool => $places->has($key) && $places[$key]['url'] !== null)->values()->all();
    // UX-03: the panel's edge, its widths and its name for each place's panel (the flyout may show another place's).
    $edge = NavFrame::panelEdge();
    $edges = collect($panels)->mapWithKeys(fn (string $key): array => [$key => __('Resize the :place panel', ['place' => $places[$key]['label']])])->all();
    $config = ['place' => $here, 'panels' => $panels, 'homes' => $places->map(fn (array $p): ?string => $p['url'])->all(), 'scope' => NavFrame::memoryScope(),
        'edge' => $edge, 'edges' => $edges];
    // UX-02 (v21_panel_flyout): the flyouts, the pin and the top bar's ⊟ (its name for the place you are in).
    $flyouts = \App\Filament\Support\ConsoleV2::panelFlyout();
    // projects_v2: the redesigned Projects panel, with Find a project and New project in its head.
    $projectsV2 = \App\Filament\Support\ConsoleV2::projectsV2();
    $newProject = $projectsV2 && ! \App\Services\Workspaces\ConsoleAccess::readOnly() && \App\Filament\Resources\Clients\ClientResource::canCreate();
    if ($flyouts) {
        $config['flyouts'] = true;
        $config['show'] = in_array($here, $panels, true) ? __('Show the :place panel', ['place' => $places[$here]['label']]) : null;
    }
    // FIX-06: the rail is one Tab stop before any script runs: the place you are on (aria-current), else the logo; the
    // arrows move it (resources/js/a11y-core.cjs, which keeps the same stop after each redraw).
    $railStop = $here !== null && ($places[$here]['url'] ?? null) !== null ? $here : 'home';
@endphp
<div>
    {{-- format-ignore-start --}}
    <div
        x-data="filamentSidebar({ hasTopNavigation: false, isSidebarCollapsibleOnDesktop: true, isSidebarFullyCollapsibleOnDesktop: false })"
        x-cloak
        x-bind:class="{ 'fi-sidebar-open': $store.sidebar.isOpen }"
        x-bind:inert="isHidden"
        x-on:keydown.escape.document="handleEscape($event)"
        id="fi-main-sidebar"
        class="fi-sidebar fi-main-sidebar v2-frame"
        data-style="{{ ConsoleV2Nav::style() }}"
        data-place="{{ $here ?? 'home' }}"{!! $compactRail ? ' data-compact-rail' : '' !!}
    >
        <div class="v2-frame-inner" x-data="elV2Frame(@js($config))" x-bind:class="{ 'is-flyout': flyout !== null, 'is-narrow': narrow }"
            data-settings-url="{{ \App\Filament\Support\NavFrame::settingsUrl() }}"
            x-on:keydown.escape.window="if (flyout !== null && ! inDialog($event.target)) closeFlyout('escape')"
            x-on:click.outside="if (! inDialog($event.target)) closeFlyout('outside')"
            x-on:focusin.window="if (flyout !== null && ! $el.contains($event.target) && ! inDialog($event.target)) closeFlyout('outside')"
            x-on:blur.window="if (flyout !== null && document.activeElement?.tagName === 'IFRAME') closeFlyout('outside')"
            x-on:dragend.window="dragPeekEnd()"
            x-on:el-nav-show-panel.window="showPanel($event)"@if ($flyouts) data-flyouts="on" x-effect="syncRowToggle()" x-on:el-nav-row-toggle.window="rowToggle($event)"@endif>
            <nav class="v2-rail" aria-label="{{ __('Places') }}"<?php if ($sidebar !== null): ?> x-data="elSidebarCustom" x-bind:class="{ 'is-customizing': on }" data-sidebar-custom<?php endif; ?>>
                <a href="{{ NavFrame::homeUrl() }}" @class(['v2-rail-logo', 'is-on' => $here === null && request()->routeIs('filament.app.pages.dashboard')])
                    title="{{ __('Home') }}" data-module="home" data-initial="{{ mb_substr(\App\Support\Brand::name(), 0, 1) }}" tabindex="{{ $railStop === 'home' ? '0' : '-1' }}">
                    {{-- The brand's first letter is drawn (::before); the link's name is Home. --}}
                    <span class="v2-sr">{{ __('Home') }}</span>
                </a>

                @if ($upload !== null)
                    {{-- ● Record: a voice note recorded here at once; its menu also imports audio files (on the Library its
                         file picker). The web records nothing in the background, so there is no call recording switch. --}}
                    <div class="v2-rail-record">
<?php if ($sidebar !== null): ?>
                        {{-- Customize mode: Record always first. Plain PHP at the line's start: off, the page is as before. --}}
                        <span class="v2-sb-lock" aria-hidden="true"><x-el.v2.icon name="lock" /></span>
<?php endif; ?>
                        <a href="{{ $upload['record'] }}" @class(['v2-rail-rec', 'is-on' => $upload['active']]) data-sidebar-upload data-record
                            title="{{ __('Record a voice note') }}" tabindex="-1">
                            <span class="v2-rail-rec-dot" aria-hidden="true"><x-el.v2.icon name="record" /></span>
                            <span class="v2-rail-label">{{ $upload['label'] }}</span>
                        </a>
                        {{-- W-230: placed on the screen (teleport), not in the rail's scrolling box, which cut it off. --}}
                        <x-filament::dropdown placement="right-start" teleport wire:key="v2-rail-record-menu">
                            <x-slot name="trigger">
                                <button type="button" class="v2-rail-rec-more" aria-label="{{ __('Record options') }}" data-record-menu tabindex="-1">
                                    <x-el.v2.icon name="chevron-down" />
                                </button>
                            </x-slot>
                            <x-filament::dropdown.list>
                                <x-filament::dropdown.list.item tag="a" :href="$upload['record']" icon="heroicon-o-microphone" data-record-now>
                                    {{ __('Record a voice note') }}
                                </x-filament::dropdown.list.item>
                                <x-filament::dropdown.list.item tag="a" :href="$upload['url']" icon="heroicon-o-arrow-up-tray" data-import
                                    x-on:click="if (document.querySelector('.v2-library')) { $event.preventDefault(); close(); $dispatch('el-upload-pick') }">
                                    {{ __('Import audio files') }}
                                </x-filament::dropdown.list.item>
                            </x-filament::dropdown.list>
                        </x-filament::dropdown>
                    </div>
                @endif

                <ul class="v2-rail-list">
<?php if ($sidebar === null): ?>
                    @foreach ($rail['places'] as $place)
                        @continue($place['key'] === 'settings')
                        <li>
                            @include('filament.v2.frame-rail-item', ['place' => $place, 'mac' => $mac])
                        </li>
                    @endforeach
<?php else: ?>
                        {{-- In the person's order; a hidden item stays (hidden) so its shortcut still opens it, and Customize mode shows it. --}}
                        @foreach ($sidebar['middle'] as $key)
                            @php $off = in_array($key, $sidebar['more'], true); @endphp
                            <li data-sidebar-item="{{ $key }}" wire:key="v2-rail-{{ $key }}" @if ($off) hidden data-sidebar-off @endif>
                                @include('filament.v2.frame-rail-item', ['place' => $places[$key], 'mac' => $mac, 'fresh' => in_array($key, $sidebar['new'], true)])
                                @include('filament.v2.sidebar-custom-item', ['key' => $key, 'label' => $places[$key]['label']])
                            </li>
                        @endforeach
                        @if ($sidebar['more'] !== [])
                            @include('filament.v2.sidebar-more', ['keys' => $sidebar['more'], 'places' => $places])
                        @endif
<?php endif; ?>
                </ul>

                <div class="v2-rail-foot">
                    {{-- UX-18: Help is the Help page here and in the account menu (one name, one place); the shortcuts'
                         dialog is Keyboard shortcuts, in the account menu and on ?. On the Help page Settings is the
                         place you are on (About & help is its group). --}}
                    @if ($sidebar === null && \App\Filament\Pages\Help::canAccess())
                        <a href="{{ \App\Filament\Pages\Help::getUrl() }}" class="v2-rail-item" title="{{ __('Help') }}" data-module="help" tabindex="-1">
                            <span class="v2-rail-icon"><x-el.v2.icon name="help" /></span>
                            <span class="v2-rail-label">{{ __('Help') }}</span>
                        </a>
                    @endif
                    @if ($places->has('settings'))
<?php if ($sidebar !== null): ?>
                        {{-- Customize mode: Settings and the account always at the bottom. --}}
                        <div class="v2-sb-locked">
                            @include('filament.v2.frame-rail-item', ['place' => $places['settings'], 'mac' => $mac])
                            <span class="v2-sb-lock" aria-hidden="true"><x-el.v2.icon name="lock" /></span>
                        </div>
<?php else: ?>
                        @include('filament.v2.frame-rail-item', ['place' => $places['settings'], 'mac' => $mac])
<?php endif; ?>
                    @endif
                    <div class="v2-rail-avatar">
<?php if ($sidebar !== null): ?>
                        <span class="v2-sb-lock" aria-hidden="true"><x-el.v2.icon name="lock" /></span>
<?php endif; ?>
                        @include('filament.v2.user-menu', ['inRail' => true])
                    </div>
                </div>
<?php if ($sidebar !== null): ?>
                @include('filament.v2.sidebar-custom', ['sidebar' => $sidebar, 'places' => $places])
<?php endif; ?>
            </nav>

            @if ($panels !== [])
                @if ($flyouts)
                    {{-- UX-02: the light scrim under the flyout, over the page (not the rail); a click on it closes the flyout, and
                         the page behind it is inert meanwhile. --}}
                    <div class="v2-panel-scrim" x-show="flyout !== null && mode === 'flyout'" x-cloak x-on:click="closeFlyout('outside')" aria-hidden="true" data-panel-scrim></div>
                @endif
                <div class="v2-panels" id="v2-panels">
                    @foreach ($panels as $key)
                        @php $place = $places[$key]; @endphp
                        {{-- The place you are in shows at once; the others wait for the flyout (hidden until chosen). --}}
                        <section class="v2-panel" data-panel="{{ $key }}" aria-label="{{ $place['label'] }}" @if ($key !== $here) hidden @endif
                            x-bind:hidden="shown() !== @js($key)" id="v2-panel-{{ $key }}">
                            <header class="v2-panel-head">
                                <h2 class="v2-panel-title"><a href="{{ $place['url'] }}" data-panel-home="{{ $key }}">{{ $place['label'] }}</a></h2>
@includeWhen($key === 'projects' && $projectsV2, 'filament.v2.projects-panel-tools', ['newProject' => $newProject])
                                @if ($flyouts)
                                    {{-- UX-02: in a small window (760 to 1199 px) the pin keeps the panel beside the page there; unpinned it is
                                         a flyout again. Kept in this browser for small windows. --}}
                                    <button type="button" class="v2-icon-btn v2-panel-pin" x-show="small" x-cloak x-on:click="togglePin()" data-panel-pin
                                        aria-pressed="false" x-bind:aria-pressed="pinned ? 'true' : 'false'"
                                        aria-label="{{ __('Pin the panel') }}" x-bind:aria-label="pinned ? @js(__('Unpin the panel')) : @js(__('Pin the panel'))"
                                        x-bind:title="pinned ? @js(__('Unpin: the panel opens over the page in a small window')) : @js(__('Pin: keep the panel beside the page in a small window'))">
                                        <x-el.v2.icon name="pin" />
                                    </button>
                                @endif
                                {{-- As a flyout it closes (focus back on what opened it); beside the page it hides. --}}
                                <button type="button" class="v2-icon-btn v2-panel-hide" x-on:click="togglePanel()" data-panel-toggle
                                    aria-label="{{ __('Hide the panel') }}" title="{{ __('Hide the panel') }} ({{ $mac ? '⌘\\' : 'Ctrl \\' }})"
                                    x-bind:aria-label="flyout !== null ? @js(__('Close the panel')) : @js(__('Hide the panel'))">
                                    <x-el.v2.icon name="columns" />
                                </button>
                            </header>
                            <div class="v2-panel-body" x-on:click="if ($event.target.closest('a[href]')) closeFlyout('chosen')">
                                @include('filament.v2.frame-panel-'.$key.($key === 'projects' && $projectsV2 ? '-v2' : ''))
                            </div>
                        </section>
                    @endforeach
                </div>
                {{-- UX-03: the panel's edge sets its width (200 to 360 px, kept for each place): drag it, or ← → (Shift for 32
                     px; right to left they mirror), Home and End; a double click or Enter puts the usual width back, and let
                     go below 160 px the panel closes. Drawn while the panel shows, beside the page or as the flyout. --}}
                <div class="v2-panel-edge" role="separator" aria-orientation="vertical" tabindex="0" aria-controls="v2-panels"
                    aria-label="{{ $edges[$here] ?? $edges[$panels[0]] }}" x-bind:aria-label="edgeLabel()"
                    aria-valuemin="{{ $edge['min'] }}" aria-valuemax="{{ $edge['max'] }}" aria-valuenow="{{ $edge['usual'] }}" x-bind:aria-valuenow="width ?? edge.usual"
                    title="{{ __('Drag to resize. Double-click for the usual width.') }}"
                    x-on:pointerdown="edgeDown($event)" x-on:dblclick="setWidth(shown(), null)" x-on:keydown="edgeKeys($event)" data-panel-edge></div>
            @endif
        </div>
    </div>
    {{-- format-ignore-end --}}
    @include('filament.v2.object-menus', ['menus' => $this->objectMenus()])

    <x-filament-actions::modals />
</div>
