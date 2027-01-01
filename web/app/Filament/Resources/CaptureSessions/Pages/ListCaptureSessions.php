<?php

declare(strict_types=1);

namespace App\Filament\Resources\CaptureSessions\Pages;

use App\Enums\TranscriptStatus;
use App\Exceptions\ApiError;
use App\Filament\Concerns\DropsRecordings;
use App\Filament\Concerns\FollowsLiveList;
use App\Filament\Concerns\HearsStoppedUploads;
use App\Filament\Concerns\LibraryRowActions;
use App\Filament\Pages\SharedWithMe;
use App\Filament\Pages\Upload;
use App\Filament\Resources\CaptureSessions\CaptureSessionResource;
use App\Filament\Resources\CaptureSessions\Tables\CaptureSessionsTable;
use App\Filament\Resources\CaptureSessions\Widgets\FailedUploadsWidget;
use App\Filament\Resources\CaptureSessions\Widgets\FirstDayWidget;
use App\Filament\Resources\CaptureSessions\Widgets\PlanLimitWidget;
use App\Filament\Resources\CaptureSessions\Widgets\TrialLineWidget;
use App\Filament\Resources\CaptureSessions\Widgets\WaitingDecisionsWidget;
use App\Filament\Support\ConsoleV2;
use App\Filament\Support\LibraryFilterBar;
use App\Filament\Support\LibraryView;
use App\Filament\Support\LiveList;
use App\Filament\Support\NavFrame;
use App\Filament\Support\Notice as Notification;
use App\Filament\Support\OnTheWay;
use App\Filament\Support\ProjectArchive;
use App\Filament\Support\Refusal;
use App\Filament\Support\SendsToWhatsApp;
use App\Filament\Support\SharingActions;
use App\Filament\Support\Shell;
use App\Filament\Support\WhatsAppActions;
use App\Models\CaptureSession;
use App\Models\Client;
use App\Models\SessionOpen;
use App\Models\Transcript;
use App\Models\User;
use App\Services\ConsoleUploads;
use App\Services\Library\LibraryFacets;
use App\Services\Library\LibraryFilters;
use App\Services\Library\SavedViews;
use App\Services\LibraryOrganiser;
use App\Services\Madad\FollowedCall;
use App\Services\RetentionPolicy;
use App\Services\SettingsRepository;
use App\Services\Sharing\Teammates;
use App\Services\Views\TranscriptViews;
use App\Services\Workspaces\ConsoleAccess;
use App\Services\Workspaces\CurrentWorkspace;
use App\Stt\LanguageChoice;
use App\Support\Labels\LabelsV2;
use Filament\Actions\Action;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\RenderHook;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Filament\Support\Facades\FilamentView;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\View\TablesRenderHook;
use Filament\View\PanelsRenderHook;
use Illuminate\Contracts\Pagination\CursorPaginator;
use Illuminate\Contracts\Pagination\Paginator;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Contracts\View\View as ViewContract;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Js;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Attributes\Url;
use Livewire\Livewire;

class ListCaptureSessions extends ListRecords
{
    use DropsRecordings;
    use FollowsLiveList;
    use HearsStoppedUploads;
    use LibraryRowActions;
    use SendsToWhatsApp;

    protected static string $resource = CaptureSessionResource::class;

    protected static ?string $title = 'Library';

    /** The recording shown beside the list on wide screens; kept in the address so a reload keeps it. */
    #[Url(as: 'selected')]
    public ?string $selected = null;

    /** Smart views (B15), in the order the tabs show. */
    public const VIEW_LABELS = [
        'today' => 'Today',
        'this_week' => 'This week',
        'waiting' => 'Waiting for decision',
        'bookmarked' => 'Bookmarked',
        'failed' => 'Failed uploads',
        'pinned' => 'Pinned',
    ];

    /** Smart folders (v1.5), in the order the chips show; Shared with me opens its own page. */
    public const FOLDER_LABELS = [
        'inbox' => 'Inbox',
        'whatsapp' => 'WhatsApp',
        'whatsapp_business' => 'WhatsApp Business',
        'google_meet' => 'Google Meet',
        'zoom' => 'Zoom',
        'teams' => 'Teams',
        'phone' => 'Phone',
        'voice_notes' => 'Voice notes',
        'imported' => 'Imported',
        'shared' => 'Shared with me',
    ];

    /** The Heroicon of each smart folder: the same pictures as the apps' source icons. */
    public const FOLDER_ICONS = [
        'inbox' => 'inbox',
        'whatsapp' => 'chat-bubble-left-right',
        'whatsapp_business' => 'building-storefront',
        'google_meet' => 'video-camera',
        'zoom' => 'video-camera',
        'teams' => 'video-camera',
        'phone' => 'phone',
        'voice_notes' => 'microphone',
        'imported' => 'arrow-up-tray',
        'shared' => 'users',
    ];

    /** The smart folder the list is narrowed to (v1.5), kept in the address. */
    #[Url]
    public ?string $folder = null;

    /** Since v1.5 (Phase 1C): the order within the groups (LibraryView::SORTS), remembered per person and view. */
    public string $librarySort = LibraryView::DEFAULT_SORT;

    /** The Group by of the Library (LibraryView::GROUPS), remembered per person and view. */
    public string $libraryGroup = LibraryView::DEFAULT_GROUP;

    /** Since v1.6 (P4.4): the Library as the phone's list or as a table, remembered per person (Shell::LAYOUTS). */
    public string $libraryLayout = 'list';

    /**
     * Since 2.0.0-p (ui_v2.library): the filters that are on (LibraryFilters' shape), in the address, so a link and
     * Back keep them.
     *
     * @var array<string, mixed>
     */
    public array $lf = [];

    /** Since 2.0.0-p: the saved view shown (its id), in the address; the sidebar marks it. */
    public ?string $savedView = null;

    /** Since 2.0.0-p: "+ New view" from the sidebar on another page opens Save as view here. */
    public ?string $compose = null;

    /**
     * Since docs/PLAN_NAV_3_LEVELS.md section 4: the page's top tab, Calls, Meetings, Voice notes or (since 2.0.0-q) Other
     * (null: All), in the address (`kind`, LibraryFilters::KINDS's words); it narrows the place, the filters and the
     * search to that kind's Sources.
     */
    public ?string $kind = null;

    /**
     * The new Library's part of the address (2.0.0-p): the filters (`f`), the saved view (`v`) and "+ New view"
     * (`compose`), each change a step Back can undo. Only under ui_v2.library: the classic page's address stays as it was.
     *
     * @return array<string, array{as: string, history?: bool}>
     */
    protected function queryString(): array
    {
        return ConsoleV2::library() ? ['lf' => ['as' => 'f', 'history' => true], 'savedView' => ['as' => 'v', 'history' => true], 'compose' => ['as' => 'compose', 'history' => false],
            ...(ConsoleV2::frame() ? ['kind' => ['as' => 'kind', 'history' => true]] : [])] : [];
    }

    public function mount(): void
    {
        $user = auth()->user();
        $this->libraryLayout = Shell::preferences($user instanceof User ? $user : null)['layout'];
        parent::mount();
        $this->loadLibraryView();
        if (ConsoleV2::library()) {
            $this->mountFilters();
        }
    }

    /**
     * The new Library's start (2.0.0-p): an old address's folder becomes its Source or Project filter, an old view its
     * place or filter, a saved view in the address is opened, and the filters are read as LibraryFilters keeps them.
     */
    private function mountFilters(): void
    {
        $filters = $this->filterSet();
        $folder = $this->folder;
        if ($folder !== null) {
            $source = ['whatsapp' => 'whatsapp', 'whatsapp_business' => 'whatsapp_business', 'google_meet' => 'google_meet', 'zoom' => 'zoom',
                'teams' => 'microsoft_teams', 'phone' => 'phone_call', 'voice_notes' => 'voice_note', 'imported' => 'imported'][$folder] ?? null;
            if ($source !== null) {
                $filters['source'] = ['op' => 'is', 'values' => [$source]];
            } elseif ($folder === 'inbox') {
                $filters['project'] = ['op' => 'is', 'values' => [LibraryFilters::NO_PROJECT]];
            } elseif ($folder === 'shared') {
                // Others' recordings were never in this list: Shared with me is the sidebar's own page.
                $this->redirect(SharedWithMe::getUrl());
            }
            $this->folder = null;
        }
        // An old view's link opens what holds its rows now: Waiting for decision and Failed uploads (Activity's Review, a
        // notice) open Needs you, where both are; Today, This week (Monday to Sunday in the console's time zone, as the
        // old view counted it), Bookmarked and Pinned become their filters (shown as pills, counted by the panel), without
        // the calls waiting for their decision, which now live only in Needs you; Untranscribed and Not transcribed are
        // the place Audio only (docs/PLAN_V2_1_POLISH.md section 1: one name, one definition).
        $tab = (string) $this->activeTab;
        $week = Carbon::now(app(SettingsRepository::class)->consoleTimezone())->startOfWeek(Carbon::MONDAY);
        $filters += match ($tab) {
            'today' => ['date' => ['op' => 'is', 'values' => ['today']]],
            'this_week' => ['date' => ['op' => 'is', 'values' => ['custom'], 'from' => $week->toDateString(), 'to' => $week->copy()->addDays(6)->toDateString()]],
            'bookmarked' => ['bookmarks' => ['op' => 'is', 'values' => ['any']]],
            'pinned' => ['marked' => ['op' => 'is', 'values' => ['pinned']]],
            default => [],
        };
        $this->activeTab = match ($tab) {
            'waiting', 'failed' => 'needs_you',
            'untranscribed', 'not_transcribed' => 'audio_only',
            'today', 'this_week', 'bookmarked', 'pinned' => 'all',
            default => $this->activeTab,
        };
        $this->lf = $filters;
        if ($this->savedView !== null) {
            $this->openSavedView($this->savedView);
        }
    }

    /**
     * The filters that are on, as LibraryFilters keeps them (an address that does not read as filters is no filter).
     *
     * @return array<string, array{op: string, values: list<string>, from?: string, to?: string}>
     */
    public function filterSet(): array
    {
        try {
            return LibraryFilters::normalize($this->lf);
        } catch (ApiError) {
            return [];
        }
    }

    /** How many sections are on: the number on [Filters n]. */
    public function activeFilterCount(): int
    {
        return count($this->filterSet());
    }

    /** The place of the sidebar's Library the list is in (LibraryFacets::PLACES). */
    public function libraryPlace(): string
    {
        $tab = (string) ($this->activeTab ?: 'all');

        // Since v2.1 the place Audio only is the glossary's: the recordings whose one Status is "audio kept, no
        // transcript" (LibraryFilters::state), as their rows say it; the engine counts it as `not_transcribed`.
        return in_array($tab, ['audio_only', 'not_transcribed', 'untranscribed'], true) ? 'not_transcribed' : LibraryFacets::place($tab);
    }

    /**
     * The filter panel's counts: every option of every section, in the place, with the search (memoised per render).
     *
     * @return array{total: int, sections: array<string, list<array<string, mixed>>>, needs_you: array{count: int, failed: int, waiting: int, stuck: int}}
     */
    public function libraryFacets(): array
    {
        return $this->facetsOnce ??= $this->counted()->facets((int) CurrentWorkspace::id(), (int) CurrentWorkspace::userId(),
            $this->filterSet(), (string) $this->tableSearch, null, $this->libraryPlace(), $this->kindSources());
    }

    /**
     * The open tab's Sources (null: All, or a tab this address does not name).
     *
     * @return list<string>|null
     */
    public function kindSources(): ?array
    {
        return ConsoleV2::frame() && is_string($this->kind) && isset(LibraryFilters::KINDS[$this->kind])
            ? LibraryFilters::kindSources(LibraryFilters::KINDS[$this->kind]) : null;
    }

    /**
     * The page's top tabs (docs/PLAN_NAV_3_LEVELS.md section 4; docs/API.md "The Library's kinds"): All · Calls ·
     * Meetings · Voice notes · Other (Other only while it has something, or is the open tab), each with how many the
     * place, the filters and the search keep in it. The kind tabs add up to All.
     *
     * @return list<array{key: string, label: string, count: int, active: bool}>
     */
    public function libraryTabs(): array
    {
        // Asked by the tabs and the filter panel's count in one render: counted once (never kept between requests).
        if ($this->tabsOnce !== null) {
            return $this->tabsOnce;
        }
        $facets = $this->counted();
        $ws = (int) CurrentWorkspace::id();
        $user = (int) CurrentWorkspace::userId();
        $current = $this->kindSources() !== null ? (string) $this->kind : 'all';
        $tabs = [];
        // Since 2.0.0-ag (REC-02) the kind `other` reads Recordings on every platform: Record now in a room is one.
        foreach (['all' => __('All'), 'calls' => __('Calls'), 'meetings' => __('Meetings'), 'voice_notes' => __('Voice notes'), 'other' => __('Recordings')] as $key => $label) {
            $count = $facets->total($ws, $user, $this->filterSet(), (string) $this->tableSearch, null, $this->libraryPlace(),
                $key === 'all' ? null : LibraryFilters::kindSources(LibraryFilters::KINDS[$key]));
            // Since 2.0.0-q: Recordings (`other`) shows only while it has something (or is the open tab); the kind tabs add
            // up to All.
            if ($key === 'other' && $count === 0 && $current !== 'other') {
                continue;
            }
            $tabs[] = ['key' => $key, 'label' => $label, 'active' => $current === $key, 'count' => $count];
        }

        return $this->tabsOnce = $tabs;
    }

    /** A top tab: All (null) or one of LibraryFilters::KINDS. */
    public function setLibraryKind(?string $kind): void
    {
        $this->kind = $kind !== null && isset(LibraryFilters::KINDS[$kind]) ? $kind : null;
        $this->facetsOnce = null;
        $this->tabsOnce = null;
        $this->resetPage();
        $this->deselectAllTableRecords();
        $this->flushCachedTableRecords();
    }

    /** @var array{total: int, sections: array<string, list<array<string, mixed>>>, needs_you: array{count: int, failed: int, waiting: int, stuck: int}}|null */
    private ?array $facetsOnce = null;

    /** @var list<array{key: string, label: string, count: int, active: bool}>|null the top tabs, for this render */
    private ?array $tabsOnce = null;

    /** @return list<array<string, mixed>> the filter panel's sections */
    public function filterPanel(): array
    {
        return LibraryFilterBar::panel($this->filterSet(), $this->libraryFacets());
    }

    /** @return list<array<string, mixed>> the pills of the filters that are on */
    public function filterPills(): array
    {
        return LibraryFilterBar::pills($this->filterSet(), $this->libraryFacets());
    }

    /** The view's name at the start of the toolbar: the saved view, else the place. */
    public function libraryHeading(): string
    {
        $view = $this->currentSavedView();
        if ($view !== null) {
            return $view['name'];
        }
        $place = $this->libraryPlace();
        // A label opened from the sidebar (Labels is one value, nothing else on) is named as the sidebar names it.
        $filters = $this->filterSet();
        if ($place === 'all' && array_keys($filters) === ['labels'] && $filters['labels']['op'] === 'is' && count($filters['labels']['values']) === 1) {
            $label = collect($this->libraryFacets()['sections']['labels'])->firstWhere('value', $filters['labels']['values'][0]);
            if (is_array($label)) {
                return (string) ($label['name'] ?? $label['value']);
            }
        }

        return match ($place) {
            'needs_you' => __('Needs you'),
            'unread' => __('Unread'),
            'important' => __('Important'),
            'not_transcribed', 'audio_only' => __('Audio only'),
            default => __('All recordings'),
        };
    }

    /** The breadcrumb's "Library": All recordings, with no filter, search or view (since §0 of docs/PLAN_NAV_3_LEVELS.md). */
    public function libraryHomeUrl(): string
    {
        return CaptureSessionResource::getUrl('index');
    }

    /** The panel's filter set as it was sent (every section at once), 150 ms after the last change. */
    public function applyFilters(mixed $filters): void
    {
        try {
            $this->setFilters(LibraryFilters::normalize(is_array($filters) ? $filters : []));
        } catch (ApiError) {
            // A half-typed custom date or an option that went away: the list stays as it was.
        }
    }

    /** A pill's × or a section's Clear. */
    public function removeFilter(string $section): void
    {
        $filters = $this->filterSet();
        unset($filters[$section]);
        $this->setFilters($filters);
    }

    /** A pill's "is" / "is not". */
    public function setFilterOp(string $section, string $op): void
    {
        $filters = $this->filterSet();
        if (isset($filters[$section]) && in_array($op, LibraryFilters::OPS, true)) {
            $filters[$section]['op'] = $op;
            $this->setFilters($filters);
        }
    }

    /** A pill's value ticked or unticked (a section left with none goes). */
    public function toggleFilterValue(string $section, string $value): void
    {
        $filters = $this->filterSet();
        $values = $filters[$section]['values'] ?? [];
        $values = in_array($value, $values, true) ? array_values(array_diff($values, [$value])) : [...$values, $value];
        $this->applyFilters([...$filters, $section => ['op' => $filters[$section]['op'] ?? 'is', 'values' => $values]]);
    }

    /** The row's source logo or label dot: only those recordings (another click on the same one takes it away). */
    public function quickFilter(string $section, string $value): void
    {
        if (! in_array($section, ['source', 'labels'], true)) {
            return;
        }
        $filters = $this->filterSet();
        if (($filters[$section] ?? null) === ['op' => 'is', 'values' => [mb_strtolower($value)]] || ($filters[$section] ?? null) === ['op' => 'is', 'values' => [$value]]) {
            $this->removeFilter($section);

            return;
        }
        $this->applyFilters([...$filters, $section => ['op' => 'is', 'values' => [$value]]]);
    }

    /** Clear all (the pills) and Clear filters (nothing matches): every filter off. */
    public function clearFilters(): void
    {
        $this->setFilters([]);
    }

    /** @param array<string, array{op: string, values: list<string>, from?: string, to?: string}> $filters */
    private function setFilters(array $filters): void
    {
        $this->lf = $filters;
        $this->facetsOnce = null;
        $this->tabsOnce = null;
        $this->resetPage();
        $this->deselectAllTableRecords();
        $this->flushCachedTableRecords();
    }

    /** Sort & display › Density, the console's own (Settings › Appearance). */
    public function setLibraryDensity(string $density): void
    {
        $user = auth()->user();
        if ($user instanceof User && isset(Shell::DENSITIES[$density])) {
            Shell::remember($user, 'density', $density);
            $this->js('document.documentElement.dataset.density = '.json_encode($density));
        }
    }

    /**
     * The saved view shown, as SavedViews answers it; null when none is (or it is gone).
     *
     * @return array<string, mixed>|null
     */
    public function currentSavedView(): ?array
    {
        if ($this->savedView === null) {
            return null;
        }

        return $this->viewsOnce[$this->savedView] ??= collect(app(SavedViews::class)->index((int) CurrentWorkspace::id(), (int) CurrentWorkspace::userId()))
            ->firstWhere('id', $this->savedView);
    }

    /** @var array<string, array<string, mixed>|null> */
    private array $viewsOnce = [];

    /** Whether the filters, the search or the order differ from the saved view's (Save changes). */
    public function savedViewChanged(): bool
    {
        $view = $this->currentSavedView();
        if ($view === null) {
            return false;
        }
        $kept = LibraryFilters::read(json_decode((string) json_encode($view['filters']), true));

        return $kept !== $this->filterSet() || (string) ($view['search'] ?? '') !== trim((string) $this->tableSearch)
            || $view['sort'] !== $this->librarySort || $view['group'] !== self::viewGroup($this->libraryGroup);
    }

    /** Opens a saved view: its filters, search and order (a view that is gone opens nothing). */
    private function openSavedView(string $id): void
    {
        $view = $this->currentSavedView();
        if ($view === null) {
            $this->savedView = null;

            return;
        }
        $this->lf = LibraryFilters::read(json_decode((string) json_encode($view['filters']), true));
        $this->tableSearch = (string) ($view['search'] ?? '');
        $group = $view['group'] === 'source' ? 'app' : $view['group'];
        $this->applyLibraryView(isset(LibraryView::GROUPS[$group]) ? $group : LibraryView::DEFAULT_GROUP, isset(LibraryView::SORTS[$view['sort']]) ? $view['sort'] : LibraryView::DEFAULT_SORT, remember: false);
        unset($id);
    }

    /** The console's Group by as a view keeps it (the API calls App / Type `source`). */
    private static function viewGroup(string $group): string
    {
        return $group === 'app' ? 'source' : $group;
    }

    /**
     * What a view keeps of the list as it is now.
     *
     * @return array<string, mixed>
     */
    private function viewState(): array
    {
        return ['filters' => $this->filterSet(), 'search' => trim((string) $this->tableSearch) ?: null, 'sort' => $this->librarySort,
            'group' => self::viewGroup($this->libraryGroup), 'density' => Shell::preferences()['density']];
    }

    /** Save as view (the pills, the panel's foot, + New view): a name, then the view at the end of My views. */
    public function saveViewAction(): Action
    {
        return Action::make('saveView')->label(__('Save as view'))->modalHeading(__('Save as view'))
            ->modalDescription(__('Keeps these filters, the search and the order in My views, on every device.'))
            ->modalSubmitActionLabel(__('Save view'))
            ->schema([TextInput::make('name')->label(__('Name'))->required()->maxLength(SavedViews::MAX_NAME)->autofocus()])
            ->action(function (array $data): void {
                try {
                    $made = app(SavedViews::class)->create((int) CurrentWorkspace::id(), (int) CurrentWorkspace::userId(), ['name' => $data['name'], ...$this->viewState()]);
                } catch (ApiError $e) {
                    Refusal::notice($e)->warning()->send();

                    return;
                }
                $this->savedView = $made['view']['id'];
                $this->viewsOnce = [];
                Notification::make()->title(__('View saved'))->success()->send();
                $this->dispatch('refresh-sidebar');
            });
    }

    /** Save changes: the open saved view takes the filters, search and order as they are now. */
    public function updateViewAction(): Action
    {
        return Action::make('updateView')->label(__('Save changes'))->requiresConfirmation(false)
            ->action(function (): void {
                if ($this->savedView === null) {
                    return;
                }
                try {
                    app(SavedViews::class)->update((int) CurrentWorkspace::id(), (int) CurrentWorkspace::userId(), $this->savedView, $this->viewState());
                } catch (ApiError $e) {
                    Refusal::notice($e)->warning()->send();

                    return;
                }
                $this->viewsOnce = [];
                Notification::make()->title(__('View saved'))->success()->send();
                $this->dispatch('refresh-sidebar');
            });
    }

    /** The toolbar's List / Table switch. */
    public function setLibraryLayout(string $layout): void
    {
        if (! isset(Shell::LAYOUTS[$layout])) {
            return;
        }
        $this->libraryLayout = $layout;
        $user = auth()->user();
        if ($user instanceof User) {
            Shell::remember($user, 'layout', $layout);
        }
        // The table is built again with the other columns; the search and the filters stay.
        $this->bootedInteractsWithTable();
        $this->flushCachedTableRecords();
    }

    public function updatedActiveTab(): void
    {
        parent::updatedActiveTab();
        $this->loadLibraryView();
        // v2.0: another place starts with nothing selected, as a search or a filter does (Filament's own), so the
        // selection never holds recordings the list no longer shows.
        if (ConsoleV2::library()) {
            $this->deselectAllTableRecords();
        }
    }

    /** The view the choice is remembered for: the smart view, and the smart folder when one is chosen. */
    public function libraryViewKey(): string
    {
        return ((string) ($this->activeTab ?: 'all')).($this->folder !== null ? ':'.$this->folder : '');
    }

    /** Group by from the toolbar menu. */
    public function setLibraryGroup(string $group): void
    {
        if (isset(LibraryView::GROUPS[$group])) {
            $this->applyLibraryView($group, $this->librarySort, remember: true);
        }
    }

    /** Sort by from the toolbar menu. */
    public function setLibrarySort(string $sort): void
    {
        if (isset(LibraryView::SORTS[$sort])) {
            $this->applyLibraryView($this->libraryGroup, $sort, remember: true);
        }
    }

    /**
     * The group's select box selects the whole group (every page), read for all the groups with one query instead of
     * one per header.
     *
     * @return list<string>
     */
    public function getGroupedSelectableTableRecordKeys(?string $group): array
    {
        $grouping = $this->getTableGrouping();
        if ($grouping === null || ! isset(LibraryView::GROUPS[$grouping->getId()])) {
            return parent::getGroupedSelectableTableRecordKeys($group);
        }

        return LibraryView::buckets($grouping->getId(), $this)[(string) $group] ?? [];
    }

    /** The group counts are counted once per render (LibraryView), and so are the views, the folders and the files on their way. */
    public function rendering(): void
    {
        LibraryView::forgetCounts();
        $this->importingRead = null;
        $this->countedRead = null;
        $this->foldersOnce = null;
        $this->facetsOnce = null;
        $this->tabsOnce = null;
    }

    /** @var array<string, array{label: string, icon: string, count: int, url: string|null}>|null the folders, for this render */
    private ?array $foldersOnce = null;

    private function loadLibraryView(): void
    {
        $user = auth()->user();
        $choice = LibraryView::remembered($user instanceof User ? $user : null, $this->libraryViewKey());
        $this->applyLibraryView($choice['group'], $choice['sort'], remember: false);
    }

    private function applyLibraryView(string $group, string $sort, bool $remember): void
    {
        $this->libraryGroup = $group;
        $this->librarySort = $sort;
        // The menus decide the order: a click on a column's sort is dropped.
        $this->tableSort = null;
        $this->tableGrouping = $group === 'none' ? null : $group.':'.LibraryView::groupDirection($group, $sort);
        if (isset($this->table)) {
            $this->resetPage();
        }
        $user = auth()->user();
        if ($remember && $user instanceof User) {
            LibraryView::remember($user, $this->libraryViewKey(), $group, $sort);
        }
    }

    /** Files up to this size are hashed by the browser's own SHA-256 (it needs the whole file in memory). */
    public const NATIVE_HASH_MAX_BYTES = 100 * 1024 * 1024;

    /** @return array<string, Tab> */
    public function getTabs(): array
    {
        $organiser = app(LibraryOrganiser::class);
        $counts = $organiser->counts((int) CurrentWorkspace::id());
        $tabs = ['all' => Tab::make('All')];
        foreach (self::VIEW_LABELS as $view => $label) {
            $tabs[$view] = Tab::make($label)
                ->badge($counts[$view] > 0 ? $counts[$view] : null)
                ->modifyQueryUsing(fn (Builder $query): Builder => $organiser->applyView($query, $view));
        }
        // Since 2.0.0-p (ui_v2.library): the sidebar's Library places; LibraryFacets narrows the list to each one.
        if (ConsoleV2::library()) {
            foreach (['needs_you', 'unread', 'important', 'not_transcribed', 'audio_only'] as $place) {
                $tabs[$place] = Tab::make($place);
            }
        }
        // Since v2.0 (ui_v2.library): the apps' old saved view Untranscribed; since v2.1 its address opens Audio only
        // (mountFilters), and it is named so if it ever shows.
        if (ConsoleV2::library()) {
            $untranscribed = $organiser->untranscribedCount((int) CurrentWorkspace::id());
            $tabs['untranscribed'] = Tab::make(__('Audio only'))->badge($untranscribed > 0 ? $untranscribed : null)
                ->modifyQueryUsing(fn (Builder $query): Builder => $organiser->applyView($query, 'untranscribed'));
        }

        return $tabs;
    }

    /**
     * The smart folders as chips (v1.5): each one's label, how many recordings it holds and whether it is chosen.
     *
     * @return array<string, array{label: string, count: int, url: string|null}>
     */
    public function folders(): array
    {
        return $this->foldersOnce ??= $this->countFolders();
    }

    /** @return array<string, array{label: string, icon: string, count: int, url: string|null}> */
    private function countFolders(): array
    {
        $counts = app(LibraryOrganiser::class)->folderCounts((int) CurrentWorkspace::id());
        $user = auth()->user();
        $counts['shared'] = $user instanceof User ? app(Teammates::class)->sharedCount($user) : 0;
        $folders = [];
        foreach (self::FOLDER_LABELS as $key => $label) {
            $folders[$key] = ['label' => $label, 'icon' => self::FOLDER_ICONS[$key], 'count' => $counts[$key] ?? 0, 'url' => $key === 'shared' ? SharedWithMe::getUrl() : null];
        }

        return $folders;
    }

    /** The empty state's "Show all recordings": no smart view and no folder. */
    public function showAllRecordings(): void
    {
        $this->folder = null;
        $this->activeTab = 'all';
        $this->updatedActiveTab();
    }

    /**
     * A place of the Library's column (since v1.6, P4.2): every recording, a view (Waiting, Pinned, Failed uploads…)
     * or a smart folder. The sidebar's list follows.
     */
    public function openPlace(string $key): void
    {
        if ($key === 'all') {
            $this->folder = null;
            $this->activeTab = 'all';
        } elseif (str_starts_with($key, 'folder:') && array_key_exists(substr($key, 7), self::FOLDER_LABELS) && $key !== 'folder:shared') {
            $this->folder = substr($key, 7);
            $this->activeTab = 'all';
        } elseif (array_key_exists($key, self::VIEW_LABELS) || (ConsoleV2::library() && ($key === 'untranscribed' || in_array($key, LibraryFacets::PLACES, true)))) {
            $this->folder = null;
            // Since 2.0.0-p Waiting for decision and Failed uploads are Needs you.
            $this->activeTab = ConsoleV2::library() && in_array($key, ['waiting', 'failed'], true) ? 'needs_you' : $key;
        } else {
            return;
        }
        $this->selected = null;
        $this->updatedActiveTab();
        $this->dispatch('el-place', place: $this->activePlace());
    }

    /** The column's place that is open: a smart folder, else the view, else All. */
    public function activePlace(): string
    {
        if ($this->folder !== null) {
            return 'folder:'.$this->folder;
        }
        $tab = (string) ($this->activeTab ?: 'all');

        return array_key_exists($tab, self::VIEW_LABELS) || (ConsoleV2::library() && ($tab === 'untranscribed' || in_array($tab, LibraryFacets::PLACES, true))) ? $tab : 'all';
    }

    /** A recording moved by a drop on the sidebar: the list is drawn again with it in its new place. */
    /**
     * The page's listeners, with the v2.0 selection's Undo only under the new Library (the classic page stays as it was).
     *
     * @return array<string, string>
     */
    protected function getListeners(): array
    {
        return [...parent::getListeners(), ...(ConsoleV2::library() ? ['el-library-undo-delete' => 'undoDelete'] : [])];
    }

    /** The new Library's rows come in chunks of this many (WEB-LIB-033): the first ones, then Load more. */
    public const V2_CHUNK = 50;

    /** The new Library grows to this many rows at most; past it, the person narrows the list ("Refine your search"). */
    public const V2_MAX = 500;

    /** How many rows the new Library shows now; Load more adds a chunk, and a new search, filter or order starts over. */
    #[Locked]
    public int $v2Shown = self::V2_CHUNK;

    /**
     * The rows on screen that are still moving (uploading, being transcribed, a view being made) when the list was last
     * drawn, and how they stood then: the quiet poll draws the list again only once one of them changed.
     *
     * @var list<string>
     */
    #[Locked]
    public array $v2Moving = [];

    #[Locked]
    public string $v2MovingPrint = '';

    /** Load more (also when its button scrolls into view): the next chunk of the list, the counts unchanged. */
    public function v2LoadMore(): void
    {
        if (ConsoleV2::library()) {
            $this->v2Shown = min(self::V2_MAX, $this->v2Shown + self::V2_CHUNK);
        }
    }

    /**
     * UX-25: coming back from a recording, as many rows as were shown when the list was left, in one request (whole
     * chunks, never past V2_MAX, never fewer than now).
     */
    public function v2ShowUpTo(int $rows): void
    {
        if (ConsoleV2::library()) {
            $chunks = (int) ceil(max(0, $rows) / self::V2_CHUNK);
            $this->v2Shown = max($this->v2Shown, min(self::V2_MAX, $chunks * self::V2_CHUNK));
        }
    }

    /**
     * The new Library's poll while a row on screen is moving: a few columns of those rows only, and no redraw of the
     * list (up to 500 rows) unless one of them changed.
     */
    public function v2Poll(): void
    {
        if (! ConsoleV2::library() || ($this->v2Moving !== [] && $this->v2Print($this->v2Moving) === $this->v2MovingPrint)) {
            $this->skipRender();
        }
    }

    /** @param  list<string>  $ids */
    private function v2Print(array $ids): string
    {
        $rows = CaptureSession::query()->whereIn('id', $ids)->orderBy('id')
            ->with(['finalTranscript' => fn ($final) => $final->select(['id', 'capture_session_id', 'kind', 'status', 'updated_at'])])
            ->get(['id', 'status', 'updated_at']);

        // Since U19 also the five minutes it is in: a view that went quiet (or never started) stops "Converting…" by
        // itself, without anything stored changing.
        return md5((string) json_encode([intdiv(now()->getTimestamp(), 300), ...$rows->map(fn (CaptureSession $r): array => [(string) $r->id, $r->status->value, (string) $r->updated_at,
            $r->finalTranscript?->status?->value, (string) $r->finalTranscript?->updated_at])->all()]));
    }

    /**
     * Since U9b (WEB-LIB-033, 2,000+ recordings): the new Library is one growing list instead of pages of 5 to 50. Its
     * first v2Shown rows, with the true total, so "Showing 1 to 50 of 2,000" and the counts stay right; Load more grows
     * it. Classic keeps its pages.
     *
     * @param  Builder<Model>  $query
     * @return Paginator<int, Model>|CursorPaginator<int, Model>
     */
    protected function paginateTableQuery(Builder $query): Paginator|CursorPaginator
    {
        if (! ConsoleV2::library()) {
            return parent::paginateTableQuery($query);
        }
        $total = (clone $query)->toBase()->getCountForPagination();
        $items = (clone $query)->limit(max(1, min(self::V2_MAX, $this->v2Shown)))->get();
        $moving = $items->filter(fn (Model $r): bool => $r instanceof CaptureSession && CaptureSessionsTable::isMoving($r))->map(fn (Model $r): string => (string) $r->getKey())->values()->all();
        // Those of the group Importing too, as when they stood in the list.
        $importing = array_column(array_filter($this->importing()['items'], fn (array $i): bool => (bool) ($i['moving'] ?? false)), 'id');
        $this->v2Moving = [...array_map(strval(...), $importing), ...$moving];
        $this->v2MovingPrint = $this->v2Moving === [] ? '' : $this->v2Print($this->v2Moving);

        return new LengthAwarePaginator($items, $total, max(1, $total), 1, ['pageName' => $this->getTablePaginationPageName()]);
    }

    /** A new search, filter, order or grouping shows the first chunk again (Filament resets the page then). */
    public function resetPage(?string $pageName = null): void
    {
        $this->v2Shown = self::V2_CHUNK;
        parent::resetPage($pageName);
    }

    /** v2.0: another page of the list, or another page size, starts with nothing selected, so Delete takes what is on screen. */
    public function updatedPaginators(): void
    {
        if (ConsoleV2::library()) {
            $this->deselectAllTableRecords();
        }
    }

    public function updatingTableRecordsPerPage(): void
    {
        $this->updatedPaginators();
    }

    /**
     * Undo of the v2.0 selection's Delete: the batch that Delete just moved (its token, this person's only) comes back
     * from Recently deleted while it still keeps it, each recording only when the person may restore it.
     */
    public function undoDelete(string $token = ''): void
    {
        $ids = $token !== '' ? Cache::pull(CaptureSessionsTable::undoKey($token)) : null;
        // A token already used, or older than its half hour: nothing waits for it any more.
        if (! is_array($ids)) {
            Notification::make()->title(__('Undo has expired'))->body(__('Open Trash to bring recordings back.'))->warning()->send();

            return;
        }
        $back = 0;
        $policy = app(RetentionPolicy::class);
        // Every one of the batch, however many select all picked, a few hundred at a time.
        foreach (array_chunk(array_map('strval', $ids), 200) as $chunk) {
            foreach (CaptureSession::onlyTrashed()->where('workspace_id', CurrentWorkspace::id())->ofPerson()->whereIn('id', $chunk)->get() as $session) {
                if ($session->restorable() && Gate::allows('restore', $session)) {
                    $policy->restore($session);
                    $back++;
                }
            }
        }
        $notice = Notification::make()->title($back === 1 ? __('1 recording is back') : __(':count recordings are back', ['count' => $back]));
        // Nothing came back (each one was erased, or not this person's to restore): a warning, not a success.
        ($back > 0 ? $notice->success() : $notice->warning())->send();
        $this->resetTable();
    }

    #[On('el-library-changed')]
    public function libraryChanged(): void
    {
        Shell::forget();
    }

    protected ?LibraryFacets $countedRead = null;

    /** The Library's counts and lists with the files on their way from a browser (OnTheWay::facets), read once for each drawing. */
    private function counted(): LibraryFacets
    {
        return $this->countedRead ??= OnTheWay::facets();
    }

    /** @var array{items: list<array<string, mixed>>, ended: list<array<string, mixed>>, asks: list<string>, took: list<array{sound: float, words: float, views: float}>}|null */
    protected ?array $importingRead = null;

    /**
     * The person's files uploaded in a browser that are not ready yet (OnTheWay::importing): the group Importing over the
     * list (filament.v2.importing). Read once for each drawing. A read-only console has no such group: there they stay in the list.
     * The group shows what the place, the filters and the search keep, as the list under it does, so both are what the counts say.
     *
     * @return array{items: list<array<string, mixed>>, ended: list<array<string, mixed>>, asks: list<string>, took: list<array{sound: float, words: float, views: float}>}
     */
    public function importing(): array
    {
        if ($this->importingRead !== null) {
            return $this->importingRead;
        }
        if (ConsoleAccess::readOnly()) {
            return $this->importingRead = ['items' => [], 'ended' => [], 'asks' => [], 'took' => []];
        }
        $read = OnTheWay::importing((int) CurrentWorkspace::id(), (int) CurrentWorkspace::userId());
        $kept = $read['items'] === [] ? null : $this->counted()->matchingIds((int) CurrentWorkspace::id(), (int) CurrentWorkspace::userId(),
            $this->filterSet(), (string) $this->tableSearch, null, $this->libraryPlace(), $this->kindSources());
        if ($kept !== null) {
            $read['items'] = array_values(array_filter($read['items'], fn (array $item): bool => in_array($item['id'], $kept, true)));
        }

        return $this->importingRead = $read;
    }

    /** Picks a smart folder, or clears it when it is picked again. */
    public function setFolder(?string $folder): void
    {
        $this->folder = $folder !== null && $folder !== $this->folder && array_key_exists($folder, self::FOLDER_LABELS) && $folder !== 'shared' ? $folder : null;
        $this->resetPage();
        if (ConsoleV2::library()) {
            $this->deselectAllTableRecords();
        }
        $this->loadLibraryView();
    }

    /** The toolbar's Folder menu (since v1.6): picks a smart folder, or none; picking the chosen one keeps it. */
    public function chooseFolder(?string $folder): void
    {
        if ($folder === null || $folder !== $this->folder) {
            $this->setFolder($folder);
        }
    }

    /**
     * The smart view's tab, then the chosen smart folder.
     *
     * @param  Builder<CaptureSession>  $query
     * @return Builder<CaptureSession>
     */
    protected function modifyQueryWithActiveTab(Builder $query, bool $isResolvingRecord = false): Builder
    {
        $query = parent::modifyQueryWithActiveTab($query, $isResolvingRecord);
        // Since 2.0.0-p (ui_v2.library): the place and the filters, as LibraryFacets counts them (a call still waiting
        // for its decision is in Needs you only).
        if (! $isResolvingRecord && ConsoleV2::library()) {
            $this->counted()->apply($query, (int) CurrentWorkspace::id(), (int) CurrentWorkspace::userId(), $this->filterSet(), null, null, $this->libraryPlace(), $this->kindSources());
            // A file on its way stands in the group Importing over the list, never in both.
            $importing = array_column($this->importing()['items'], 'id');
            if ($importing !== []) {
                $query->whereNotIn('capture_sessions.id', $importing);
            }
        }
        if ($isResolvingRecord || $this->folder === null || $this->folder === 'shared' || ! array_key_exists($this->folder, self::FOLDER_LABELS)) {
            return $query;
        }

        return app(LibraryOrganiser::class)->applyFolder($query, $this->folder);
    }

    /**
     * The "4 calls waiting · Review" line while recordings wait for a decision, and since v1.6 "Failed uploads (2) · See
     * why" while something failed.
     */
    protected function getHeaderWidgets(): array
    {
        // Since v2.0 (ui_v2.library) Waiting and Failed uploads are saved views with their counts; Home lists what needs you.
        if (ConsoleV2::library()) {
            // The free trial's days left come first, then Get started on a first day, as the apps' Library has them.
            return [TrialLineWidget::class, FirstDayWidget::class, PlanLimitWidget::class];
        }

        return [WaitingDecisionsWidget::class, FailedUploadsWidget::class, PlanLimitWidget::class];
    }

    /** The smart view, so the Failed uploads line hides while that view is open. */
    public function getWidgetData(): array
    {
        return ['activeTab' => (string) ($this->activeTab ?: 'all')];
    }

    /**
     * The uploader (its drop zone shows while files are dragged over the page), then the list with its search pill
     * and smart-view chips, and on wide screens the chosen recording beside it.
     */
    public function content(Schema $schema): Schema
    {
        // Since v2.0 (ui_v2.library): the apps' Library, one column: the saved views as chips, the search and the
        // quick filters, then the rows grouped by day; the chosen recording still opens beside the list.
        if (ConsoleV2::library()) {
            return $schema->components([
                ...$this->followedCall(),
                // The uploader stands over the rows, as the group Importing (boot(), filament.v2.importing).
                // Since 2.0.0-p: the filter panel left of the list, the one toolbar row, then the pills and the rows.
                Group::make([
                    View::make('filament.v2.library-filters'),
                    Group::make([
                        RenderHook::make(PanelsRenderHook::RESOURCE_PAGES_LIST_RECORDS_TABLE_BEFORE),
                        EmbeddedTable::make(),
                        RenderHook::make(PanelsRenderHook::RESOURCE_PAGES_LIST_RECORDS_TABLE_AFTER),
                        // UX-22: what a row's right-click menu needs (filament.v2.context-menu-script opens it).
                        View::make('filament.v2.context-menu'),
                    ])->extraAttributes(fn (): array => ['class' => 'v2-library el-library'.(ConsoleV2::rowMenu() ? ' is-row-menu' : '')]),
                    // Since docs/PLAN_NAV_3_LEVELS.md section 4 (the three levels): the filters come from the right, 320 wide,
                    // beside the list from --el-breakpoint-wide (1440) and over it below; their edge sets their width (UX-03),
                    // kept with the places' memory (one person's in one workspace: the frame's scope).
                ])->extraAttributes(fn (): array => ['class' => ConsoleV2::frame() ? 'v2-lib-shell is-right' : 'v2-lib-shell',
                    'x-data' => 'elV2LibraryShell({ compose: '.($this->compose === 'view' ? 'true' : 'false').', edit: '.($this->compose === 'filters' ? 'true' : 'false').', side: '.(ConsoleV2::frame() ? "'--el-breakpoint-wide'" : "'--el-breakpoint-panel'")
                        .(ConsoleV2::frame() ? ', widths: '.Js::from(NavFrame::FILTERS_WIDTH).', scope: '.Js::from(NavFrame::memoryScope()) : '').' })',
                    'x-bind:class' => "{ 'is-drawer': drawer, 'is-pushing': filtersOpen && ! drawer }"]),
                View::make('filament.library.detail')->viewData(fn (): array => ['detail' => $this->selectedRecording()]),
            ]);
        }

        return $schema->components([
            ...$this->followedCall(),
            View::make('filament.library.uploader')->visible(fn (): bool => ! ConsoleAccess::readOnly())
                ->viewData(fn (): array => ['config' => self::uploaderConfig(), 'compact' => true]),
            // Since v1.6 (P4.2, P4.4): the column (places and projects) beside the list; the chosen recording opens in a
            // drawer on the right.
            Group::make([
                View::make('filament.shell.column')->viewData(fn (): array => [
                    'places' => Shell::libraryPlaces(), 'active' => $this->activePlace(), 'projects' => Shell::projects(), 'placeAction' => 'openPlace',
                ]),
                // The search pill, then one compact toolbar (filament.library.toolbar), then the rows.
                Group::make([
                    RenderHook::make(PanelsRenderHook::RESOURCE_PAGES_LIST_RECORDS_TABLE_BEFORE),
                    EmbeddedTable::make(),
                    RenderHook::make(PanelsRenderHook::RESOURCE_PAGES_LIST_RECORDS_TABLE_AFTER),
                ])->extraAttributes(fn (): array => ['class' => 'el-list el-library-list'.($this->libraryLayout === 'table' ? ' el-library-table' : '')]),
            ])->extraAttributes(['class' => 'el-library el-with-col']),
            View::make('filament.library.detail')->viewData(fn (): array => ['detail' => $this->selectedRecording()]),
        ]);
    }

    /**
     * The way to the page that follows a running call (MC-13). Without one the page has no part for it at all: a hidden part
     * still leaves its empty column in the page.
     *
     * @return list<View>
     */
    private function followedCall(): array
    {
        $address = ConsoleAccess::readOnly() ? null : $this->followed();

        return $address === null ? [] : [View::make('madad.follow-call-bar')->viewData(['address' => $address])];
    }

    private function followed(): ?string
    {
        $user = auth()->user();

        return once(fn (): ?string => FollowedCall::address($user instanceof User ? $user : null));
    }

    /**
     * The Library's one compact toolbar (Show, Folder, Group by, Sort by) under the search pill, and the bulk actions in
     * the selection bar (since v1.6, P5.2). Registered when the page boots, so they are there however the page is
     * rendered. The toolbar's hook is not scoped by Filament, so it draws only for this page.
     */
    public function boot(): void
    {
        // Both are registered together: the scoped one says whether this panel's views have them already.
        if (! FilamentView::hasRenderHook(TablesRenderHook::SELECTION_INDICATOR_ACTIONS_BEFORE, self::class)) {
            // The classic toolbar under the search; since 2.0.0-p under the new one the pills, while filters are on.
            FilamentView::registerRenderHook(TablesRenderHook::TOOLBAR_AFTER, fn (): string => Livewire::current() instanceof self
                ? view(ConsoleV2::library() ? 'filament.v2.library-pills' : 'filament.library.toolbar')->render() : '');
            // The files on their way, between the toolbar and the list, and when each will be ready.
            FilamentView::registerRenderHook(TablesRenderHook::TOOLBAR_AFTER, fn (): string => ($page = Livewire::current()) instanceof self && ConsoleV2::library()
                ? view('filament.v2.importing', ['config' => ConsoleAccess::readOnly() ? null : self::uploaderConfig(), 'compact' => true,
                    // While the group has what the list would show, a list with nothing under it says nothing ("No recordings yet", "Nothing to show here").
                    'feed' => $page->importing() + ['first' => $page->importing()['items'] !== [] || CaptureSessionsTable::emptyState($page, $page->getTable())['kind'] === 'empty']])->render() : '');
            // Since v2.0 (ui_v2.library): the quick filters right after the search field; since 2.0.0-p [Filters n] and
            // Sort & display, the view's name before the search, and the pills on a row of their own under it.
            FilamentView::registerRenderHook(TablesRenderHook::TOOLBAR_SEARCH_AFTER, fn (): string => Livewire::current() instanceof self && ConsoleV2::library() ? view('filament.v2.library-toolbar')->render() : '');
            FilamentView::registerRenderHook(TablesRenderHook::TOOLBAR_SEARCH_BEFORE, fn (): string => Livewire::current() instanceof self && ConsoleV2::library() ? view('filament.v2.library-title')->render() : '');
            FilamentView::registerRenderHook(TablesRenderHook::SELECTION_INDICATOR_ACTIONS_BEFORE, fn (): ViewContract => view(ConsoleV2::library() ? 'filament.v2.bulk-bar' : 'filament.library.bulk-bar'), scopes: self::class);
            // Since U9b: the new Library's Load more, under the list.
            FilamentView::registerRenderHook(TablesRenderHook::CONTENT_AFTER, fn (): string => ConsoleV2::library() ? view('filament.v2.library-more')->render() : '', scopes: self::class);
            // The live lists' one source (LiveList): a recording from another device or the sidebar shows without a reload.
            FilamentView::registerRenderHook(TablesRenderHook::CONTENT_AFTER, fn (): string => Livewire::current() instanceof self ? view('filament.v2.live-watch')->render() : '', scopes: self::class);
        }
    }

    /**
     * The Library as it stands (LiveList): every recording of the person's here, trashed ones too, so a recording that
     * comes from another device, is filed, moved, trashed or restored is drawn without a reload. Its moving rows have
     * their own quicker poll (v2Poll, the classic table's poll), so this check stays at its quiet pace.
     */
    protected function liveStampNow(): string
    {
        return LiveList::stamp(LiveList::recordings(CaptureSession::query()->withTrashed()->where('workspace_id', (int) CurrentWorkspace::id())->ofPerson()));
    }

    /** The row's star and Try again (LibraryRowActions): the list's cached rows are read again. */
    protected function libraryRowChanged(): void
    {
        $this->flushCachedTableRecords();
    }

    /** UX-22 (PLAN_V2_1_POLISH 3b): what a row's right-click menu can do here, by its ids in the one action list (resources/js/actions.json). */
    public const MENU_ACTIONS = ['recording.open', 'recording.transcribe', 'recording.pin', 'recording.important', 'recording.unread', 'recording.labels', 'label.new',
        'recording.moveToProject', 'file.rename', 'file.share', 'file.copyLink', 'file.shareWithPeople', 'file.sendToWhatsApp', 'recording.exportAs', 'recording.moveToTrash'];

    /**
     * Since 2.0.0-cf (row_menu_v2, ROW_MENU.md 5): the rows' one menu adds Select (it ticks the row) and For AI, with
     * screens › (the recording page's export, in a new tab), both the browser's own: menuAction never runs them.
     */
    public const ROW_MENU_ACTIONS = ['recording.select', 'recording.exportForAi'];

    /** UX-22: the recording a menu's dialog is for (Rename…, Share ›): the server's to say, never the browser's. */
    #[Locked]
    public ?string $menuRecord = null;

    /**
     * That recording as read in this request (not kept between requests): [its id, the recording or null].
     *
     * @var array{0: string|null, 1: CaptureSession|null}|null
     */
    protected ?array $menuRecordingRead = null;

    /**
     * What Audio only lists, as read in this request for Transcribe all… (not kept between requests).
     *
     * @var EloquentCollection<int, CaptureSession>|null
     */
    protected ?EloquentCollection $audioOnlyRead = null;

    /**
     * UX-22: the person's own selection while a menu's action runs for other rows, given back when it ends or is
     * cancelled (selected, deselected, and whether it was every page's).
     *
     * @var array{selected: list<string>, deselected: list<string>, tracking: bool}|null
     */
    #[Locked]
    public ?array $menuSelection = null;

    /**
     * UX-22: a pick in a row's right-click menu (filament.v2.context-menu) for the recordings it was opened on. Pin, Mark
     * as important and a label of Labels › are toggles decided here from what the recordings are now (on for all unless
     * every one is, the menu's own rule); Mark as unread takes back the person's own opens (contract 2.0.0-t), and once
     * every one is unread it is Mark as read; Move to project › moves them (value "none": out of any). Rename… (one), New
     * label…, Export › a format, Transcribe and Move to trash open, or run, the console's own actions for them (the
     * selection bar's, with their questions, checks and Undo); for one recording Share › Copy link (the share dialog),
     * Share with people… and Send to WhatsApp… open the recording page's (Copy link and WhatsApp only with its audio).
     * Only the person's own recordings of this workspace (the Library's query, read from the database; the browser's ids
     * are only asked about), at most LibraryOrganiser::MAX_BULK at a time (more: it says how many to unselect, and does
     * nothing), never from a read-only console or the classic Library. Open is the browser's (the row's own click).
     * $selection: the menu is the selection's own, which its actions clear as the selection bar's do; otherwise the
     * person's selection is left as it was.
     *
     * @param  array<int, mixed>  $ids
     */
    public function menuAction(string $action, array $ids, ?string $value = null, bool $selection = false): mixed
    {
        if (! ConsoleV2::library() || ConsoleAccess::readOnly() || ! in_array($action, self::MENU_ACTIONS, true)) {
            return null;
        }
        $asked = array_values(array_unique(array_filter(array_map(fn (mixed $id): string => is_scalar($id) ? (string) $id : '', $ids),
            fn (string $id): bool => $id !== '')));
        if (count($asked) > LibraryOrganiser::MAX_BULK) {
            Notification::make()->title(__('Up to :max at a time: unselect :count', ['max' => LibraryOrganiser::MAX_BULK, 'count' => count($asked) - LibraryOrganiser::MAX_BULK]))
                ->warning()->send();

            return null;
        }
        /** @var EloquentCollection<int, CaptureSession> $records */
        $records = $asked === [] ? new EloquentCollection : CaptureSessionResource::getEloquentQuery()->whereIn('id', $asked)->with('labels')->get();
        if ($records->isEmpty()) {
            return null;
        }
        $keys = $records->map(fn (CaptureSession $r): string => (string) $r->getKey())->values()->all();
        $value = is_string($value) ? trim($value) : null;
        $label = $value !== null ? mb_strtolower($value) : null;
        $one = count($keys) === 1 ? $records->first() : null;
        $keep = ! $selection;

        return match ($action) {
            'recording.pin' => $this->organise($keys, $records->every(fn (CaptureSession $r): bool => (bool) $r->pinned) ? 'unpin' : 'pin'),
            // row_menu_v2 says which (Mark as important "on", Remove important "off": both show for a mix); else a toggle.
            'recording.important' => $this->organise($keys, match ($value) {
                'on' => 'important',
                'off' => 'unimportant',
                default => $records->every(fn (CaptureSession $r): bool => (bool) $r->important) ? 'unimportant' : 'important',
            }),
            'recording.unread' => $this->markUnread($keys),
            'recording.labels' => $label === null || $label === '' ? null : $this->organise($keys,
                $records->every(fn (CaptureSession $r): bool => $r->labels->contains(fn ($l): bool => mb_strtolower((string) $l->label) === $label)) ? 'unlabel' : 'label', null, $value),
            'recording.moveToProject' => $value === null || $value === '' ? null : $this->organise($keys, 'move', $value === 'none' ? null : $value),
            'file.rename' => $one !== null ? $this->mountForRecord('menuRename', $one) : null,
            'file.copyLink' => $one !== null && ! $one->hasNoAudio() ? $this->mountForRecord('menuShare', $one) : null,
            'file.shareWithPeople' => $one !== null ? $this->mountForRecord('menuSend', $one) : null,
            'file.sendToWhatsApp' => $one !== null && ! $one->hasNoAudio() ? $this->mountForRecord('menuWhatsapp', $one) : null,
            // labels_v2: the label editor (App\Livewire\Labels\LabelWindows); the recordings go in the label it makes.
            'label.new' => LabelsV2::on() ? $this->dispatch('el-label-new', for: $keys) : $this->mountForMenu('labelInMenu', $keys, $keep),
            'recording.exportAs' => $value !== null && array_key_exists($value, CaptureSessionsTable::V2_EXPORT_FORMATS) ? $this->mountForMenu('exportInMenu'.ucfirst($value), $keys, $keep) : null,
            'recording.transcribe' => $this->mountForMenu('transcribeInMenu', $keys, $keep),
            'recording.moveToTrash' => $this->mountForMenu('trashFromMenu', $keys, $keep),
            default => null,
        };
    }

    /**
     * The menu's change of [$ids] through the API's bulk path (LibraryOrganiser::bulk: this workspace, the person's own),
     * quietly as the row's star; only a refusal says so.
     *
     * @param  list<string>  $ids
     */
    private function organise(array $ids, string $action, ?string $client = null, ?string $label = null): null
    {
        try {
            app(LibraryOrganiser::class)->bulk((int) CurrentWorkspace::id(), $ids, $action, $client, $label, auth()->user());
        } catch (ApiError $e) {
            Refusal::notice($e)->send();
        }
        $this->flushCachedTableRecords();

        return null;
    }

    /**
     * Mark as unread (contract 2.0.0-t, as DELETE /api/sessions/{id}/opened): only the person's own opens go, and
     * nobody else's; when none of [$ids] is opened it is Mark as read. The recordings themselves are not touched.
     *
     * @param  list<string>  $ids
     */
    private function markUnread(array $ids): null
    {
        $me = (int) auth()->id();
        $anyOpened = SessionOpen::query()->where('user_id', $me)->whereIn('capture_session_id', $ids)->exists();
        foreach ($ids as $id) {
            $anyOpened ? SessionOpen::unmark($id, $me) : SessionOpen::mark($id, $me);
        }
        $this->flushCachedTableRecords();

        return null;
    }

    /**
     * One of the selection bar's actions for what the menu was opened on: [$ids] become the table's selection for it
     * (its records are read through the table's own query), and it opens with its question, or runs when it has none.
     * With $keep (the menu of rows outside the selection) the person's own selection is given back when it ends or is
     * cancelled, and the browser is not told to clear it.
     *
     * @param  list<string>  $ids
     */
    private function mountForMenu(string $name, array $ids, bool $keep): mixed
    {
        $this->menuSelection = $keep ? ['selected' => array_values(array_map('strval', $this->selectedTableRecords)),
            'deselected' => array_values(array_map('strval', $this->deselectedTableRecords)), 'tracking' => $this->isTrackingDeselectedTableRecords] : null;
        $this->selectedTableRecords = $ids;
        $this->deselectedTableRecords = [];
        $this->isTrackingDeselectedTableRecords = false;

        return $this->mountAction($name, [], ['table' => true, 'bulk' => true]);
    }

    /** One recording's dialog from the menu (Rename…, Share ›): the page's own action for it. */
    private function mountForRecord(string $name, CaptureSession $record): mixed
    {
        $this->menuRecord = (string) $record->getKey();

        return $this->mountAction($name);
    }

    /** A menu's action for other rows has ended: the selection they replaced comes back. */
    public function unmountAction(bool|string|null $cancelParentActions = null): void
    {
        parent::unmountAction($cancelParentActions);
        if ($this->mountedActions === [] && $this->menuSelection !== null) {
            // Only what is still in the Library comes back (a row moved to trash meanwhile does not).
            $this->selectedTableRecords = $this->stillHere($this->menuSelection['selected']);
            $this->deselectedTableRecords = $this->stillHere($this->menuSelection['deselected']);
            $this->isTrackingDeselectedTableRecords = $this->menuSelection['tracking'];
            $this->menuSelection = null;
        }
    }

    /**
     * Which of [$ids] are still in the person's Library.
     *
     * @param  list<string>  $ids
     * @return list<string>
     */
    private function stillHere(array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $here = CaptureSessionResource::getEloquentQuery()->whereIn('id', $ids)->pluck('id')->map(fn ($id): string => (string) $id)->all();

        return array_values(array_filter($ids, fn (string $id): bool => in_array($id, $here, true)));
    }

    /** The selection bar's actions clear the selection when they end; a menu's for other rows leaves the person's alone. */
    public function deselectAllTableRecords(): void
    {
        if ($this->menuSelection === null) {
            parent::deselectAllTableRecords();
        }
    }

    /** The recording a menu's dialog is for: one of the person's own, in this workspace. */
    private function menuRecording(): CaptureSession
    {
        // Once a request: the Share dialog asks for it with each of its fields.
        if ($this->menuRecordingRead === null || $this->menuRecordingRead[0] !== $this->menuRecord) {
            $record = $this->menuRecord !== null ? CaptureSessionResource::getEloquentQuery()->find($this->menuRecord) : null;
            $this->menuRecordingRead = [$this->menuRecord, $record instanceof CaptureSession ? $record : null];
        }

        return $this->menuRecordingRead[1] ?? abort(404);
    }

    /**
     * Audio only's menu › Transcribe all… (the sidebar's place, LibraryNav.tsx): the recordings Audio only lists, the
     * newest 50 (Transcribe…'s most at a time), asked first with their count and minutes as Transcribe… asks.
     */
    public function transcribeAllAction(): Action
    {
        $records = function (): EloquentCollection {
            /** @var Builder<CaptureSession> $mine */
            $mine = CaptureSessionResource::getEloquentQuery();

            return $this->audioOnlyRead ??= app(LibraryFacets::class)->apply($mine, (int) CurrentWorkspace::id(), (int) CurrentWorkspace::userId(), [], null, null, 'not_transcribed')
                ->orderByDesc('started_at')->orderByDesc('id')->limit(CaptureSessionsTable::MAX_TRANSCRIBE)->get();
        };

        return Action::make('transcribeAll')->label(__('Transcribe all…'))
            ->visible(fn (): bool => ConsoleV2::library() && ! ConsoleAccess::readOnly())
            ->modalHeading(fn (): string => $records()->count() === 1 ? __('Transcribe this recording?') : __('Transcribe :count recordings?', ['count' => $records()->count()]))
            ->modalDescription(fn (): string => CaptureSessionsTable::transcribePlan($records())['words'])
            ->modalSubmitActionLabel(__('Transcribe'))
            ->modalSubmitAction(fn (Action $action): Action => $action->disabled(! CaptureSessionsTable::transcribePlan($records())['can']))
            ->action(function () use ($records): void {
                CaptureSessionsTable::transcribeNow($records());
                $this->audioOnlyRead = null;
                $this->flushCachedTableRecords();
            });
    }

    /** Rename… from a row's menu (UX-22): the row's own Rename. */
    public function menuRenameAction(): Action
    {
        return CaptureSessionsTable::renameAction()->name('menuRename')->record(fn (): CaptureSession => $this->menuRecording());
    }

    /** Share › Copy link (UX-22): the recording page's share dialog, which makes the link to copy. */
    public function menuShareAction(): Action
    {
        return SharingActions::share(fn (): CaptureSession => $this->menuRecording(), fn (): array => self::readyViewsOf($this->menuRecording()),
            fn (): bool => $this->menuRecording()->primaryRecording?->isReady() === true)
            // Named as the menu item that opens it.
            ->name('menuShare')->modalHeading(__('Copy link'))->visible(fn (): bool => ! ConsoleAccess::readOnly() && ! $this->menuRecording()->hasNoAudio());
    }

    /** Share › Share with people… (UX-22): Send to a teammate, as on the recording page. */
    public function menuSendAction(): Action
    {
        return SharingActions::send(fn (): CaptureSession => $this->menuRecording())->name('menuSend')->modalHeading(__('Share with people'))
            ->visible(fn (): bool => ! ConsoleAccess::readOnly());
    }

    /** Share › Send to WhatsApp… (UX-22): the recording page's panel (only with the recording's audio). */
    public function menuWhatsappAction(): Action
    {
        return WhatsAppActions::send(fn (): CaptureSession => $this->menuRecording(), name: 'menuWhatsapp');
    }

    /**
     * The views of [$session]'s transcript ready to share (the recording page's readyViews): none until it is done.
     *
     * @return list<string>
     */
    private static function readyViewsOf(CaptureSession $session): array
    {
        $final = $session->finalTranscript;
        if (! $final instanceof Transcript || $final->status !== TranscriptStatus::Completed) {
            return [];
        }
        $state = app(TranscriptViews::class)->state($final);

        return $state['status'] === 'ready' ? array_values(array_filter($state['available'], fn (string $v): bool => $state[$v] !== null)) : [];
    }

    /**
     * UX-22: what a row's right-click menu needs from the page (filament.v2.context-menu, read by
     * resources/js/context-menu-core.cjs): its actions from the one action list in the console's language, what can run
     * here, the person's labels and projects, the export formats and its own words.
     *
     * @return array{actions: list<array<string, mixed>>, runnable: list<string>, say: array<string, string>, labels: list<array{value: string, label: string}>,
     *     projects: list<array{value: string, label: string}>, formats: list<array{value: string, label: string}>, words: array<string, string>, max: int,
     *     rowMenu?: true, aiFormats?: list<array{value: string, label: string}>, aiExport?: string}
     */
    public function menuData(): array
    {
        $workspaceId = (int) CurrentWorkspace::id();
        $rowMenu = ConsoleV2::rowMenu();
        $ids = $rowMenu ? [...self::MENU_ACTIONS, ...self::ROW_MENU_ACTIONS] : self::MENU_ACTIONS;
        /** @var array{actions: list<array<string, mixed>>} $list */
        $list = json_decode((string) file_get_contents(resource_path('js/actions.json')), true);
        $actions = array_values(array_filter($list['actions'], fn (array $a): bool => in_array($a['id'] ?? null, $ids, true)));
        $say = [];
        foreach ([...$actions, ...($rowMenu ? [['label' => 'Remove important']] : [])] as $a) {
            foreach ([$a['label'] ?? null, $a['state']['on'] ?? null] as $words) {
                if (is_string($words) && trans()->has($words)) {
                    $say[$words] = __($words);
                }
            }
        }
        $readOnly = ConsoleAccess::readOnly();
        // Since 2.0.0-cf (row_menu_v2): the rows' one menu, its For AI formats and where they are made (the browser puts
        // in the recording and the format).
        $row = $rowMenu ? [
            'rowMenu' => true,
            'aiFormats' => [['value' => 'zip', 'label' => __('ZIP (.zip)')], ['value' => 'pdf', 'label' => __('PDF (.pdf)')]],
            'aiExport' => route('admin.sessions.ai-export', ['session' => '__session__', 'format' => '__format__']),
        ] : [];

        return [
            ...$row,
            'actions' => $actions,
            'runnable' => $readOnly ? ['recording.open'] : $ids,
            'say' => $say,
            'labels' => $readOnly ? [] : array_map(fn (array $l): array => ['value' => $l['label'], 'label' => $l['label']], app(LibraryOrganiser::class)->labels($workspaceId)),
            // Move to project › never offers an archived project (UX-09): nothing new goes into one.
            'projects' => $readOnly ? [] : Client::query()->where('workspace_id', $workspaceId)->where('user_id', CurrentWorkspace::userId())->whereNull('archived_at')->orderBy('name')->get(['id', 'name'])
                ->map(fn (Client $c): array => ['value' => (string) $c->id, 'label' => (string) $c->name])->values()->all(),
            'formats' => array_map(fn (string $format, string $label): array => ['value' => $format, 'label' => __($label)],
                array_keys(CaptureSessionsTable::V2_EXPORT_FORMATS), array_values(CaptureSessionsTable::V2_EXPORT_FORMATS)),
            'words' => ['many' => __(':count recordings'), 'noProject' => __('No project'), 'menu' => __('Recording actions'),
                'limit' => __('Up to :max at a time: unselect :count')],
            'max' => LibraryOrganiser::MAX_BULK,
        ];
    }

    /** The recording shown beside the list on wide screens (a plain click on a row picks it). */
    public function selectRecording(string $id): void
    {
        $this->selected = $id;
    }

    public function closeRecording(): void
    {
        $this->selected = null;
    }

    /** Send to WhatsApp from the drawer (the row's own is in its More menu). */
    public function drawerWhatsappAction(): Action
    {
        return WhatsAppActions::send(fn (): CaptureSession => $this->selectedRecording() ?? abort(404), name: 'drawerWhatsapp');
    }

    private function selectedRecording(): ?CaptureSession
    {
        if ($this->selected === null || $this->selected === '') {
            return null;
        }
        $session = CaptureSessionResource::getEloquentQuery()->with(['labels', 'markers'])->find($this->selected);

        return $session instanceof CaptureSession ? $session : null;
    }

    protected function getHeaderActions(): array
    {
        // Since 2.0.0-p (ui_v2.library) Record and Import are the sidebar's ● Record ▾, and the page has no header: its
        // name leads the one toolbar row.
        if (ConsoleAccess::readOnly() || ConsoleV2::library()) {
            return [];
        }

        return [
            // Opens the file picker of the drop zone below (several files at once, on phones too).
            Action::make('upload')
                ->label(__('Upload'))
                ->icon(Heroicon::OutlinedArrowUpTray)
                ->alpineClickHandler("\$dispatch('el-upload-pick')"),
        ];
    }

    /**
     * What the uploader needs: its routes, the batch choices (client, language) and the limits it checks before
     * sending anything. The Upload page uses the same.
     *
     * @return array<string, mixed>
     */
    public static function uploaderConfig(): array
    {
        return [
            'store' => route('admin.uploads.store'),
            'csrf' => csrf_token(),
            'clients' => collect(ProjectArchive::fileUnderOptions((int) CurrentWorkspace::id(), CurrentWorkspace::userId()))
                ->map(fn (string $name, int|string $id): array => ['value' => (string) $id, 'label' => $name])->values()->all(),
            'languages' => LanguageChoice::selectOptions(),
            'language' => Shell::preferences()['language'],
            'extensions' => array_keys(ConsoleUploads::EXTENSIONS),
            'maxBytes' => (int) config('echoledger.max_recording_bytes'),
            'nativeHashMaxBytes' => self::NATIVE_HASH_MAX_BYTES,
        ];
    }

    /** Since 2.0.0-p (ui_v2.library): no header, the list starts under the one toolbar row, which carries the heading. */
    public function getHeader(): ?ViewContract
    {
        return ConsoleV2::library() ? view('filament.v2.library-header') : parent::getHeader();
    }

    public function getTitle(): string|Htmlable
    {
        // Since W-213 the classic Library's title in the console's language too (English reads exactly as before).
        return ConsoleV2::library() ? __('Library') : __((string) parent::getTitle());
    }

    /** A list page is the top of its section: no "Sessions > List" trail (C3). */
    public function getBreadcrumbs(): array
    {
        return [];
    }
}
