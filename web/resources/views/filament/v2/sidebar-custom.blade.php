{{--
    Customize the sidebar on the console's rail (sidebar_custom, docs/API.md "Customizing the sidebar", since 2.0.0-cg),
    as in the apps: right-click the rail › Customize sidebar…, or Settings › Appearance › Sidebar › Customize. Every
    item shows a handle and an eye: drag one (a line shows where it goes, the others make room), or from the keyboard
    Alt+↑ / Alt+↓ moves the item with focus and Space shows or hides it; the bar's Move up and Move down move the chosen
    one. Done, Esc or a press outside the rail and the bar saves once (Sidebar::saveSidebar), with Undo for 6 seconds;
    Reset asks first. Record stays first, Settings and the account last. elSidebarCustom (filament.v2.sidebar-custom-script)
    does it; resources/js/sidebar-core.cjs decides.
--}}
@php
    $customConfig = [
        'order' => $sidebar['order'], 'middle' => $sidebar['middle'], 'hidden' => $sidebar['more'],
        'names' => collect($sidebar['middle'])->mapWithKeys(fn (string $key): array => [$key => $places[$key]['label']])->all(),
        'words' => [
            'item' => __(':name, :state, :n of :total'), 'shown' => __('shown'), 'hidden' => __('hidden'),
            'moved' => __(':name moved to :n of :total'), 'shownNow' => __(':name shown'), 'hiddenNow' => __(':name hidden'),
            'up' => __('Move :name up'), 'down' => __('Move :name down'), 'upPlain' => __('Move up'), 'downPlain' => __('Move down'),
            'hint' => __('Space shows or hides it. Alt+↑ and Alt+↓ move it.'), 'locked' => __('always first'), 'bottom' => __('always at the bottom'),
        ],
    ];
@endphp
<script type="application/json" data-sidebar-config>@json($customConfig)</script>
<span class="v2-sb-drop" x-show="line !== null" x-cloak x-bind:style="line === null ? '' : 'inset-block-start: ' + line + 'px'" aria-hidden="true" data-sidebar-drop></span>
<template x-teleport="body">
    <div class="v2-sb-menu" role="menu" aria-label="{{ __('Sidebar') }}" x-show="menu !== null" x-cloak x-bind:style="menuAt()"
        x-on:keydown.escape.prevent.stop="closeMenu()" x-on:keydown="if (menu) menu.pointer = false" x-on:click.outside="menu = null"
        x-bind:data-pointer="menu?.pointer ? '' : null" data-sidebar-menu>
        <button type="button" role="menuitem" class="v2-sb-menu-item" x-on:click="start()" data-sidebar-start>
            <x-el.v2.icon name="settings" /><span>{{ __('Customize sidebar…') }}</span>
        </button>
    </div>
</template>
<template x-teleport="body">
    <div class="v2-sb-bar" role="toolbar" aria-label="{{ __('Customize sidebar') }}" x-show="on" x-cloak data-sidebar-bar>
        <span class="v2-sb-bar-title">{{ __('Customize sidebar') }}</span>
        <button type="button" class="v2-icon-btn" x-on:click="move(-1)" x-bind:disabled="! canMove(-1)" x-bind:aria-label="moveName(-1)" title="{{ __('Move up') }} (Alt+↑)" data-sidebar-up>
            <x-el.v2.icon name="arrow-up" />
        </button>
        <button type="button" class="v2-icon-btn" x-on:click="move(1)" x-bind:disabled="! canMove(1)" x-bind:aria-label="moveName(1)" title="{{ __('Move down') }} (Alt+↓)" data-sidebar-down>
            <x-el.v2.icon name="arrow-down" />
        </button>
        <span class="v2-sb-bar-line" aria-hidden="true"></span>
        <button type="button" class="v2-btn v2-btn-secondary" x-on:click="reset()" data-sidebar-reset>{{ __('Reset') }}</button>
        <button type="button" class="v2-btn v2-btn-primary" x-on:click="done()" data-sidebar-done>{{ __('Done') }}</button>
        <span class="v2-sr" role="status" x-text="said"></span>
    </div>
</template>
