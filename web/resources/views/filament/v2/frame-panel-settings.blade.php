{{--
    Settings' panel (docs/PLAN_NAV_3_LEVELS.md section 3): the search, then Transcription & language, Live & overlays,
    Privacy & data, Notifications, Appearance, Account & plan, Setup & health, Shortcuts, About & help (those this
    console has; Recording is the apps'). Two levels (UX-11): a group opens its page, with each of its pages as a section
    there, so a group shows no count of pages; Setup & health opens Devices, its pages being its tabs (DES-07). While
    something needs setting up its row ends in the rail's amber dot, said with its name ("Setup & health, needs setup");
    in plain PHP, as the rail's, so no row carries block markers for it.
--}}
<form method="get" action="{{ \App\Filament\Support\NavFrame::settingsUrl() }}" class="v2-panel-search" role="search">
    <x-el.v2.icon name="search" />
    <input type="search" name="q" value="{{ request()->routeIs('filament.app.auth.profile') ? (string) request()->query('q', '') : '' }}"
        placeholder="{{ __('Search settings') }}" aria-label="{{ __('Search settings') }}" autocomplete="off" spellcheck="false" data-panel-settings-search>
</form>
<ul class="v2-sb-sub" aria-label="{{ __('Settings') }}">
    @foreach (\App\Filament\Support\NavFrame::settingsGroups() as $group)
        <li>
            <a href="{{ $group['url'] }}" @class(['v2-sb-subitem', 'is-on' => $group['active']]) @if ($group['active']) aria-current="page" @endif data-settings-group="{{ $group['key'] }}"@if ($group['mark']) aria-label="{{ __(':name, needs setup', ['name' => $group['label']]) }}"@endif>
                <span class="v2-sb-label">{{ $group['label'] }}</span>
            <?php if ($group['mark']): ?><span class="v2-sb-mark" aria-hidden="true"></span><?php endif; ?></a>
        </li>
    @endforeach
</ul>
