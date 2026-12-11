{{--
    Settings' panel (docs/PLAN_NAV_3_LEVELS.md section 3): the search, then Transcription & language, Live & overlays,
    Privacy & data, Notifications, Appearance, Account & plan, Shortcuts, About & help (those this console has;
    Recording is the apps', and Setup & health is the rail's own). Two levels (UX-11): a group opens its page, with each
    of its pages as a section there, so a group shows no count of pages.
--}}
<form method="get" action="{{ \App\Filament\Support\NavFrame::settingsUrl() }}" class="v2-panel-search" role="search">
    <x-el.v2.icon name="search" />
    <input type="search" name="q" value="{{ request()->routeIs('filament.app.auth.profile') ? (string) request()->query('q', '') : '' }}"
        placeholder="{{ __('Search settings') }}" aria-label="{{ __('Search settings') }}" autocomplete="off" spellcheck="false" data-panel-settings-search>
</form>
<ul class="v2-sb-sub" aria-label="{{ __('Settings') }}">
    @foreach (\App\Filament\Support\NavFrame::settingsGroups() as $group)
        <li>
            <a href="{{ $group['url'] }}" @class(['v2-sb-subitem', 'is-on' => $group['active']]) @if ($group['active']) aria-current="page" @endif data-settings-group="{{ $group['key'] }}">
                <span class="v2-sb-label">{{ $group['label'] }}</span>
            </a>
        </li>
    @endforeach
</ul>
