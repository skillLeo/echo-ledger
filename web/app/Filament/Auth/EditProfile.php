<?php

declare(strict_types=1);

namespace App\Filament\Auth;

use App\Filament\Auth\Settings\ManagesAccountPages;
use App\Filament\Auth\Settings\ManagesAppPages;
use App\Filament\Auth\Settings\ManagesCallsPage;
use App\Filament\Auth\Settings\ManagesPlanPage;
use App\Filament\Auth\Settings\ManagesSecurityPages;
use App\Filament\Concerns\DismissesSetupChecklist;
use App\Filament\Concerns\WatchesPairing;
use App\Filament\Pages\WorkspaceSettings;
use App\Filament\Support\ConsoleV2;
use App\Filament\Support\NavFrame;
use App\Filament\Support\Notice as Notification;
use App\Filament\Support\SettingsContext;
use App\Models\User;
use App\Services\Accounts\SettingsIndex;
use App\Services\Accounts\SettingsRegistry;
use Filament\Actions\Action;
use Filament\Auth\Pages\EditProfile as BaseEditProfile;
use Filament\Facades\Filament;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Filament\Support\Enums\Width;
use Livewire\Attributes\Locked;

/**
 * Settings (the account page since v1.5, Settings since v1.7) at /app/settings/{page}: on the left the search and the
 * sections (Transcription, App, Account, Support, then Sign out), on the right the page that is open. With nothing
 * open, the Overview: who you are (the profile card), what needs you (one state row) and this month's use. Narrower
 * than 760 px it is a list and then the page, as on the phone. Every row comes from SettingsRegistry, so search finds
 * each one and opens the page on it (?highlight=). The route keeps its name (filament.app.auth.profile); /app/profile
 * and /app/security redirect here.
 *
 * With the three-level frame Settings has two levels (UX-11, DES-05): the panel holds the search and the groups, and
 * a page's address opens its group's page, each of the group's pages a titled section of it. An address of a page
 * that isn't the group's first opens the same page at that page's section, so older links still land.
 */
class EditProfile extends BaseEditProfile
{
    use DismissesSetupChecklist;
    use ManagesAccountPages;
    use ManagesAppPages;
    use ManagesCallsPage;
    use ManagesPlanPage;
    use ManagesSecurityPages;
    use WatchesPairing;

    protected static ?string $slug = 'settings/{subpage?}';

    protected string $view = 'filament.settings.page';

    /** The open page ('' = the Overview). */
    #[Locked]
    public string $subpage = '';

    /** What the Settings search box holds. */
    public string $settingsQuery = '';

    /** The address of a Settings page, scrolled to [$highlight] (a registry id). */
    public static function settingsUrl(?string $page = null, ?string $highlight = null): string
    {
        $url = route('filament.app.auth.profile', array_filter(['subpage' => $page]));

        return $highlight !== null ? $url.'?highlight='.rawurlencode($highlight) : $url;
    }

    public function mount(?string $subpage = null): void
    {
        $subpage = (string) $subpage;
        if ($subpage !== '') {
            $context = SettingsContext::current();
            $root = SettingsRegistry::byId()[SettingsRegistry::PAGES[$subpage] ?? ''] ?? null;
            abort_if($root === null || $context === null || ! $context->available($root), 404);
            if ($subpage === 'workspace') {
                $this->redirect(WorkspaceSettings::getUrl(panel: 'app'));

                return;
            }
        }
        $this->subpage = $subpage;
        // With the three levels the search is in Settings' panel, which opens this page with its words (?q=).
        if (ConsoleV2::frame() && is_string($query = request()->query('q')) && trim($query) !== '') {
            $this->settingsQuery = mb_substr(trim($query), 0, 100);
        }
        parent::mount();
        $status = session()->pull('google.status');
        if (is_string($status)) {
            Notification::make()->title($status)->info()->send();
        }
    }

    public function getTitle(): string
    {
        // A group's page is titled by its group, as the panel names it; Setup & health's too, over its tabs (DES-07).
        $group = $this->settingsGroup();
        if ($group !== null) {
            return $group['label'];
        }
        if (NavFrame::isSetupPage($this->subpage)) {
            return NavFrame::setupTitle();
        }

        // In the console's language under the new frame (English reads exactly as before).
        return __($this->subpage === '' ? 'Settings' : SettingsRegistry::pageTitle($this->subpage));
    }

    /**
     * The open page's settings group under the three-level frame, with the pages it shows as sections; null on the
     * classic console, on the Overview and on a page in no group (Devices).
     *
     * @return array{key: string, name: string, label: string, pages: list<string>}|null
     */
    public function settingsGroup(): ?array
    {
        if ($this->subpage === '' || ! ConsoleV2::frame()) {
            return null;
        }
        $key = 'el.settings.group.'.$this->subpage;
        if (! request()->attributes->has($key)) {
            $group = NavFrame::settingsGroupOf($this->subpage);
            request()->attributes->set($key, $group !== null && in_array($this->subpage, $group['pages'], true) ? $group : null);
        }
        /** @var array{key: string, name: string, label: string, pages: list<string>}|null $group */
        $group = request()->attributes->get($key);

        return $group;
    }

    /** The section a group's page opens at: the page asked for, unless it is the group's first (the page's top). */
    public function openPart(): ?string
    {
        $group = $this->settingsGroup();

        return $group !== null && count($group['pages']) > 1 && $group['pages'][0] !== $this->subpage ? $this->subpage : null;
    }

    /** The page draws its own title in the content column. */
    public function getHeading(): string
    {
        return '';
    }

    public function getMaxContentWidth(): Width
    {
        return Width::Full;
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components($this->subpage === '' ? [] : $this->pageComponents());
    }

    /** @return list<Component> */
    private function pageComponents(): array
    {
        $group = $this->settingsGroup();
        if ($group === null) {
            return $this->partComponents($this->subpage, false);
        }
        // Each of the group's pages a section, titled by its page when there are several (DES-05). The page named as its
        // group (Privacy & data) isn't titled twice, nor Workspace, whose one row says its name.
        $several = count($group['pages']) > 1;

        return array_map(function (string $page) use ($group, $several): Component {
            $titled = $several && $page !== 'workspace' && SettingsRegistry::pageTitle($page) !== $group['name'];

            return View::make('filament.settings.part')
                ->viewData(['page' => $page, 'title' => __(SettingsRegistry::pageTitle($page)), 'titled' => $titled])
                ->schema($this->partComponents($page, $titled));
        }, $group['pages']);
    }

    /**
     * One page's content: its own page, or a titled section of its group's page (its Reset then names it).
     *
     * @return list<Component>
     */
    private function partComponents(string $page, bool $titled): array
    {
        if ($page === 'profile') {
            return $this->profileComponents();
        }
        if ($page === 'workspace') {
            // The workspace's members and roles are a page of their own: one row that opens it.
            return [View::make('filament.settings.workspace-row')->viewData(fn (): array => $this->workspaceRow())];
        }
        $reset = $titled
            ? ['resetArguments' => ", { page: '".$page."' }", 'resetLabel' => __('Reset :page to defaults', ['page' => __(SettingsRegistry::pageTitle($page))])]
            : ['resetArguments' => '', 'resetLabel' => __('Reset to defaults')];

        return [View::make('filament.settings.pages.'.$page)->viewData(fn (): array => [...$this->pageData($page), ...$reset])];
    }

    /** @return array{url: string, value: string|null} the Workspace row of a group's page */
    private function workspaceRow(): array
    {
        $context = $this->context();
        $entry = SettingsRegistry::byId()['workspace'];

        return ['url' => $context->url($entry), 'value' => $context->value($entry)];
    }

    /** @return array<string, mixed> what a page's view shows (the open page's by default) */
    public function pageData(?string $page = null): array
    {
        return match ($page ?? $this->subpage) {
            'plan' => $this->planData(),
            'security' => $this->securityData(),
            'devices' => $this->devicesData(),
            'privacy' => $this->privacyData(),
            'notifications' => $this->notificationsData(),
            'calls' => $this->callsData(),
            'appearance', 'language' => $this->appearanceData(),
            'storage' => $this->storageData(),
            'transcription-key' => $this->keyData(),
            'help' => $this->helpData(),
            default => [],
        };
    }

    /**
     * The left list: each root section with the pages this person has, each with its value, icon and (while
     * searching) how many results it holds.
     *
     * @return list<array{title: string, rows: list<array{id: string, page: string, title: string, icon: string, value: string|null, url: string, count: int, current: bool}>}>
     */
    public function settingsSections(): array
    {
        $context = $this->context();
        $counts = [];
        foreach ($this->searchResults()['settings'] as $hit) {
            $page = $hit['entry']['page'] ?? null;
            if (is_string($page)) {
                $counts[$page] = ($counts[$page] ?? 0) + 1;
            }
        }
        $searching = $this->isSearching();
        $sections = [];
        foreach (SettingsRegistry::SECTIONS as $title => $pages) {
            $rows = [];
            foreach ($pages as $page) {
                $entry = SettingsRegistry::byId()[SettingsRegistry::PAGES[$page]];
                if (! $context->available($entry) || ($searching && ! isset($counts[$page]))) {
                    continue;
                }
                $rows[] = ['id' => (string) $entry['id'], 'page' => $page, 'title' => SettingsRegistry::titleOf($entry), 'icon' => self::ICONS[$page],
                    'value' => $context->value($entry), 'url' => $context->url($entry), 'count' => $counts[$page] ?? 0, 'current' => $this->subpage === $page];
            }
            if ($rows !== []) {
                $sections[] = ['title' => $title, 'rows' => $rows];
            }
        }

        return $sections;
    }

    /** Heroicons (outline) of the root rows, one family with the console's chrome. */
    public const ICONS = [
        'calls' => 'heroicon-o-phone', 'language' => 'heroicon-o-language', 'transcription-key' => 'heroicon-o-key', 'appearance' => 'heroicon-o-swatch', 'notifications' => 'heroicon-o-bell',
        'storage' => 'heroicon-o-archive-box', 'labels' => 'heroicon-o-tag', 'shortcuts' => 'heroicon-o-command-line', 'profile' => 'heroicon-o-user', 'plan' => 'heroicon-o-credit-card',
        'security' => 'heroicon-o-shield-check', 'devices' => 'heroicon-o-device-phone-mobile', 'workspace' => 'heroicon-o-user-group',
        'privacy' => 'heroicon-o-circle-stack', 'help' => 'heroicon-o-question-mark-circle',
    ];

    public function isSearching(): bool
    {
        return mb_strlen(SettingsIndex::normalize($this->settingsQuery)) >= 2;
    }

    /**
     * Settings search for what the box holds: rows with their breadcrumb, value and address.
     *
     * @return array{settings: list<array{entry: array<string, mixed>, score: int}>, help: list<array{entry: array<string, mixed>, score: int}>, closest: list<array<string, mixed>>}
     */
    public function searchResults(): array
    {
        if (! $this->isSearching()) {
            return ['settings' => [], 'help' => [], 'closest' => []];
        }
        $key = 'el.settings.results.'.md5($this->settingsQuery);
        $cached = request()->attributes->get($key);
        if (is_array($cached)) {
            /** @var array{settings: list<array{entry: array<string, mixed>, score: int}>, help: list<array{entry: array<string, mixed>, score: int}>, closest: list<array<string, mixed>>} $cached */
            return $cached;
        }
        $results = $this->context()->index()->search($this->settingsQuery);
        request()->attributes->set($key, $results);

        return $results;
    }

    /**
     * The root icon a result shows: the icon of the page it lives on.
     *
     * @param  array<string, mixed>  $entry
     */
    public function resultIcon(array $entry): string
    {
        return $entry['kind'] === 'help' ? 'heroicon-o-question-mark-circle' : (self::ICONS[(string) ($entry['page'] ?? '')] ?? 'heroicon-o-cog-6-tooth');
    }

    public function clearSettingsSearch(): void
    {
        $this->settingsQuery = '';
    }

    /** Sign out (the root's last row): "Sign out?" then the sign-in page. */
    public function signOutAction(): Action
    {
        return Action::make('signOut')->label(__('Sign out'))
            ->requiresConfirmation()->modalHeading(__('Sign out?'))->modalDescription(null)->modalIcon(null)
            ->modalSubmitActionLabel(__('Sign out'))->color('danger')
            ->action(function (): void {
                Filament::auth()->logout();
                session()->invalidate();
                session()->regenerateToken();
                $this->redirect(Filament::getPanel('app')->getLoginUrl() ?? '/app/login');
            });
    }

    public function context(): SettingsContext
    {
        $context = SettingsContext::current();
        abort_if($context === null, 403);

        return $context;
    }

    private function account(): User
    {
        /** @var User $user */
        $user = $this->getUser();

        return $user;
    }
}
