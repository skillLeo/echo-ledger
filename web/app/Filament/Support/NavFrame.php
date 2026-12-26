<?php

declare(strict_types=1);

namespace App\Filament\Support;

use App\Filament\Auth\EditProfile;
use App\Filament\Pages\Activity;
use App\Filament\Pages\Ask;
use App\Filament\Pages\Dashboard;
use App\Filament\Pages\GetTheApps;
use App\Filament\Pages\Help;
use App\Filament\Pages\Live;
use App\Filament\Pages\LiveAssist\AssistPreps;
use App\Filament\Pages\LiveAssist\AssistSessions;
use App\Filament\Pages\LiveAssist\AssistSettings;
use App\Filament\Resources\CaptureSessions\CaptureSessionResource;
use App\Filament\Resources\Clients\ClientResource;
use App\Filament\Resources\Devices\Pages\ListDevices;
use App\Filament\Widgets\OnboardingChecklistWidget;
use App\Models\User;
use App\Services\Accounts\SettingsRegistry;
use App\Services\InterfaceFlags;
use App\Services\Library\LibraryFacets;
use App\Services\OnboardingChecklist;
use App\Services\Sidebar\SidebarLayout;
use App\Services\Workspaces\ConsoleAccess;
use App\Services\Workspaces\CurrentWorkspace;
use App\Support\AssistName;

/**
 * The console's three levels of navigation (docs/PLAN_NAV_3_LEVELS.md, the desktop's layout on the web): the rail of
 * places (Library, Projects, Assistant, Ask, Activity; at its foot Help, Settings and the avatar), each place's panel of
 * views and collections, and the page's own tabs. Settings has two levels (UX-11): the panel's groups, then the group's
 * page. Setup & health is one of Settings' groups (DES-07, as on the desktop), and Settings carries its dot when
 * something needs setting up. Under ui_v2.shell with ui_v2.library (ConsoleV2::frame()); the earlier sidebar stays
 * otherwise.
 */
final class NavFrame
{
    /** The rail's places in order, ⌘1…⌘6 (Settings, at the rail's foot, is the sixth). */
    public const PLACES = ['library', 'projects', 'live', 'ask', 'activity', 'settings'];

    /** The pages of each place, by route name. */
    private const ROUTES = [
        'library' => ['filament.app.resources.sessions.*', 'filament.app.pages.shared-with-me', 'filament.app.pages.shared-by-me', 'filament.app.pages.shares', 'filament.app.pages.request-links', 'filament.app.pages.submissions',
            'filament.app.pages.recently-deleted', 'filament.app.pages.search', 'filament.app.pages.upload'],
        'projects' => ['filament.app.resources.clients.*', ...PeoplePages::ROUTES],
        'live' => ['filament.app.pages.live', 'filament.app.pages.live-assist.*'],
        'ask' => ['filament.app.pages.ask'],
        'activity' => ['filament.app.pages.activity'],
        'settings' => ['filament.app.auth.profile', 'filament.app.pages.upgrade*', 'filament.app.pages.security', 'filament.app.pages.usage',
            'filament.app.pages.workspace', 'filament.app.pages.help', 'filament.app.pages.live-assist.settings',
            'filament.app.resources.devices.*', 'filament.app.pages.get-the-apps'],
    ];

    /**
     * Setup & health's pages, its tabs: one of Settings' groups (DES-07), whose pages stay pages of their own with
     * these tabs rather than sections of the group's page. Devices is a settings page by address (profile/devices), Get
     * the apps its own.
     */
    public const SETUP_PAGES = ['devices', '@get-the-apps'];

    /**
     * UX-03: the place's panel's width, set from its edge (filament.v2.frame): 200 to 360 px, 260 usually (the
     * stylesheet's), closed when let go below 160 px. Kept in this browser for each place (frame-core memoryKey).
     */
    public const PANEL_WIDTH = ['min' => 200, 'max' => 360, 'close' => 160, 'usual' => 260];

    /** UX-02 (v21_panel_flyout): the panel's usual width then, docked from 1200 px. */
    public const PANEL_USUAL_FLYOUTS = 240;

    /** UX-03: the Library's filters the same way: 280 to 420 px, 320 usually, closed when let go below 160 px. */
    public const FILTERS_WIDTH = ['min' => 280, 'max' => 420, 'close' => 160, 'usual' => 320];

    /**
     * Settings' groups as the panel lists them (plan section 3), each with the settings pages the web has, in the order
     * the group's page shows them as its sections (two levels, UX-11). Recording holds the account's part of Calls &
     * meetings (its microphone, screen and voice are each app's own). Setup & health's pages are its tabs (SETUP_PAGES),
     * never sections of one page.
     */
    public const SETTINGS_GROUPS = [
        'recording' => ['Recording', ['calls']],
        'transcription' => ['Transcription & language', ['language', 'transcription-key']],
        'live' => ['Live & overlays', ['@assist-settings']],
        'privacy' => ['Privacy & data', ['privacy']],
        // STO-C: Storage is its own group, as WhatsApp's "Storage and data", with its drive and its live line.
        'storage' => ['Storage', ['storage']],
        // labels_v2: the person's labels, after Storage as in the apps.
        'labels' => ['Labels', ['labels']],
        'notifications' => ['Notifications', ['notifications']],
        'appearance' => ['Appearance', ['appearance']],
        'account' => ['Account & plan', ['profile', 'plan', 'security', 'workspace']],
        'setup' => ['Setup & health', self::SETUP_PAGES],
        'shortcuts' => ['Shortcuts', ['shortcuts']],
        'about' => ['About & help', ['help']],
    ];

    /**
     * Each group's icon in the panel, the desktop's for the same group (desktop/src/v2/settings/groups.ts): one line
     * family, as WhatsApp's settings, so the Storage row's drive (STO-C) sits among its own.
     */
    public const SETTINGS_ICONS = [
        'recording' => 'record', 'transcription' => 'transcript', 'live' => 'captions', 'privacy' => 'shield', 'storage' => 'hard-drive', 'labels' => 'label', 'notifications' => 'bell',
        'appearance' => 'palette', 'account' => 'user', 'setup' => 'monitor-check', 'shortcuts' => 'keyboard', 'about' => 'help',
    ];

    /** The place the page belongs to (null on Home, which the logo opens; Settings for Setup & health's pages too). */
    public static function place(): ?string
    {
        $route = request()->route()?->getName();
        if ($route === null) {
            return null;
        }
        // Call Assistant's settings are Live & overlays in Settings.
        if (request()->routeIs('filament.app.pages.live-assist.settings')) {
            return 'settings';
        }
        foreach (self::ROUTES as $place => $routes) {
            if (request()->routeIs($routes)) {
                return $place;
            }
        }

        return null;
    }

    /**
     * The rail: each place with its label, icon, home, badge, shortcut, dot and whether you are in it; a place this
     * console can't open shows with its reason (as the sidebar did). Settings has the dot while something needs setting
     * up (DES-07: Setup & health is in Settings).
     *
     * With the person's own sidebar (sidebar_custom, 2.0.0-cg) `sidebar` says how they keep it: the items in their
     * order (Help among them), the hidden ones (in More), names under icons or not, and what is new to them.
     *
     * @return array{places: list<array<string, mixed>>, here: string|null, sidebar: array{middle: list<string>, shown: list<string>, more: list<string>, order: list<string>, hidden: list<string>, names: bool, new: list<string>, is_default: bool}|null}
     */
    public static function rail(): array
    {
        $here = self::place();
        $modules = collect(ConsoleV2Nav::modules())->keyBy('key');
        $user = auth()->user();
        $needs = $user instanceof User && CurrentWorkspace::id() !== null && CaptureSessionResource::canAccess()
            ? app(LibraryFacets::class)->needsYou((int) CurrentWorkspace::id(), $user->id)['count'] : 0;
        $activity = ConsoleV2Nav::activity();
        $places = [];
        foreach (self::PLACES as $i => $key) {
            $module = $key === 'activity' ? ($activity !== null ? ['label' => $activity['label'], 'icon' => 'bell', 'url' => $activity['url'], 'reason' => null] : null) : $modules->get($key);
            if ($module === null) {
                continue;
            }
            $badge = match ($key) {
                'library' => $needs > 0 ? (string) min(99, $needs) : null,
                'activity' => $activity['badge'] ?? null,
                default => null,
            };
            $places[] = ['key' => $key, 'label' => (string) $module['label'], 'short' => (string) ($module['short'] ?? $module['label']), 'icon' => (string) $module['icon'], 'url' => $module['url'], 'reason' => $module['reason'] ?? null,
                'badge' => $badge, 'shortcut' => $i + 1, 'active' => $here === $key,
                'dot' => $key === 'settings' && self::needsSetup() && self::setupTabs() !== []];
        }

        $layout = self::sidebar();
        if ($layout === null) {
            return ['places' => $places, 'here' => $here, 'sidebar' => null];
        }
        if (Help::canAccess()) {
            $places[] = ['key' => 'help', 'label' => __('Help'), 'icon' => 'help', 'url' => Help::getUrl(), 'reason' => null, 'badge' => null, 'shortcut' => null,
                'active' => false, 'dot' => false];
        }
        // What this console draws, in the person's order (an item it has but the order lacks is put back by the server).
        $drawn = array_values(array_intersect($layout['order'], array_column($places, 'key')));
        $middle = array_values(array_diff($drawn, SidebarLayout::LOCKED));
        $hidden = array_values(array_intersect($middle, $layout['hidden']));

        return ['places' => $places, 'here' => $here, 'sidebar' => [
            'middle' => $middle, 'shown' => array_values(array_diff($middle, $hidden)), 'more' => $hidden, 'order' => $layout['order'], 'hidden' => $layout['hidden'],
            'names' => $layout['names'], 'new' => array_values(array_intersect($layout['new'], $middle)), 'is_default' => $layout['is_default'],
        ]];
    }

    /**
     * The person's own sidebar (sidebar_custom, 2.0.0-cg), read once per request: null while the flag is off for them.
     * The place they are in is no longer new to them (its dot goes, on every device: one change, as the apps send it).
     *
     * @return array{order: list<string>, hidden: list<string>, names: bool, seen: list<string>, new: list<string>, phone_tabs: list<string>, is_default: bool, version: int, updated_at: string|null, default: array<string, mixed>}|null
     */
    public static function sidebar(): ?array
    {
        $user = auth()->user();
        if (! $user instanceof User) {
            return null;
        }
        $key = 'el.nav.sidebar.'.$user->id;
        if (request()->attributes->has($key)) {
            /** @var array{order: list<string>, hidden: list<string>, names: bool, seen: list<string>, new: list<string>, phone_tabs: list<string>, is_default: bool, version: int, updated_at: string|null, default: array<string, mixed>}|null */
            return request()->attributes->get($key);
        }
        $workspace = CurrentWorkspace::id();
        $layout = null;
        if (app(InterfaceFlags::class)->active(InterfaceFlags::SIDEBAR_CUSTOM, $user, $workspace)) {
            $sidebar = app(SidebarLayout::class);
            $layout = $sidebar->payload($user, $workspace);
            $here = self::place();
            if ($here !== null && in_array($here, $layout['new'], true)) {
                $sidebar->update($user, $workspace, ['seen' => [$here]]);
                $layout = $sidebar->payload($user, $workspace);
            }
        }
        request()->attributes->set($key, $layout);

        return $layout;
    }

    /** Forget the person's sidebar read for this request (after a change from the console, so the rail is drawn anew). */
    public static function forgetSidebar(): void
    {
        $user = auth()->user();
        if ($user instanceof User) {
            request()->attributes->remove('el.nav.sidebar.'.$user->id);
        }
    }

    /**
     * Whether setting up has a step open (Home's checklist shows then): the dot on Settings and on its Setup & health.
     */
    public static function needsSetup(): bool
    {
        return self::setupChecklist()['open'];
    }

    /**
     * The setup steps still open while Settings carries its dot (DES-07), each with where it is done, as Home's checklist
     * has them: Setup & health lists them under its tabs, so the dot always leads to what clears it, Devices or not.
     *
     * @return list<array{id: string, title: string, url: string}>
     */
    public static function setupOpenSteps(): array
    {
        return self::setupChecklist()['steps'];
    }

    /**
     * Home's checklist as Settings shows it, read once per request for the person (its steps' status included): the
     * rail, the panel and the page each ask.
     *
     * @return array{open: bool, steps: list<array{id: string, title: string, url: string}>}
     */
    private static function setupChecklist(): array
    {
        $user = auth()->user();
        if (! $user instanceof User) {
            return ['open' => false, 'steps' => []];
        }
        $key = 'el.nav.setup.'.$user->id;
        $cached = request()->attributes->get($key);
        if (is_array($cached)) {
            /** @var array{open: bool, steps: list<array{id: string, title: string, url: string}>} $cached */
            return $cached;
        }
        $status = app(OnboardingChecklist::class)->shownStatus($user);
        $steps = [];
        foreach ($status === null ? [] : OnboardingChecklistWidget::stepsFor($user, $status) as $step) {
            if (! $step['done']) {
                $steps[] = ['id' => $step['id'], 'title' => $step['title'], 'url' => $step['url']];
            }
        }
        $checklist = ['open' => $status !== null, 'steps' => $steps];
        request()->attributes->set($key, $checklist);

        return $checklist;
    }

    /** Reads the checklist again in this request, once it has changed (dismissed from Setup & health). */
    public static function forgetSetup(): void
    {
        $user = auth()->user();
        if ($user instanceof User) {
            request()->attributes->remove('el.nav.setup.'.$user->id);
        }
    }

    /** Setup & health's own words for search (DES-07), on its pages' entries: the group's name, in English and Urdu. */
    public const SETUP_WORDS = ['keywords' => ['setup', 'set up', 'health', 'setup & health'], 'ru' => ['setup', 'sehat'], 'ur' => ['سیٹ اپ', 'صحت', 'سیٹ اپ اور صحت']];

    /**
     * A Settings entry as the new frame searches it: Setup & health's pages (Devices, and Get the apps on Help) are found
     * by the group's name too, as they are its tabs there. Classic has no Setup & health and gets the entry as it is.
     *
     * @param  array<string, mixed>  $entry
     * @return array<string, mixed>
     */
    public static function withSetupWords(array $entry): array
    {
        if (! in_array($entry['id'] ?? null, ['devices', 'help.apps'], true) || ! ConsoleV2::frame()) {
            return $entry;
        }
        foreach (self::SETUP_WORDS as $key => $words) {
            $entry[$key] = [...(array) ($entry[$key] ?? []), ...$words];
        }

        return $entry;
    }

    /** Setup & health's title, over its tabs on each of its pages (DES-07, the desktop's; UX-11: a group's page is titled by its group). */
    public static function setupTitle(): string
    {
        return __(self::SETTINGS_GROUPS['setup'][0]);
    }

    /** Whether the Settings page [$subpage] is one of Setup & health's tabs in the new frame (Devices). */
    public static function isSetupPage(string $subpage): bool
    {
        return ConsoleV2::frame() && in_array($subpage, self::SETUP_PAGES, true);
    }

    /**
     * Setup & health's pages as its tabs: Devices (signed in here and on your phone and computers) and Get the apps.
     * The open one is worked out from [$page], the page being drawn, as a Livewire update (Sign in a device, the
     * pairing poll, the table's sorting and paging) has no address of its own; with none, from the address (the frame).
     *
     * @return list<array{key: string, label: string, url: string, active: bool}>
     */
    public static function setupTabs(mixed $page = null): array
    {
        $context = SettingsContext::current();
        if ($context === null) {
            return [];
        }
        // The tabs are read once per request for the person: the rail's dot, the panel's group and the page each ask.
        $key = 'el.nav.setup-tabs.'.$context->user->id;
        $tabs = request()->attributes->get($key);
        if (! is_array($tabs)) {
            $tabs = [];
            foreach (self::SETUP_PAGES as $slug) {
                $item = $slug === '@get-the-apps' ? ['label' => __('Get the apps'), 'url' => GetTheApps::getUrl()] : self::settingsPage($context, $slug, null);
                if ($item !== null) {
                    $tabs[] = ['key' => ltrim($slug, '@'), 'label' => $item['label'], 'url' => $item['url']];
                }
            }
            request()->attributes->set($key, $tabs);
        }
        /** @var list<array{key: string, label: string, url: string}> $tabs */
        $on = self::setupTabOf($page);

        return array_map(fn (array $tab): array => [...$tab, 'active' => $tab['key'] === $on], $tabs);
    }

    /** Which of Setup & health's tabs [$page] is (null for none); with no page, the address's. */
    private static function setupTabOf(mixed $page): ?string
    {
        if ($page !== null) {
            return match (true) {
                $page instanceof GetTheApps => 'get-the-apps',
                $page instanceof ListDevices => 'devices',
                $page instanceof EditProfile => in_array($page->subpage, self::SETUP_PAGES, true) ? $page->subpage : null,
                default => null,
            };
        }
        if (request()->route()?->getName() === null) {
            return null;
        }

        return match (true) {
            request()->routeIs('filament.app.pages.get-the-apps') => 'get-the-apps',
            request()->routeIs('filament.app.resources.devices.*') => 'devices',
            request()->routeIs('filament.app.auth.profile') && in_array((string) (request()->route('subpage') ?? ''), self::SETUP_PAGES, true) => (string) request()->route('subpage'),
            default => null,
        };
    }

    /**
     * The name this browser keeps the places' memory under (frame-core memoryKey): opaque, one person in one workspace,
     * so where someone left a place never shows to someone else signing in here.
     */
    public static function memoryScope(): string
    {
        $key = (string) config('app.key');
        $person = substr(hash_hmac('sha256', 'nav-person|'.(int) auth()->id(), $key), 0, 12);
        $workspace = substr(hash_hmac('sha256', 'nav-workspace|'.(int) CurrentWorkspace::id(), $key), 0, 8);

        return $person.'.'.$workspace;
    }

    /**
     * The place's panel's edge (UX-03): its least, most, closing and usual widths, for the frame and its script. With
     * v21_panel_flyout (UX-02) the panel is 240 wide usually, as the stylesheet then draws it.
     *
     * @return array{min: int, max: int, close: int, usual: int}
     */
    public static function panelEdge(): array
    {
        return ConsoleV2::panelFlyout() ? [...self::PANEL_WIDTH, 'usual' => self::PANEL_USUAL_FLYOUTS] : self::PANEL_WIDTH;
    }

    /**
     * Settings' groups the person can open: key, label, where it opens (its first page), its pages, whether you are in
     * it, its mark (Setup & health's dot while something needs setting up, as on the rail's Settings) and its icon.
     * Storage (STO-C) has its live line too, with the line's colour (StorageSettings::line()).
     *
     * @return list<array{key: string, label: string, url: string, active: bool, mark: bool, pages: list<array{label: string, url: string, active: bool}>, icon: string, note: string|null, tone: string|null}>
     */
    public static function settingsGroups(): array
    {
        $context = SettingsContext::current();
        if ($context === null) {
            return [];
        }
        $subpage = request()->routeIs('filament.app.auth.profile') ? (string) (request()->route('subpage') ?? '') : null;
        $routes = request()->route()?->getName() !== null;
        $groups = [];
        foreach (self::SETTINGS_GROUPS as $key => [$label, $pages]) {
            $items = [];
            if ($key === 'setup') {
                // Setup & health (DES-07): its tabs, so it opens on the first (Devices).
                foreach (self::setupTabs() as $tab) {
                    $items[] = ['label' => $tab['label'], 'url' => $tab['url'], 'active' => $tab['active']];
                }
            } else {
                foreach ($pages as $page) {
                    $item = match ($page) {
                        '@assist-settings' => AssistSettings::canAccess() ? ['label' => AssistName::t('Call Assistant'), 'url' => AssistSettings::getUrl(),
                            'active' => $routes && request()->routeIs('filament.app.pages.live-assist.settings')] : null,
                        default => self::settingsPage($context, $page, $subpage),
                    };
                    if ($item !== null) {
                        $items[] = $item;
                    }
                }
            }
            if ($items === []) {
                continue;
            }
            $active = collect($items)->contains('active', true) || ($key === 'account' && $routes && request()->routeIs(['filament.app.pages.upgrade*', 'filament.app.pages.security', 'filament.app.pages.usage', 'filament.app.pages.workspace']))
                || ($key === 'about' && $routes && request()->routeIs('filament.app.pages.help'));
            $storage = $key === 'storage' ? StorageSettings::line($context) : null;
            $groups[] = ['key' => $key, 'label' => __($label), 'url' => $items[0]['url'], 'active' => $active, 'mark' => $key === 'setup' && self::needsSetup(), 'pages' => $items,
                'icon' => self::SETTINGS_ICONS[$key], 'note' => $storage['text'] ?? null, 'tone' => $storage['tone'] ?? null];
        }

        return $groups;
    }

    /** @return array{label: string, url: string, active: bool}|null */
    private static function settingsPage(SettingsContext $context, string $page, ?string $subpage): ?array
    {
        $entry = SettingsRegistry::byId()[SettingsRegistry::PAGES[$page] ?? ''] ?? null;
        if ($entry === null || ! $context->available($entry)) {
            return null;
        }

        return ['label' => __(SettingsRegistry::titleOf($entry)), 'url' => $context->url($entry), 'active' => $subpage === $page];
    }

    /**
     * The settings group a page of Settings is in, with the group's pages this person has, in the group's order: the
     * group's page shows each as a section (two levels, UX-11). Null for a page in no such group: Setup & health's
     * (Devices) keep their own pages, with its tabs. Call Assistant's settings are a page of their own, not a section.
     *
     * @return array{key: string, name: string, label: string, pages: list<string>}|null
     */
    public static function settingsGroupOf(string $page): ?array
    {
        $context = SettingsContext::current();
        if ($context === null) {
            return null;
        }
        foreach (self::SETTINGS_GROUPS as $key => [$label, $pages]) {
            if ($key === 'setup' || ! in_array($page, $pages, true)) {
                continue;
            }
            $own = array_values(array_filter($pages, function (string $slug) use ($context): bool {
                $entry = SettingsRegistry::byId()[SettingsRegistry::PAGES[$slug] ?? ''] ?? null;

                return $entry !== null && $context->available($entry);
            }));

            return ['key' => $key, 'name' => $label, 'label' => __($label), 'pages' => $own];
        }

        return null;
    }

    /**
     * Projects' panel: All projects, Pinned, Recent, + New project, then the projects as a tree with their counts, and
     * Archived (UX-09) last, open while the page shown is one of its projects or the projects list's Archived view.
     *
     * @return array{views: list<array<string, mixed>>, create: string|null, projects: list<array<string, mixed>>, archived: list<array<string, mixed>>, archivedOpen: bool}
     */
    public static function projectsPanel(): array
    {
        if (! ClientResource::canAccess()) {
            return ['views' => [], 'create' => null, 'projects' => [], 'archived' => [], 'archivedOpen' => false];
        }
        $routes = request()->route()?->getName() !== null;
        $onList = $routes && request()->routeIs('filament.app.resources.clients.index');
        $view = $onList ? (string) request()->query('show', '') : null;
        $index = ClientResource::getUrl('index');
        $views = [];
        foreach (['' => __('All projects'), 'pinned' => __('Pinned'), 'recent' => __('Recent')] as $key => $label) {
            $views[] = ['key' => $key === '' ? 'all' : $key, 'label' => $label, 'url' => $key === '' ? $index : $index.'?show='.$key, 'active' => $view === $key];
        }
        $readOnly = ConsoleAccess::readOnly();

        // UX-09: the archived projects, folded last (as on the desktop).
        $archived = ConsoleV2Nav::projects(500, archived: true);

        return ['views' => $views, 'create' => ! $readOnly && ClientResource::canCreate() ? ClientResource::getUrl('create') : null, 'projects' => ConsoleV2Nav::projects(500),
            'archived' => $archived, 'archivedOpen' => $view === 'archived' || in_array(true, array_column($archived, 'active'), true)];
    }

    /**
     * Live's panel: recording calls (in the apps), Call Assistant (Upcoming, Past reports, Practice) where the person has
     * it, and the apps' live tools (Live Translate, Dictation, Captions), each on the Live page.
     *
     * @return list<array{title: string, items: list<array<string, mixed>>}>
     */
    public static function livePanel(): array
    {
        if (! Live::canAccess()) {
            return [];
        }
        $routes = request()->route()?->getName() !== null;
        $onLive = $routes && request()->routeIs('filament.app.pages.live');
        $live = Live::getUrl();
        $groups = [['title' => __('Record'), 'items' => [
            ['key' => 'calls', 'label' => __('Call recording'), 'icon' => 'phone', 'url' => $live.'#record', 'note' => __('In the apps'), 'active' => $onLive],
        ]]];
        if (AssistSessions::canAccess()) {
            // The Show filter from the address, only as a word (?filters[kind][value][]=x is a list: nothing chosen).
            $filters = $routes && request()->routeIs('filament.app.pages.live-assist.sessions') ? request()->query('filters') : null;
            $value = is_array($filters) && is_array($filters['kind'] ?? null) ? ($filters['kind']['value'] ?? null) : null;
            $kind = is_string($value) ? $value : null;
            $groups[] = ['title' => AssistName::t('Call Assistant'), 'items' => [
                ['key' => 'upcoming', 'label' => __('Upcoming'), 'icon' => 'clock', 'url' => AssistPreps::getUrl(), 'active' => $routes && request()->routeIs('filament.app.pages.live-assist.preps')],
                ['key' => 'reports', 'label' => __('Past reports'), 'icon' => 'transcript', 'url' => self::assistSessionsUrl('call'), 'active' => $kind === 'call'],
                ['key' => 'practice', 'label' => __('Practice'), 'icon' => 'mic', 'url' => self::assistSessionsUrl('practice'), 'active' => $kind === 'practice'],
            ]];
        }
        $groups[] = ['title' => __('Tools'), 'items' => [
            ['key' => 'translate', 'label' => __('Live Translate'), 'icon' => 'globe', 'url' => $live.'#translate', 'note' => null, 'active' => false],
            ['key' => 'dictation', 'label' => __('Dictation'), 'icon' => 'mic', 'url' => $live.'#dictation', 'note' => null, 'active' => false],
            ['key' => 'captions', 'label' => __('Captions'), 'icon' => 'captions', 'url' => $live.'#captions', 'note' => null, 'active' => false],
        ]];

        return $groups;
    }

    /** Call Assistant's sessions with one kind shown: past reports of calls, or Practice. */
    public static function assistSessionsUrl(string $kind): string
    {
        return AssistSessions::getUrl().'?'.http_build_query(['filters' => ['kind' => ['value' => $kind]]]);
    }

    /**
     * Ask's panel: + New question only. The web keeps no list of earlier questions (each answer is on the page that
     * asked it), and which project to ask about is the page's own picker, so the panel doesn't list the projects again.
     *
     * @return array{new: string|null}
     */
    public static function askPanel(): array
    {
        return ['new' => Ask::canAccess() ? Ask::getUrl() : null];
    }

    /**
     * Activity's panel: All, Needs you (with its count, strong) and Done.
     *
     * @return list<array<string, mixed>>
     */
    public static function activityPanel(): array
    {
        $activity = ConsoleV2Nav::activity();
        if ($activity === null) {
            return [];
        }
        $view = request()->routeIs('filament.app.pages.activity') ? (string) request()->query('show', '') : null;
        $items = [];
        foreach (['' => [__('All'), 'bell'], 'needs_you' => [__('Needs you'), 'alert'], 'done' => [__('Done'), 'check']] as $key => [$label, $icon]) {
            $items[] = ['key' => $key === '' ? 'all' : $key, 'label' => $label, 'icon' => $icon, 'url' => $key === '' ? $activity['url'] : $activity['url'].'?show='.$key,
                'count' => $key === 'needs_you' ? (int) ($activity['badge'] ?? 0) : 0, 'strong' => $key === 'needs_you', 'active' => $view === $key];
        }

        return $items;
    }

    /** Where the logo goes: Home. */
    public static function homeUrl(): string
    {
        return Dashboard::getUrl();
    }

    /** Settings' home. */
    public static function settingsUrl(): string
    {
        return EditProfile::settingsUrl();
    }
}
