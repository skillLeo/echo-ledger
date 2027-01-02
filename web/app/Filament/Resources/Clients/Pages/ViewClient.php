<?php

declare(strict_types=1);

namespace App\Filament\Resources\Clients\Pages;

use App\Enums\SessionStatus;
use App\Enums\SourceApp;
use App\Exceptions\ApiError;
use App\Filament\Admin\Pages\ApiCredentials;
use App\Filament\Auth\EditProfile;
use App\Filament\Concerns\DropsRecordings;
use App\Filament\Concerns\FollowsLiveList;
use App\Filament\Concerns\LibraryRowActions;
use App\Filament\Concerns\RatesAnswers;
use App\Filament\Pages\RequestLinksPage;
use App\Filament\Pages\Upload;
use App\Filament\Resources\CaptureSessions\CaptureSessionResource;
use App\Filament\Resources\CaptureSessions\Tables\CaptureSessionsTable;
use App\Filament\Resources\Clients\ClientResource;
use App\Filament\Support\AllProjectsV2;
use App\Filament\Support\ConsoleDates;
use App\Filament\Support\ConsoleV2;
use App\Filament\Support\LiveList;
use App\Filament\Support\MemberAvatars;
use App\Filament\Support\Notice as Notification;
use App\Filament\Support\PlanLock;
use App\Filament\Support\ProjectArchive;
use App\Filament\Support\ProjectLookField;
use App\Filament\Support\ProjectMembers;
use App\Filament\Support\ProjectPageV2;
use App\Filament\Support\Refusal;
use App\Filament\Support\SharingActions;
use App\Filament\Support\Shell;
use App\Filament\Support\StopsSharing;
use App\Jobs\RefreshClientBriefJob;
use App\Livewire\Shell\Sidebar;
use App\Livewire\Submissions;
use App\Models\CallNote;
use App\Models\CaptureSession;
use App\Models\Client;
use App\Models\ClientBrief;
use App\Models\ClientFile;
use App\Models\ClientMemoryItem;
use App\Models\FilingRule;
use App\Models\Scopes\WorkspaceScope;
use App\Models\Screen;
use App\Models\User;
use App\Services\ClientAi\ClientWorkspace;
use App\Services\Entitlements\Entitlements;
use App\Services\Projects\FilingRules;
use App\Services\Projects\ProjectLooks as Looks;
use App\Services\Projects\ProjectOverview;
use App\Services\Projects\ProjectTree;
use App\Services\SettingsRepository;
use App\Services\Sharing\LinkYes;
use App\Services\Titles\TitleSql;
use App\Services\TranscriptExporter;
use App\Services\Usage\AskOnce;
use App\Services\Workspaces\ConsoleAccess;
use App\Services\Workspaces\PlanLimits;
use App\Support\PlaceNames;
use App\Support\UrduText;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Pages\ViewRecord;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\HtmlString;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Livewire\WithFileUploads;

/**
 * A project's page (v1.4 client workspace, a project since v1.5), as the apps show it: Overview (AI notes, the budget,
 * the brief, the memory, the latest call notes, Copy for AI), Recordings (its subfolders, search and sort), Files
 * (documents and pasted instructions), Ask and Rules (filing rules). Everything goes through the same services as the
 * API: App\Services\ClientAi\ClientWorkspace, App\Services\Projects\ProjectTree and FilingRules.
 */
class ViewClient extends ViewRecord
{
    use DropsRecordings, FollowsLiveList, LibraryRowActions, RatesAnswers, StopsSharing, WithFileUploads;

    protected static string $resource = ClientResource::class;

    /** English, as the keys of their words in the console's language (the views pass them through __()). */
    public const TABS = ['overview' => 'Overview', 'recordings' => 'Recordings', 'screens' => 'Screens', 'files' => 'Files', 'ask' => 'Ask', 'rules' => 'Rules'];

    /**
     * projects_v2 (PROJECTS_REDESIGN.md 3, the apps' seven tabs): a new Overview first; the old one (the brief, AI notes,
     * memory and call notes) is Memory & instructions; the filing rules and keeping move to Settings. Members joins for
     * the person's own. Screens is not one of them: a recording's screens are on its own page.
     */
    public const TABS_V2 = ['overview' => 'Overview', 'recordings' => 'Recordings', 'files' => 'Files', 'ask' => 'Ask',
        'memory' => 'Memory & instructions'];

    /** The Screens tab (v1.5) shows the screens of this many recordings, newest first. */
    public const SCREEN_RECORDINGS = 30;

    /** How the Recordings tab sorts (v1.5). */
    public const SORTS = ['newest' => 'Newest first', 'oldest' => 'Oldest first', 'title' => 'By title', 'longest' => 'Longest first'];

    /** Rule kinds as the Rules tab offers them. */
    public const RULE_KINDS = ['title' => 'Title contains', 'app' => 'App is', 'contact' => 'Caller is (phone or email)'];

    /** The memory, grouped as the apps show it. */
    public const MEMORY_GROUPS = ['decision' => 'Decisions', 'question' => 'Open questions', 'change' => 'Changes', 'scope' => 'Scope'];

    /** How often the page refreshes while the brief, a file or call notes are being made. */
    public const POLL = '5s';

    #[Url]
    public string $tab = 'overview';

    /** @var TemporaryUploadedFile|null a document dropped or chosen on Files */
    public $upload = null;

    public string $instructions = '';

    public string $instructionsName = '';

    public string $memoryKind = 'decision';

    public string $memoryText = '';

    public string $question = '';

    /** Search in the project's recordings (v1.5): title, caller or transcript words. */
    #[Url(as: 'q')]
    public string $search = '';

    #[Url]
    public string $sort = 'newest';

    /** Recordings: also those of the project's subfolders, at every level (the apps' "Include its folders"). */
    public bool $withFolders = false;

    /**
     * projects_v2 Settings, as the desktop's: the project's name, its line, its colour ('' = the one its name gives) and
     * its icon ('' = its initials).
     */
    public string $settingsName = '';

    public string $settingsDescription = '';

    public string $settingsColour = '';

    public string $settingsIcon = '';

    /**
     * The rows the Recordings or Files tab drew last, by that list's shape (tab, search, order, folders): a row that is
     * new since then is drawn with a short highlight. Null before the list is drawn, or after its shape changed.
     *
     * @var array{shape: string, ids: list<string>}|null
     */
    #[Locked]
    public ?array $liveSeen = null;

    public string $ruleKind = 'title';

    public string $ruleValue = '';

    public string $askLanguage = 'en';

    /**
     * The answer, set only by ask() on the server: locked, so a report always carries the answer that was given.
     *
     * @var array{answer: string, citations: list<array<string, mixed>>}|null
     */
    #[Locked]
    public ?array $answer = null;

    public ?string $askError = null;

    /**
     * depth() as this request read it, by project and the folder it is in: Filament asks for each action it draws, and
     * a private property is read afresh at every request.
     *
     * @var array<string, int>
     */
    private array $depths = [];

    /**
     * The person's project tree (ProjectTree::parents) as this request read it, by the folder the project is in: the
     * depth, the live check and the folders' lists read it once a request, and again after the project moved.
     *
     * @var array<string, array<string, string|null>>
     */
    private array $trees = [];

    /**
     * members() as this request read it (a private property is read afresh at every request).
     *
     * @var array{people: list<array{who: string, name: string|null, email: string|null, person: User|null, how: string}>, anyone: array{who: string, how: string}|null, links: list<array{id: string, who: string, about: string}>, shared: bool}|null
     */
    private ?array $memberRows = null;

    public function mount(int|string $record): void
    {
        parent::mount($record);
        // projects_v2: the filing rules are in Settings now, so an old link to Rules opens them there; one to Screens opens
        // Recordings, whose recordings show their screens on their own pages.
        if (ConsoleV2::projectsV2() && in_array($this->tab, ['rules', 'screens'], true)) {
            $this->tab = $this->tab === 'rules' ? 'settings' : 'recordings';
        }
        if (! array_key_exists($this->tab, $this->tabs())) {
            $this->tab = 'overview';
        }
        $this->fillSettings();
    }

    public function getTitle(): string
    {
        return $this->client()->name;
    }

    /** projects_v2: the project's mark before its name, and the name a button that renames it. */
    public function getHeading(): string|Htmlable
    {
        if (! ConsoleV2::projectsV2()) {
            return $this->getTitle();
        }
        $client = $this->client();
        $mark = Blade::render('<x-el.v2.project-icon :project="$project" size="lg" class="v2-pp-mark" />', ['project' => $client]);
        $name = '<bdi dir="auto">'.e($client->name).'</bdi>';
        $words = e(__('Rename'));

        return new HtmlString('<span class="v2-pp-head">'.$mark.(ConsoleAccess::readOnly() || $client->archived_at !== null ? '<span class="v2-pp-name">'.$name.'</span>'
            : '<button type="button" class="v2-pp-name" wire:click="mountAction(\'renameProject\')" title="'.$words.'" data-project-rename>'.$name.'</button>').'</span>');
    }

    public function getSubheading(): string|Htmlable
    {
        // projects_v2, as the desktop's header: the project's line (its description, 2.0.0-cd) when it has one, then the
        // card's line on All projects, its folders' recordings and files included, and beside it the member avatars.
        if (ConsoleV2::projectsV2()) {
            $ids = $this->withDescendants();
            $recordings = $this->folderRecordings($ids);
            $line = AllProjectsV2::line((clone $recordings)->count(), ClientFile::query()->whereIn('client_id', $ids)->count(),
                ($last = (clone $recordings)->max('started_at')) !== null ? (string) $last : null);
            $description = Looks::description($this->client()->description);
            $line = '<span class="v2-pp-line" data-project-line>'.e($line).'</span>';
            $stack = $this->memberAvatars();

            return new HtmlString(($description !== null ? '<span class="v2-pp-desc" dir="auto" data-project-description>'.e($description).'</span>' : '')
                .($stack === null ? $line : '<span class="v2-pp-meta">'.$line.trim(Blade::render('<x-el.v2.avatar-stack :stack="$stack" size="md" />', ['stack' => $stack])).'</span>'));
        }
        $count = $this->client()->captureSessions()->count();
        $last = $this->client()->captureSessions()->max('started_at');
        $zone = app(SettingsRepository::class)->consoleTimezone();

        return match (true) {
            $count === 0 => __('No recordings yet'),
            default => ($count === 1 ? __(':n recording', ['n' => 1]) : __(':n recordings', ['n' => $count])).' · '
                .__('Last call :date', ['date' => ConsoleDates::day(Carbon::parse((string) $last, 'UTC')->setTimezone($zone))]),
        };
    }

    protected function getHeaderActions(): array
    {
        if (ConsoleV2::projectsV2()) {
            return $this->headerActionsV2();
        }

        return [
            SharingActions::share(fn (): Client => $this->client(), fn (): array => []),
            ActionGroup::make([
                Action::make('newSubfolder')->label(__('New subfolder'))->icon(Heroicon::OutlinedFolderPlus)
                    ->url(fn (): string => ClientResource::getUrl('create', ['parent' => $this->client()->id]))
                    // Nothing new goes into an archived project (UX-09).
                    ->visible(fn (): bool => $this->depth() < Client::MAX_DEPTH && $this->client()->archived_at === null),
                SharingActions::send(fn (): Client => $this->client()),
                SharingActions::sentTo(fn (): Client => $this->client()),
                SharingActions::renameProject(),
                SharingActions::moveProject(),
                ProjectArchive::action(),
                EditAction::make()->label(__('Settings'))->icon(Heroicon::OutlinedCog6Tooth),
                SharingActions::deleteProject(fn () => $this->redirect(ClientResource::getUrl('index'))),
            ])->icon(Heroicon::OutlinedEllipsisVertical)->color('gray'),
        ];
    }

    /**
     * projects_v2: Request files, Share and Record here (the one primary button: a voice note or a file that goes into
     * this project), then the menu: New subfolder, Send to a teammate, Sent to, Rename, Move, Archive and Delete.
     *
     * @return list<Action|ActionGroup>
     */
    private function headerActionsV2(): array
    {
        $open = fn (): bool => ! ConsoleAccess::readOnly() && $this->client()->archived_at === null;

        return [
            Action::make('requestFiles')->label(__('Request files'))->icon(Heroicon::OutlinedInboxArrowDown)->color('gray')
                ->tooltip(__('A link anyone can use to send you voice notes and files'))
                ->url(fn (): string => RequestLinksPage::getUrl(['action' => 'create', 'actionArguments' => ['project' => $this->client()->id]]))
                ->visible(fn (): bool => $open() && RequestLinksPage::canAccess())->extraAttributes(['data-project-request' => true]),
            SharingActions::share(fn (): Client => $this->client(), fn (): array => []),
            Action::make('recordHere')->label(__('Record here'))->icon(Heroicon::OutlinedMicrophone)
                ->tooltip(__('A voice note or a file that goes into this project'))
                ->url(fn (): string => Upload::getUrl(['record' => 1, 'project' => $this->client()->id]))
                ->visible(fn (): bool => $open() && Upload::canAccess())->extraAttributes(['data-project-record' => true]),
            ActionGroup::make([
                // As the desktop's project menu: the brief, the memory and the latest call notes as one text, copied here.
                Action::make('copyForAi')->label(__('Copy for AI'))->icon(Heroicon::OutlinedClipboardDocument)
                    ->tooltip(__('The brief, the memory and the latest call notes, to paste into a chat.'))
                    ->alpineClickHandler('(async () => { let ok = true; try { await navigator.clipboard.writeText(await $wire.bundle()) } catch (e) { ok = false } $wire.copiedForAi(ok) })()')
                    ->extraAttributes(['data-project-copy-ai' => true]),
                // Its mark: the colour (the 6 the apps draw) and the icon (the 30 of the shared list, or its initials).
                Action::make('changeLook')->label(__('Change icon'))->icon(Heroicon::OutlinedSwatch)
                    ->modalHeading(__('Change icon'))->modalWidth('md')
                    ->fillForm(fn (): array => ['color_token' => in_array($this->client()->color_token, Looks::COLOR_TOKENS, true) ? $this->client()->color_token : null,
                        'icon' => in_array($this->client()->icon, Looks::ICONS, true) ? $this->client()->icon : null])
                    ->schema([ProjectLookField::make('color_token')->label(__('Colour'))->iconField('icon')->projectName(fn (): string => (string) $this->client()->name),
                        ProjectLookField::icon()])
                    ->modalSubmitActionLabel(__('Save'))
                    ->action(fn (array $data) => $this->saveLook($data['color_token'] ?? null, $data['icon'] ?? null))
                    ->visible($open)->extraAttributes(['data-project-change-look' => true]),
                Action::make('newSubfolder')->label(__('New subfolder'))->icon(Heroicon::OutlinedFolderPlus)
                    ->url(fn (): string => ClientResource::getUrl('create', ['parent' => $this->client()->id]))
                    ->visible(fn (): bool => $this->depth() < Client::MAX_DEPTH && $this->client()->archived_at === null),
                SharingActions::send(fn (): Client => $this->client()),
                SharingActions::sentTo(fn (): Client => $this->client()),
                SharingActions::renameProject(),
                SharingActions::moveProject(),
                ProjectArchive::action(),
                SharingActions::deleteProject(fn () => $this->redirect(ClientResource::getUrl('index'))),
            ])->icon(Heroicon::OutlinedEllipsisVertical)->color('gray')->tooltip(__('More')),
        ];
    }

    /** projects_v2: the menu's Copy for AI says what happened, as the Memory tab's button does. */
    public function copiedForAi(bool $ok): void
    {
        $notice = Notification::make()->title($ok ? __('Copied to the clipboard') : __('Copy failed'));
        ($ok ? $notice->success() : $notice->danger())->send();
    }

    /** projects_v2: the Overview's View all: Recordings with its folders' recordings, as the Overview counts them. */
    public function viewAllRecordings(): void
    {
        $this->withFolders = count($this->withDescendants()) > 1;
        $this->setTab('recordings');
    }

    /** projects_v2: the Overview's Ask box: the question in Ask, answered there. */
    public function askFromOverview(): void
    {
        $this->setTab('ask');
        $this->ask();
    }

    /** projects_v2 Settings: keep the project's recordings forever, or let Keep recordings for apply again. */
    public function toggleKeepForever(): void
    {
        if (ConsoleAccess::readOnly() || ! ConsoleV2::projectsV2()) {
            return;
        }
        $client = $this->client();
        $client->update(['keep_forever' => ! $client->keep_forever]);
        Notification::make()->title(__('Saved'))->success()->send();
    }

    /** projects_v2 Settings: the form's fields from the project as it is. */
    private function fillSettings(): void
    {
        $client = $this->client();
        $this->settingsName = (string) $client->name;
        $this->settingsDescription = (string) $client->description;
        $this->settingsColour = in_array($client->color_token, Looks::COLOR_TOKENS, true) ? (string) $client->color_token : '';
        $this->settingsIcon = in_array($client->icon, Looks::ICONS, true) ? (string) $client->icon : '';
        $this->resetValidation(['settingsName', 'settingsDescription', 'settingsColour', 'settingsIcon']);
    }

    /**
     * projects_v2 Settings, as the desktop's: the name, the line, the colour and the icon in one change. An empty name says so
     * under it; a name another of the person's projects there has too, the same. A colour never chosen stays unchosen,
     * so it still follows the name.
     */
    public function saveSettings(): void
    {
        if (ConsoleAccess::readOnly() || ! ConsoleV2::projectsV2() || $this->client()->archived_at !== null) {
            return;
        }
        $this->validate([
            'settingsName' => ['required', 'string', 'max:120'],
            'settingsDescription' => Looks::descriptionRules(),
            'settingsColour' => ['nullable', 'string', 'in:'.implode(',', Looks::COLOR_TOKENS)],
            'settingsIcon' => ['nullable', 'string', 'in:'.implode(',', Looks::ICONS)],
        ], [], self::fieldNames(['settingsName' => 'name', 'settingsDescription' => 'description', 'settingsColour' => 'colour', 'settingsIcon' => 'icon']));
        $name = trim($this->settingsName);
        $changes = ['name' => $name, 'description' => Looks::description($this->settingsDescription), 'color_token' => $this->settingsColour !== '' ? $this->settingsColour : null,
            'icon' => $this->settingsIcon !== '' ? $this->settingsIcon : null];
        if (! $this->placeProject($changes, 'settingsName')) {
            return;
        }
        $this->fillSettings();
        Notification::make()->title(__('Saved'))->success()->send();
    }

    /** projects_v2: the menu's Change icon, its colour (null: the one its name gives) and its icon (null: its initials). */
    public function saveLook(?string $token, ?string $icon = null): void
    {
        if (ConsoleAccess::readOnly() || ! ConsoleV2::projectsV2() || ($token !== null && ! in_array($token, Looks::COLOR_TOKENS, true))
            || ($icon !== null && ! in_array($icon, Looks::ICONS, true))) {
            return;
        }
        if ($this->placeProject(['color_token' => $token, 'icon' => $icon], null)) {
            $this->fillSettings();
            Notification::make()->title(__('Saved'))->success()->send();
        }
    }

    /**
     * Saves changes to the project with the other changes of the workspace's projects waiting, as Rename does
     * (ProjectTree::place); a name must be free among its siblings. A refusal is said under `$field`, else as a toast.
     *
     * @param  array<string, mixed>  $changes
     */
    private function placeProject(array $changes, ?string $field): bool
    {
        $record = $this->client();
        $tree = app(ProjectTree::class);
        try {
            $tree->place($record->workspace_id, function () use ($record, $changes, $tree): Client {
                $record->refresh();
                if (isset($changes['name']) && $changes['name'] !== $record->name) {
                    $tree->assertNameFree($record->workspace_id, $record->parent_id, (string) $changes['name'], $record->id);
                }
                $record->update($changes);

                return $record;
            });
        } catch (ApiError $e) {
            if ($field !== null) {
                $this->addError($field, $e->said());
            } else {
                Refusal::notice($e)->send();
            }

            return false;
        }
        $this->dispatch('refresh-sidebar')->to(Sidebar::class);

        return true;
    }

    public function content(Schema $schema): Schema
    {
        // Since v1.6 (P4.2): the projects in a column beside the project, as in the desktop app. In the new frame the
        // Projects panel is that tree (docs/PLAN_NAV_3_LEVELS.md: never the same thing at two levels), so the page shows
        // the project alone (FIX-09, W-244); classic keeps its column.
        $frame = ConsoleV2::frame();

        return $schema->components([
            Group::make([
                View::make('filament.shell.column')->visible(! $frame)
                    ->viewData(fn (): array => ['projects' => Shell::projects(), 'currentProject' => (string) $this->client()->id]),
                View::make('filament.clients.workspace')->viewData(fn (): array => $this->workspaceData()),
            ])->extraAttributes(['class' => $frame ? 'el-project-with-col' : 'el-with-col el-project-with-col']),
        ]);
    }

    public function setTab(string $tab): void
    {
        if (array_key_exists($tab, $this->tabs())) {
            $this->tab = $tab;
        }
        // Settings shows the project as it is now (a rename from the header, another app's change).
        if ($tab === 'settings') {
            $this->fillSettings();
        }
    }

    /**
     * The tabs: the new look adds Members (UX-09, the apps' MembersTab) to the person's own project.
     *
     * @return array<string, string>
     */
    private function tabs(): array
    {
        $mine = $this->client()->user_id === auth()->id();
        // Since 2.0.0-cc: what came through the project's request links, for its maker while request_messages is on;
        // right after Files in both layouts, as in the apps.
        $submissions = $mine && Submissions::shownTo() ? ['submissions' => 'Submissions'] : [];
        if (ConsoleV2::projectsV2()) {
            return self::afterFiles(self::TABS_V2, $submissions) + ($mine ? ['members' => 'Members'] : []) + ['settings' => 'Settings'];
        }

        return self::afterFiles(self::TABS, $submissions) + (ConsoleV2::library() && $mine ? ['members' => 'Members'] : []);
    }

    /**
     * The tabs with some more right after Files.
     *
     * @param  array<string, string>  $tabs
     * @param  array<string, string>  $more
     * @return array<string, string>
     */
    private static function afterFiles(array $tabs, array $more): array
    {
        $at = (int) array_search('files', array_keys($tabs), true) + 1;

        return array_slice($tabs, 0, $at, true) + $more + array_slice($tabs, $at, null, true);
    }

    /**
     * projects_v2: the header's member avatars (MemberAvatars), the people its Members tab shows: so only on the
     * person's own project, as that tab, and only while someone else can open it.
     *
     * @return array{faces: list<array{name: string, look: array{photo: string|null, initials: string, color: int}}>, more: int, moreLabel: string|null, label: string}|null
     */
    private function memberAvatars(): ?array
    {
        $me = auth()->user();

        return $me instanceof User && $this->client()->user_id === $me->id ? MemberAvatars::of($this->members(), $me) : null;
    }

    /**
     * Who can open the project, as the Members tab lists them (ProjectMembers), read once a request: the header's
     * avatars and the tab draw the same rows.
     *
     * @return array{people: list<array{who: string, name: string|null, email: string|null, person: User|null, how: string}>, anyone: array{who: string, how: string}|null, links: list<array{id: string, who: string, about: string}>, shared: bool}
     */
    private function members(): array
    {
        return $this->memberRows ??= ProjectMembers::of($this->client(), self::person());
    }

    // ---- Overview ----------------------------------------------------------------------------------------------

    /** The upgrade sheet for AI notes (since v1.6): what they do, the plans side by side, Request upgrade. */
    public function upgradeAiNotesAction(): Action
    {
        return PlanLock::sheet('upgradeAiNotes', 'ai_notes', __('AI notes'));
    }

    /** The upgrade sheet for screen moments (since v1.6.2), from the Screens tab when the plan leaves them out. */
    public function upgradeScreensAction(): Action
    {
        return PlanLock::sheet('upgradeScreens', 'screen_moments', __('Screen moments'));
    }

    /**
     * Without AI notes in the plan (since v1.6.2) the switch, Make again, Add (memory) and Ask stay visible and open
     * the upgrade sheet instead; the server still refuses the work itself (403 feature_not_in_plan).
     */
    private function sheetIfAiLocked(): bool
    {
        if (PlanLock::allows('ai_notes')) {
            return false;
        }
        $this->mountAction('upgradeAiNotes');

        return true;
    }

    /** AI notes on or off: off means no call notes and no memory lines by themselves; other things still ask the AI. */
    public function toggleAiNotes(): void
    {
        if ($this->sheetIfAiLocked()) {
            return;
        }
        $client = $this->client();
        $client->update(['ai_notes' => ! $client->ai_notes]);
        Notification::make()->title($client->ai_notes ? __('AI notes are on for :name', ['name' => $client->name]) : __('AI notes are off for :name', ['name' => $client->name]))->success()->send();
    }

    /** The edit form of the brief: the goal on one line, every other section one line per item. */
    /** The one question before the project's share links show what comes in by itself (LinkYes), with how many came before. */
    public function showWhatComesAction(): Action
    {
        return Action::make('showWhatComes')
            ->label(__('Show them…'))
            ->visible(fn (): bool => $this->saysLinkYes())
            ->requiresConfirmation()
            ->color('primary')
            ->modalIcon(Heroicon::OutlinedLink)
            ->modalHeading(__('Show recordings that come in by themselves?'))
            ->modalDescription(fn (): string => trans_choice("{0} The project's share links then show every new one.|{1} The project's share links then show every new one, and also the one that is there now.|[2,*] The project's share links then show every new one, and also the :count that are there now.",
                $waiting = app(LinkYes::class)->waiting($this->client()), ['count' => $waiting]))
            ->modalSubmitActionLabel(__('Show them'))
            ->action(function (): void {
                app(LinkYes::class)->say($this->client(), true);
                Notification::make()->title(__('Saved'))->success()->send();
            });
    }

    /** Takes that yes back: from now on the links show only what was put into the project by hand. */
    public function stopShowingWhatComes(): void
    {
        if ($this->saysLinkYes()) {
            app(LinkYes::class)->say($this->client(), false);
            Notification::make()->title(__('Saved'))->success()->send();
        }
    }

    private function saysLinkYes(): bool
    {
        return ! ConsoleAccess::readOnly() && $this->client()->user_id === auth()->id();
    }

    public function editBriefAction(): Action
    {
        return Action::make('editBrief')
            ->label(__('Edit'))
            ->modalHeading(__('Edit the brief'))
            ->modalDescription(__('Once you edit the brief it is not rewritten by itself; Make again replaces it.'))
            ->modalWidth('2xl')
            ->fillForm(function (): array {
                $sections = ClientBrief::clean($this->brief()->sections);
                $data = ['goal' => $sections['goal']];
                foreach (array_slice(ClientBrief::SECTIONS, 1) as $key) {
                    $data[$key] = implode("\n", $sections[$key]);
                }

                return $data;
            })
            ->schema([
                TextInput::make('goal')->label(__('Goal'))->maxLength(300),
                ...array_map(fn (string $key): Textarea => Textarea::make($key)->label(__(ucfirst($key)))->rows(3)
                    ->helperText($key === 'scope' ? __('One line per item.') : null), array_slice(ClientBrief::SECTIONS, 1)),
            ])
            ->modalSubmitActionLabel(__('Save'))
            ->action(function (array $data): void {
                $sections = ['goal' => (string) ($data['goal'] ?? '')];
                foreach (array_slice(ClientBrief::SECTIONS, 1) as $key) {
                    $sections[$key] = preg_split('/\R/u', (string) ($data[$key] ?? '')) ?: [];
                }
                $client = $this->client();
                $brief = ClientBrief::query()->firstOrNew(['client_id' => $client->id]);
                $brief->fill(['workspace_id' => $client->workspace_id, 'sections' => ClientBrief::clean($sections), 'edited' => true, 'status' => 'ready', 'error' => null])->save();
                Notification::make()->title(__('Brief saved'))->success()->send();
            });
    }

    /** Make again: from the files (or the calls), replacing an edited brief; done on the queue. */
    /** [$hasAsked]: the page asked first, as it does about a brief that a person changed. One that was changed since is shown, and nothing else happens. */
    public function remakeBrief(bool $hasAsked = false): void
    {
        if ($this->sheetIfAiLocked()) {
            return;
        }
        $client = $this->client();
        try {
            app(ClientWorkspace::class)->assertCanWriteNotes($client->workspace_id);
        } catch (ApiError $e) {
            Refusal::notice($e)->warning()->send();

            return;
        }
        $brief = ClientBrief::query()->firstOrNew(['client_id' => $client->id]);
        if ($brief->edited && ! $hasAsked) {
            return;
        }
        $brief->fill(['workspace_id' => $client->workspace_id, 'sections' => $brief->sections ?? ClientBrief::emptySections(), 'status' => 'working', 'error' => null])->save();
        RefreshClientBriefJob::dispatch($client->id, true);
    }

    public function addMemory(): void
    {
        if ($this->sheetIfAiLocked()) {
            return;
        }
        $this->validate([
            'memoryKind' => ['required', 'in:'.implode(',', ClientMemoryItem::KINDS)],
            'memoryText' => ['required', 'string', 'max:500'],
        ], [], self::fieldNames(['memoryText' => 'line', 'memoryKind' => 'kind']));
        $client = $this->client();
        if (! app(PlanLimits::class)->allows($client->workspace_id, 'ai_notes')) {
            Notification::make()->title(Refusal::words(Entitlements::locked('ai_notes')))->url(EditProfile::settingsUrl('plan'))->warning()->send();

            return;
        }
        ClientMemoryItem::query()->create([
            'workspace_id' => $client->workspace_id,
            'client_id' => $client->id,
            'kind' => $this->memoryKind,
            'text' => trim($this->memoryText),
            'happened_on' => now(app(SettingsRepository::class)->consoleTimezone())->toDateString(),
            'pinned' => false,
            'source_type' => 'user',
        ]);
        $this->memoryText = '';
    }

    public function togglePinMemory(string $id): void
    {
        $item = $this->memoryItem($id);
        $item?->update(['pinned' => ! $item->pinned]);
    }

    public function removeMemory(string $id): void
    {
        // Again when the database stops it for the notes of its call, as in the apps.
        DB::transaction(fn () => $this->memoryItem($id)?->delete(), attempts: 3);
    }

    /** "Copy for AI": the brief, the memory and the latest call notes as one text. */
    public function bundle(): string
    {
        return app(ClientWorkspace::class)->bundle($this->client());
    }

    // ---- Files -------------------------------------------------------------------------------------------------

    /** A document dropped or chosen: stored encrypted, its text read on the queue. */
    public function updatedUpload(): void
    {
        $this->validate(['upload' => ['required', 'file', 'max:'.(ClientWorkspace::MAX_FILE_BYTES / 1024)]], [], self::fieldNames(['upload' => 'file']));
        $upload = $this->upload;
        if (! $upload instanceof TemporaryUploadedFile) {
            return;
        }
        try {
            $file = app(ClientWorkspace::class)->addFile($this->client(), $upload, (int) auth()->id());
            Notification::make()->title(__('Added :name', ['name' => $file->name]))->body(__('Its text is being read for the brief and Ask.'))->success()->send();
        } catch (ApiError $e) {
            $this->addError('upload', $e->said());
        } finally {
            $upload->delete();
            $this->upload = null;
        }
    }

    public function addInstructions(): void
    {
        $this->validate([
            'instructions' => ['required', 'string', 'max:100000'],
            'instructionsName' => ['nullable', 'string', 'max:200'],
        ], [], self::fieldNames(['instructions' => 'instructions', 'instructionsName' => 'name']));
        app(ClientWorkspace::class)->addInstructions($this->client(), $this->instructions, $this->instructionsName ?: null, (int) auth()->id());
        $this->instructions = '';
        $this->instructionsName = '';
        Notification::make()->title(__('Instructions added'))->success()->send();
    }

    public function removeFileAction(): Action
    {
        return Action::make('removeFile')
            ->requiresConfirmation()
            ->color('danger')
            ->modalHeading(__('Remove this file?'))
            ->modalDescription(fn (array $arguments): string => ClientFile::query()->where('client_id', $this->client()->id)->find($arguments['file'] ?? null)?->request_submission_id !== null
                ? __('It came with a request message and stays with it in Submissions. Only the copy in this project is deleted.')
                : __('The file and the text read from it are deleted. The brief keeps what it has until it is made again.'))
            ->modalSubmitActionLabel(__('Remove'))
            ->action(function (array $arguments): void {
                $file = ClientFile::query()->where('client_id', $this->client()->id)->find($arguments['file'] ?? null);
                if ($file instanceof ClientFile) {
                    app(ClientWorkspace::class)->deleteFile($file);
                    Notification::make()->title(__('Removed :name', ['name' => $file->name]))->success()->send();
                }
            });
    }

    // ---- Ask ---------------------------------------------------------------------------------------------------

    public function ask(): void
    {
        if ($this->sheetIfAiLocked()) {
            return;
        }
        $this->validate([
            'question' => ['required', 'string', 'min:3', 'max:500'],
            'askLanguage' => ['required', 'in:en,roman_urdu'],
        ], [], self::fieldNames(['question' => 'question']));
        $this->askError = null;
        $this->forgetFeedback();
        try {
            $client = $this->client();
            $this->answer = AskOnce::answer(['project', $client->user_id, $client->workspace_id, $client->id, $this->askLanguage], $this->question, null,
                fn (): array => app(ClientWorkspace::class)->ask($client, trim($this->question), $this->askLanguage));
        } catch (ApiError $e) {
            $this->answer = null;
            $this->askError = $e->said();
        }
    }

    // ---- Rules (v1.5) ------------------------------------------------------------------------------------------

    public function addRule(): void
    {
        $this->validate([
            'ruleKind' => ['required', 'in:'.implode(',', FilingRule::KINDS)],
            'ruleValue' => ['required', 'string', 'max:120'],
        ], [], self::fieldNames(['ruleValue' => 'value', 'ruleKind' => 'kind']));
        try {
            ['created' => $created] = app(FilingRules::class)->add($this->client(), $this->ruleKind, $this->ruleValue);
        } catch (ApiError $e) {
            $this->addError('ruleValue', $e->said());

            return;
        }
        $this->ruleValue = '';
        Notification::make()->title($created ? __('Rule added') : __('This project already has that rule'))->success()->send();
    }

    /**
     * The fields' names in an error ("The line field is required."), in the console's language from
     * lang/<locale>/validation.php's attributes, or as written.
     *
     * @param  array<string, string>  $names
     * @return array<string, string>
     */
    private static function fieldNames(array $names): array
    {
        return array_map(fn (string $name): string => trans()->has('validation.attributes.'.$name) ? (string) __('validation.attributes.'.$name) : $name, $names);
    }

    public function removeRule(int $id): void
    {
        $rule = FilingRule::query()->where('client_id', $this->client()->id)->find($id);
        if ($rule instanceof FilingRule) {
            app(FilingRules::class)->remove($rule);
        }
    }

    // ---- State -------------------------------------------------------------------------------------------------

    /** The brief is being made, a file read or call notes written: the page refreshes until they are done. */
    public function hasPending(): bool
    {
        $client = $this->client();

        return $this->brief()->status === 'working'
            || ClientFile::query()->where('client_id', $client->id)->where('status', 'extracting')->exists()
            || CallNote::query()->ofProjectMaker($client)->where('status', 'pending')->exists();
    }

    /** The poll: a re-render shows what is done. */
    public function refreshWorkspace(): void {}

    /**
     * The project as its page shows it (LiveList, the Library's live source): its recordings and its subfolders' (the
     * header, the tabs' counts and the Recordings tab), its files and its subfolders. A recording imported, recorded,
     * filed by a rule, moved here or away, trashed, or arriving from a request link is drawn without a reload.
     */
    protected function liveStampNow(): string
    {
        $client = $this->client();
        $projects = $this->withDescendants();
        $sessions = CaptureSession::query()->where('workspace_id', $client->workspace_id)->where('user_id', $client->user_id)->whereIn('client_id', $projects);
        // The newest rows' status and their transcript's row columns only: a quiet check never reads a transcript's lines.
        $this->liveMoving = LiveList::moving(CaptureSessionsTable::forMovingCheck($sessions));

        return LiveList::stamp(LiveList::recordings($sessions), LiveList::rows(ClientFile::query()->where('client_id', $client->id)),
            LiveList::rows(Client::query()->where('parent_id', $client->id)), $this->liveMoving ? [LiveList::step()] : []);
    }

    /**
     * The ids among [$ids] that are new since the list was last drawn in this shape, and remembers these ids: a list
     * drawn for the first time, or searched, sorted or switched, highlights nothing.
     *
     * @param  list<string>  $ids
     * @return list<string>
     */
    private function freshRows(array $ids): array
    {
        $shape = implode('|', [$this->tab, $this->search, $this->sort, $this->withFolders ? '1' : '0']);
        $fresh = ($this->liveSeen['shape'] ?? null) === $shape ? array_values(array_diff($ids, $this->liveSeen['ids'])) : [];
        $this->liveSeen = ['shape' => $shape, 'ids' => $ids];

        return $fresh;
    }

    /**
     * A row's source mark or label dot (the Library's quick filter): the Library, showing this project's recordings
     * from that source or with that label.
     */
    public function quickFilter(string $section, string $value): void
    {
        if (! in_array($section, ['source', 'labels'], true)) {
            return;
        }
        $this->redirect(CaptureSessionResource::getUrl('index', ['f' => [
            'project' => ['op' => 'is', 'values' => [(string) $this->client()->id]],
            $section => ['op' => 'is', 'values' => [$value]],
        ]]), navigate: true);
    }

    /**
     * The apps a filing rule can name, in the page's language; a brand is called the same in every one.
     *
     * @return array<string, string>
     */
    private static function ruleApps(): array
    {
        return collect(SourceApp::cases())->mapWithKeys(fn (SourceApp $app): array => [$app->value => __((string) $app->getLabel())])->all();
    }

    /** @return array<string, mixed> */
    private function workspaceData(): array
    {
        $client = $this->client();
        $service = app(ClientWorkspace::class);
        $zone = app(SettingsRepository::class)->consoleTimezone();
        $data = [
            'client' => $client,
            'tab' => $this->tab,
            'tabs' => $this->tabs(),
            // projects_v2: the new Overview and Settings are views of their own; Memory & instructions is the old Overview.
            'tabView' => ConsoleV2::projectsV2() ? (['overview' => 'overview-v2', 'memory' => 'overview', 'settings' => 'settings-v2'][$this->tab] ?? $this->tab) : $this->tab,
            // Since v1.6 (P4.4): the tabs with their counts, as in the desktop app.
            'tabCounts' => [
                // projects_v2: its folders' recordings too, as its header, its Overview's View all and its card on All
                // projects count them (its folders are rows of the tab).
                'recordings' => ConsoleV2::projectsV2() ? $this->folderRecordings($this->withDescendants())->count() : $client->captureSessions()->count(),
                'files' => ClientFile::query()->where('client_id', $client->id)->count(),
                'rules' => FilingRule::query()->where('client_id', $client->id)->count(),
                'submissions' => isset($this->tabs()['submissions']) ? Submissions::query($client->id)->count() : 0,
            ],
            'pending' => $this->hasPending(),
            'poll' => self::POLL,
            'zone' => $zone,
            // Since v1.6 (P1.4): the plan's badge and the upgrade sheet when the plan leaves AI notes out.
            'aiLocked' => ! PlanLock::allows('ai_notes'),
            'aiBadge' => PlanLock::badge('ai_notes'),
            // Since v1.6.2: the Screens tab keeps its place with the plan's badge when the plan leaves screen moments out.
            'screensLocked' => ! PlanLock::allows('screen_moments'),
            'screensBadge' => PlanLock::badge('screen_moments'),
        ];

        if (ConsoleV2::projectsV2() && $this->tab === 'overview') {
            $overview = $this->overviewV2($client);
            // Its summary being written (the first brief may start as the Overview opens): the page refreshes until it is.
            $data['pending'] = $data['pending'] || ($overview['summary']['status'] ?? null) === 'working';

            return $data + $overview;
        }
        if (ConsoleV2::projectsV2() && $this->tab === 'settings') {
            return $data + [
                'rules' => FilingRule::query()->where('client_id', $client->id)->orderBy('id')->get(), 'kinds' => self::RULE_KINDS,
                'apps' => self::ruleApps(),
                'editUrl' => ClientResource::canEdit($client) ? ClientResource::getUrl('edit', ['record' => $client->id]) : null,
                'readOnly' => ConsoleAccess::readOnly(),
            ];
        }

        return $data + match ($this->tab) {
            // The Library's own rows (filament.v2.library-row, or the classic filament.library.row), loaded as the Library
            // loads them (CaptureSessionsTable::withRowData), so the two never differ.
            'recordings' => [
                'recordings' => $recordings = CaptureSessionsTable::withRowData($this->recordings()->with(['device', 'client', 'finalTranscript', 'primaryRecording']))->limit(100)->get(),
                'fresh' => $this->freshRows($recordings->map(fn (CaptureSession $s): string => (string) $s->id)->all()),
                'v2Rows' => ConsoleV2::library(),
                // Sorted by date, the rows sit under the Library's day headings (its row shows the time alone).
                'byDay' => in_array($this->sort, ['newest', 'oldest'], true),
                // projects_v2 (PROJECTS_REDESIGN.md 3): under Today, Yesterday, This week and Earlier instead, as the apps.
                'byPeriod' => ConsoleV2::projectsV2() && in_array($this->sort, ['newest', 'oldest'], true),
                'subfolders' => Client::query()->where('parent_id', $client->id)->withCount('captureSessions')->orderBy('name')->get(),
                'canNest' => ConsoleV2::library(),
                'sorts' => self::SORTS,
                'libraryUrl' => CaptureSessionResource::getUrl('index', ['tableFilters' => ['client' => ['value' => $client->id]]])],
            'rules' => ['rules' => FilingRule::query()->where('client_id', $client->id)->orderBy('id')->get(), 'kinds' => self::RULE_KINDS,
                'apps' => self::ruleApps()],
            'files' => ['files' => $files = ClientFile::query()->where('client_id', $client->id)->latest()->get(),
                'fresh' => $this->freshRows($files->map(fn (ClientFile $f): string => (string) $f->id)->all())],
            'members' => ['members' => $this->members(), 'linkYes' => $client->link_yes_at !== null, 'saysLinkYes' => $this->saysLinkYes(),
                // Without an open link of its own nothing that waits is shown to anyone, and nobody asks.
                ...($yes = app(LinkYes::class))->hasLink($client) ? ['linkWaits' => $yes->waiting($client), 'linkFolders' => $yes->inFolders($client)] : ['linkWaits' => 0, 'linkFolders' => 0]],
            'submissions' => [],
            'screens' => ['groups' => $this->screenGroups($client, $zone), 'limit' => self::SCREEN_RECORDINGS],
            // Copy, Clear, the thumbs and Report under an answer (RatesAnswers) in the new look, whose styles they use.
            'ask' => ['configured' => $service->configured(), 'credentialsUrl' => ApiCredentials::canAccess() ? ApiCredentials::getUrl(panel: 'admin') : null,
                'answerTools' => ConsoleV2::any()],
            default => [
                'configured' => $service->configured(),
                'credentialsUrl' => ApiCredentials::canAccess() ? ApiCredentials::getUrl(panel: 'admin') : null,
                'budget' => $service->budget($client->workspace_id),
                'clientSpend' => $service->clientSpend($client),
                'brief' => $this->brief(),
                'memory' => ClientMemoryItem::query()->handedOn($client)->orderByDesc('pinned')->orderByDesc('happened_on')->orderByDesc('created_at')
                    ->limit(300)->get()->groupBy('kind'),
                'notes' => CallNote::query()->ofProjectMaker($client)->with('captureSession')->latest()->limit(5)->get(),
            ],
        };
    }

    /**
     * projects_v2's Overview: its summary while its AI is on (the brief's goal, the open questions, the decisions), the
     * Ask box, its five newest recordings with View all; with nothing in it yet, three first steps.
     *
     * @return array<string, mixed>
     */
    private function overviewV2(Client $client): array
    {
        $ids = $this->withDescendants();
        $recordings = $this->folderRecordings($ids);
        $total = (clone $recordings)->count();
        $empty = $total === 0 && ! ClientFile::query()->whereIn('client_id', $ids)->exists();
        $open = ! ConsoleAccess::readOnly() && $client->archived_at === null;
        // PD3: the server's summary (GET /api/clients/{id}/overview, the apps' too), from the brief and memory its AI
        // keeps, null while that AI can't run; opening it may start the first brief, once a day, for one who may write.
        $summary = app(ProjectOverview::class)->payload($client, $open)['summary'];

        return [
            'summary' => ProjectPageV2::summary($summary),
            'recent' => ProjectPageV2::recent((clone $recordings)->latest('started_at')->limit(ProjectPageV2::MAX)->get()),
            'total' => $total,
            'canAsk' => $total > 0 || ! $empty,
            'steps' => $empty && $open ? array_filter([
                'record' => Upload::canAccess() ? Upload::getUrl(['record' => 1, 'project' => $client->id]) : null,
                'request' => RequestLinksPage::canAccess() ? RequestLinksPage::getUrl(['action' => 'create', 'actionArguments' => ['project' => $client->id]]) : null,
                // Not once it has one (New project's Auto-file calls from makes one).
                'rule' => ! FilingRule::query()->where('client_id', $client->id)->exists(),
            ]) : [],
        ];
    }

    private function brief(): ClientBrief
    {
        $brief = ClientBrief::query()->where('client_id', $this->client()->id)->first();

        return $brief instanceof ClientBrief ? $brief : new ClientBrief(['sections' => ClientBrief::emptySections(), 'edited' => false, 'status' => 'ready']);
    }

    private function memoryItem(string $id): ?ClientMemoryItem
    {
        $item = ClientMemoryItem::query()->ofProjectMaker($this->client())->find($id);

        return $item instanceof ClientMemoryItem ? $item : null;
    }

    private function client(): Client
    {
        /** @var Client $client */
        $client = $this->getRecord();

        return $client;
    }

    /**
     * The Recordings tab's list: the project's own recordings, narrowed by the search and in the chosen order.
     *
     * @return Builder<CaptureSession>
     */
    private function recordings(): Builder
    {
        $client = $this->client();
        $projects = $this->withFolders && ConsoleV2::library() ? $this->withDescendants() : [$client->id];
        $query = CaptureSession::query()->where('workspace_id', $client->workspace_id)->where('user_id', $client->user_id)->whereIn('client_id', $projects);
        $search = trim($this->search);
        if ($search !== '') {
            $pattern = '%'.strtr(mb_strtolower($search), ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
            $query->where(fn (Builder $q) => CaptureSessionsTable::searchDisplayedTitle($q, $search)
                ->orWhereRaw("LOWER(caller_name) LIKE ? ESCAPE '!'", [$pattern])
                ->orWhereHas('finalTranscript', fn (Builder $t) => $t->where('search_text', 'like', '%'.UrduText::fold($search).'%')));
        }

        return match ($this->sort) {
            'oldest' => $query->oldest('started_at'),
            'title' => TitleSql::orderByShown($query),
            'longest' => $query->orderByDesc('duration_ms'),
            default => $query->latest('started_at'),
        };
    }

    /**
     * The Screens tab (v1.5): the recordings of the project and its subfolders that kept screens, newest first, each
     * with its screens in time order (numbered as the API numbers them).
     *
     * @return list<array{title: string, when: string, url: string, screens: list<array{id: string, index: int, at_ms: int, clock: string, thumb: string, image: string, description: string|null, url: string}>}>
     */
    private function screenGroups(Client $client, string $zone): array
    {
        $sessions = CaptureSession::query()->where('workspace_id', $client->workspace_id)->where('user_id', $client->user_id)
            ->whereIn('client_id', $this->withDescendants())
            ->where('status', '!=', SessionStatus::Recording->value)->whereHas('screens')
            ->latest('started_at')->limit(self::SCREEN_RECORDINGS)->get();
        $screens = Screen::query()->withoutGlobalScope(WorkspaceScope::class)->whereIn('capture_session_id', $sessions->modelKeys())
            ->orderBy('at_ms')->orderBy('id')->get(['id', 'capture_session_id', 'at_ms', 'description'])->groupBy('capture_session_id');

        return array_values($sessions->map(function (CaptureSession $session) use ($screens, $zone): array {
            $url = CaptureSessionResource::getUrl('view', ['record' => $session]);

            return [
                'title' => $session->displayTitle(),
                'when' => ConsoleDates::dateTime($session->started_at->copy()->setTimezone($zone), 'g:i A'),
                'url' => $url,
                'screens' => array_values(($screens[$session->id] ?? collect())->values()->map(fn (Screen $s, int $i): array => [
                    'id' => $s->id,
                    'index' => $i + 1,
                    'at_ms' => $s->at_ms,
                    'clock' => TranscriptExporter::clock($s->at_ms),
                    'thumb' => route('admin.screens.media', [$s->id, 'thumb']),
                    'image' => route('admin.screens.media', [$s->id, 'image']),
                    'description' => $s->description,
                    'url' => $url.'?t='.$s->at_ms,
                ])->all()),
            ];
        })->all());
    }

    /** Levels from the top down to this project: 1 at the top. */
    private function depth(): int
    {
        $client = $this->client();

        return $this->depths[$client->id.':'.$client->parent_id] ??= ProjectTree::depth($client->id, $this->tree());
    }

    /** @return array<string, string|null> the person's project tree, read once a request (see $trees) */
    private function tree(): array
    {
        $client = $this->client();

        return $this->trees[(string) $client->parent_id] ??= app(ProjectTree::class)->parents($client->workspace_id, $client->user_id);
    }

    /** @return list<string> this project and every subfolder below it */
    private function withDescendants(): array
    {
        return [$this->client()->id, ...ProjectTree::below($this->client()->id, $this->tree())];
    }

    /**
     * The recordings of these projects (the project and its folders) that are its owner's in its workspace.
     *
     * @param  list<string>  $ids
     * @return Builder<CaptureSession>
     */
    private function folderRecordings(array $ids): Builder
    {
        $client = $this->client();

        return CaptureSession::query()->where('workspace_id', $client->workspace_id)->where('user_id', $client->user_id)->whereIn('client_id', $ids);
    }

    /** "Projects > Acme > Website > Name": the folders above it, each a link. */
    public function getBreadcrumbs(): array
    {
        $client = $this->client();
        $nodes = Client::query()->where('workspace_id', $client->workspace_id)->where('user_id', $client->user_id)->get(['id', 'parent_id', 'name'])
            ->mapWithKeys(fn (Client $c): array => [$c->id => ['parent_id' => $c->parent_id, 'name' => $c->name]])->all();
        $crumbs = [ClientResource::getUrl('index') => PlaceNames::t('name')];
        foreach (ProjectTree::pathOf($client->id, $nodes) as $ancestor) {
            $crumbs[ClientResource::getUrl('view', ['record' => $ancestor['id']])] = $ancestor['name'];
        }

        return [...$crumbs, $client->name];
    }
}
