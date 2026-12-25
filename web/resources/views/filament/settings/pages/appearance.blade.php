{{--
    Settings › Appearance: the theme (this browser), the sidebar, the density, 12- or 24-hour times, the Library as a
    list or a table and, in the new frame, the compact rail. Each is saved the moment it is chosen; a check says so beside it.
--}}
<x-el.section>
    <div class="el-set-row is-stacked" id="setting-appearance.theme" tabindex="-1" data-setting="appearance.theme"
        x-data="{ theme: localStorage.getItem('filament:theme:mode') || 'system', saved: false,
            pick(value) { this.theme = value; window.dispatchEvent(new CustomEvent('theme-changed', { detail: value })); this.saved = true; setTimeout(() => this.saved = false, 2000) } }"
        x-on:theme-changed.window="theme = $event.detail">
        <span class="el-set-text"><span class="el-set-title" id="el-pref-theme">{{ __('Theme') }}</span></span>
        <span class="el-set-control" style="align-items:center;gap:8px">
            <span class="el-set-saved" x-show="saved" x-cloak aria-hidden="true">@svg('heroicon-m-check')</span>
            <span class="el-segmented" role="radiogroup" aria-labelledby="el-pref-theme"{!! \App\Filament\Support\ConsoleV2::any() ? ' data-radio-keys' : '' !!}>
                @foreach (['system' => 'System', 'light' => 'Light', 'dark' => 'Dark'] as $value => $label)
                    <button type="button" role="radio" x-bind:aria-checked="theme === '{{ $value }}' ? 'true' : 'false'" x-bind:tabindex="theme === '{{ $value }}' ? 0 : -1"
                        x-on:click="pick('{{ $value }}')">{{ __($label) }}</button>
                @endforeach
            </span>
        </span>
    </div>
    @foreach ($rows as $key => [$id, $options])
        @php($entry = \App\Services\Accounts\SettingsRegistry::byId()[$id])
        <div class="el-set-row is-stacked" id="setting-{{ $id }}" tabindex="-1" data-setting="{{ $id }}" x-data="{ value: @js($prefs[$key]), saved: false,
                pick(v) { this.value = v; this.saved = false; $wire.setPreference('{{ $key }}', v).then((ok) => { this.saved = ok; setTimeout(() => this.saved = false, 2000) }) } }">
            <span class="el-set-text"><span class="el-set-title" id="el-pref-{{ $key }}">{{ __($entry['title']) }}</span></span>
            <span class="el-set-control" style="align-items:center;gap:8px">
                <span class="el-set-saved" x-show="saved" x-cloak aria-hidden="true">@svg('heroicon-m-check')</span>
                <span class="el-segmented" role="radiogroup" aria-labelledby="el-pref-{{ $key }}"{!! \App\Filament\Support\ConsoleV2::any() ? ' data-radio-keys' : '' !!}>
                    @foreach ($options as $value => $label)
                        <button type="button" role="radio" x-bind:aria-checked="value === '{{ $value }}' ? 'true' : 'false'" x-bind:tabindex="value === '{{ $value }}' ? 0 : -1"
                            x-on:click="pick('{{ $value }}')">{{ __($label) }}</button>
                    @endforeach
                </span>
            </span>
        </div>
    @endforeach
<?php if ($compactRail !== null): ?>
        {{-- The apps' Compact rail (icons only), in the three-level frame: saved and followed at once; the check says so.
             In plain PHP, so the classic page carries no block markers for it. --}}
        @php($railEntry = \App\Services\Accounts\SettingsRegistry::byId()['appearance.compact_rail'])
        <button type="button" class="el-set-row" id="setting-appearance.compact_rail" data-setting="appearance.compact_rail" role="switch"
            aria-checked="{{ $compactRail ? 'true' : 'false' }}" x-bind:aria-checked="on ? 'true' : 'false'"
            x-data="{ on: @js($compactRail), saved: false,
                flip() { const next = ! this.on; this.saved = false; $wire.setCompactRail(next).then((ok) => { if (ok) { this.on = next; this.saved = true; setTimeout(() => this.saved = false, 2000) } }) } }"
            x-on:click="flip()" data-compact-rail-switch>
            <span class="el-set-text"><span class="el-set-title">{{ __($railEntry['title']) }}</span><span class="el-set-sub">{{ __($railEntry['description']) }}</span></span>
            <span class="el-set-saved" x-show="saved" x-cloak aria-hidden="true">@svg('heroicon-m-check')</span>
            <span class="el-toggle" aria-hidden="true"></span>
        </button>
<?php endif; ?>
</x-el.section>
<?php if (($sidebarRail['sidebar'] ?? null) !== null): ?>
<?php
    // Plain PHP: this page also uses @php(...) on one line, which a @php block would swallow.
    $sb = $sidebarRail['sidebar'];
    $sbPlaces = collect($sidebarRail['places'])->keyBy('key');
    $sbTotal = count($sb['middle']);
    $sbLocked = fn (string $name, string $where): array => ['name' => $name, 'where' => $where];
?>
{{--
    Since 2.0.0-cg, the person's own sidebar (sidebar_custom), the same on their computers and the web: its items in
    their order, each with a handle (drag it), Move up and Move down and a switch (shown, or hidden in More); Record
    first and Settings and the account last, locked. Then names under icons, Customize on the sidebar and Reset. Each
    change is saved at once and the rail follows (Sidebar::sidebarChanged). In plain PHP, so the classic page carries
    no block markers for it.
--}}
<x-el.section :title="__('Sidebar')" setting="appearance.sidebar_items"
    :footer="__('The same on this computer, your other computers and the web. Hidden items stay in More at the bottom of the sidebar, and their shortcuts still work.')">
    @if (\App\Filament\Support\ConsoleV2Nav::upload() !== null)
        <div class="el-set-row el-sb-row is-locked">
            <span class="el-sb-lead" aria-hidden="true"><x-el.v2.icon name="lock" /></span>
            <span class="el-set-text"><span class="el-set-title">{{ __('Record') }}</span><span class="el-set-sub">{{ __('Always first') }}</span></span>
        </div>
    @endif
    <div role="list" aria-label="{{ __('Sidebar items') }}" class="el-sb-list" x-data="elSidebarList" data-sidebar-list>
        @foreach ($sb['middle'] as $i => $key)
            <?php $off = in_array($key, $sb['more'], true); $name = $sbPlaces[$key]['label']; ?>
            <div role="listitem" class="el-set-row el-sb-row" data-sidebar-row="{{ $key }}" wire:key="sb-row-{{ $key }}"
                aria-label="{{ __(':name, :state, :n of :total', ['name' => $name, 'state' => $off ? __('hidden') : __('shown'), 'n' => $i + 1, 'total' => $sbTotal]) }}">
                <span class="el-sb-grip" aria-hidden="true" data-sidebar-grip><x-el.v2.icon name="grip" /></span>
                <span class="el-sb-lead" aria-hidden="true"><x-el.v2.icon :name="$sbPlaces[$key]['icon']" /></span>
                <span class="el-set-text"><span class="el-set-title">{{ $name }}</span></span>
                <button type="button" class="el-sb-move" wire:click="sidebarMove('{{ $key }}', -1)" @disabled($i === 0)
                    aria-label="{{ __('Move :name up', ['name' => $name]) }}" title="{{ __('Move up') }}" data-move="up"><x-el.v2.icon name="arrow-up" /></button>
                <button type="button" class="el-sb-move" wire:click="sidebarMove('{{ $key }}', 1)" @disabled($i === $sbTotal - 1)
                    aria-label="{{ __('Move :name down', ['name' => $name]) }}" title="{{ __('Move down') }}" data-move="down"><x-el.v2.icon name="arrow-down" /></button>
                <button type="button" class="el-toggle" role="switch" aria-checked="{{ $off ? 'false' : 'true' }}" aria-label="{{ __('Show :name', ['name' => $name]) }}"
                    wire:click="sidebarShow('{{ $key }}', {{ $off ? 'true' : 'false' }})" data-sidebar-show="{{ $key }}"></button>
            </div>
        @endforeach
        <span class="el-sb-drop" x-show="line !== null" x-cloak x-bind:style="line === null ? '' : 'inset-block-start: ' + line + 'px'" aria-hidden="true"></span>
    </div>
    @foreach ([$sbLocked(__('Settings'), __('Always at the bottom')), $sbLocked(__('Account'), __('Always at the bottom'))] as $row)
        <div class="el-set-row el-sb-row is-locked">
            <span class="el-sb-lead" aria-hidden="true"><x-el.v2.icon name="lock" /></span>
            <span class="el-set-text"><span class="el-set-title">{{ $row['name'] }}</span><span class="el-set-sub">{{ $row['where'] }}</span></span>
        </div>
    @endforeach
</x-el.section>
<x-el.section>
    <button type="button" class="el-set-row" id="setting-appearance.sidebar_names" data-setting="appearance.sidebar_names" role="switch"
        aria-checked="{{ $sb['names'] ? 'true' : 'false' }}" wire:click="sidebarNames({{ $sb['names'] ? 'false' : 'true' }})" data-sidebar-names>
        <span class="el-set-text"><span class="el-set-title">{{ __('Show names under icons') }}</span><span class="el-set-sub">{{ __('Off: the sidebar shows its icons only. Point at an icon to see its name.') }}</span></span>
        <span class="el-toggle" aria-hidden="true"></span>
    </button>
    <div class="el-set-row" id="setting-appearance.sidebar_customize" tabindex="-1" data-setting="appearance.sidebar_customize">
        <span class="el-set-text"><span class="el-set-title">{{ __('Customize on the sidebar') }}</span><span class="el-set-sub">{{ __('Drag and hide items right on the sidebar, or right-click the sidebar.') }}</span></span>
        <button type="button" class="el-btn el-btn-outline" x-on:click="window.dispatchEvent(new CustomEvent('el-sidebar-customize'))" data-sidebar-customize>{{ __('Customize') }}</button>
    </div>
    <div class="el-set-row" id="setting-appearance.sidebar_reset" tabindex="-1" data-setting="appearance.sidebar_reset">
        <span class="el-set-text"><span class="el-set-title">{{ __('Reset the sidebar') }}</span><span class="el-set-sub">{{ $sb['is_default'] ? __('The sidebar is as it comes.') : __('The original order, with every item shown.') }}</span></span>
        <button type="button" class="el-btn el-btn-outline" wire:click="mountAction('resetSidebar')" @disabled($sb['is_default']) data-sidebar-reset-all>{{ __('Reset sidebar to default') }}</button>
    </div>
</x-el.section>
<?php endif; ?>
@if ($design['can_try'])
    {{-- Since 2.0.0-g: the design switch, from classic. --}}
    <x-el.section :footer="__('See the redesigned screens, here and in the apps. You can switch back to classic at any time.')">
        <button type="button" class="el-set-row" id="setting-appearance.design" wire:click="tryNewDesign" data-design-switch="v2">
            <span class="el-set-text"><span class="el-set-title">{{ __('Try the new design') }}</span></span>
            <span class="el-set-control" aria-hidden="true">@svg('heroicon-o-chevron-right', ['class' => 'el-set-chevron v2-icon-flip'])</span>
        </button>
    </x-el.section>
@elseif ($design['can_switch_back'])
    {{-- Since 2.0.0-a ("Switch back to classic"); 2.0.0-g: the design switch, from the new design. --}}
    <x-el.section :footer="__('Turns the redesigned screens off for you, here and in the apps. You can try them again at any time.')">
        <button type="button" class="el-set-row" id="setting-appearance.design" wire:click="switchBackToClassic" data-design-switch="classic">
            <span class="el-set-text"><span class="el-set-title">{{ __('Switch back to classic') }}</span></span>
            <span class="el-set-control" aria-hidden="true">@svg('heroicon-o-chevron-right', ['class' => 'el-set-chevron v2-icon-flip'])</span>
        </button>
    </x-el.section>
@endif
<p class="el-set-foot">{{ __('The theme is kept in this browser. The others follow your account.') }}</p>
<div class="el-btn-row"><button type="button" class="el-btn el-btn-text" wire:click="mountAction('resetPage'{!! $resetArguments !!})">{{ $resetLabel }}</button></div>
