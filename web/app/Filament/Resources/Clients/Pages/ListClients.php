<?php

declare(strict_types=1);

namespace App\Filament\Resources\Clients\Pages;

use App\Filament\Concerns\FollowsLiveList;
use App\Filament\Pages\RequestLinksPage;
use App\Filament\Resources\Clients\ClientResource;
use App\Filament\Support\AllProjectsV2;
use App\Filament\Support\ConsoleV2;
use App\Filament\Support\LiveList;
use App\Filament\Support\NewProjectV2;
use App\Filament\Support\ObjectMenus;
use App\Filament\Support\ProjectArchive;
use App\Filament\Support\Shell;
use App\Livewire\Shell\Sidebar;
use App\Models\CaptureSession;
use App\Models\Client;
use App\Models\User;
use App\Services\Workspaces\ConsoleAccess;
use App\Services\Workspaces\CurrentWorkspace;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\RenderHook;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\View\PanelsRenderHook;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Number;

class ListClients extends ListRecords
{
    use FollowsLiveList;

    protected static string $resource = ClientResource::class;

    /**
     * Since docs/PLAN_NAV_3_LEVELS.md (Projects' panel): All projects (''), Pinned or Recent (those with a recording in
     * the last 30 days, the latest first), every level of the tree; in the address, so the panel's links and Back open it.
     * Archived (UX-09): every archived project, on every console, as the classic one has no panel to fold them in.
     */
    public string $show = '';

    /** projects_v2: All projects' search, through every level (not in the address). */
    public string $find = '';

    /** projects_v2: what the project menu does on All projects (the panel's project menu, the same words). */
    public const OBJECT_ACTIONS = ['project' => ['project.open', 'project.pin', 'project.rename', 'project.instructions', 'project.requestFiles', 'project.members', 'project.archive', 'project.delete']];

    public function mount(): void
    {
        parent::mount();
        // Without the three levels the address is read for Archived only (the "Archived (N)" link's).
        if (! ConsoleV2::frame() && request()->query('show') === 'archived') {
            $this->show = 'archived';
        }
    }

    public function getTitle(): string|Htmlable
    {
        // projects_v2: one page, Projects, with Archived as a tab.
        return $this->show === 'archived' && ! ConsoleV2::projectsV2() ? __('Archived projects') : parent::getTitle();
    }

    /** projects_v2: the line under the title, as the apps' All projects (not with no project yet: the points say it). */
    public function getSubheading(): string|Htmlable|null
    {
        return ConsoleV2::projectsV2() && $this->hasAnyProject() ? __("Keep each client's calls, voice notes and files in one place.") : null;
    }

    /** projects_v2: Your projects, Archived or Shared with me. */
    public function showTab(string $tab): void
    {
        $this->show = match ($tab) {
            'archived' => 'archived',
            'shared' => 'shared',
            default => '',
        };
    }

    /** projects_v2: All projects' Sort (Last activity, Name, Date created), kept for the person. */
    public function sortProjectsPage(string $sort): void
    {
        $user = auth()->user();
        if ($user instanceof User) {
            Shell::remember($user, 'projects_page_sort', $sort);
        }
    }

    /** projects_v2: Grid or List, kept for the person. */
    public function showProjectsAs(string $view): void
    {
        $user = auth()->user();
        if ($user instanceof User) {
            Shell::remember($user, 'projects_page_view', $view);
        }
    }

    /**
     * projects_v2: what All projects draws (AllProjectsV2), with the person's Sort and Grid or List.
     *
     * @return array<string, mixed>
     */
    public function allProjects(): array
    {
        $prefs = Shell::preferences();
        $tab = match ($this->show) {
            'archived' => 'archived',
            'shared' => 'shared',
            default => 'mine',
        };

        return AllProjectsV2::data($tab, $this->find, $prefs['projects_page_sort']) + ['sort' => $prefs['projects_page_sort'], 'view' => $prefs['projects_page_view']];
    }

    /** projects_v2: the empty page's Create your first project, the same New project dialog as the header's. */
    public function firstProjectAction(): Action
    {
        return NewProjectV2::action('firstProject');
    }

    /** @return array<string, mixed> the project menu's words (filament.v2.object-menus) */
    public function objectMenus(): array
    {
        return ObjectMenus::data(self::OBJECT_ACTIONS);
    }

    /**
     * A pick from a card's menu (filament.v2.context-menu-script), as the panel's: only the person's own project in
     * this workspace; Rename and Delete are the list's own, with their questions.
     */
    public function objectAction(string $kind, string $action, string $id, ?string $value = null): void
    {
        if (! ConsoleV2::projectsV2() || ! ObjectMenus::picked(self::OBJECT_ACTIONS, $kind, $action)) {
            return;
        }
        $project = Client::query()->where('workspace_id', (int) CurrentWorkspace::id())->where('user_id', (int) CurrentWorkspace::userId())->find($id);
        if (! $project instanceof Client || (ConsoleAccess::readOnly() && $action !== 'project.open')) {
            return;
        }
        match ($action) {
            'project.pin' => $project->update(['pinned' => ! $project->pinned]),
            'project.archive' => ProjectArchive::toggle($project),
            'project.rename' => $this->mountTableAction('renameProject', (string) $project->id),
            'project.delete' => $this->mountTableAction('deleteProject', (string) $project->id),
            'project.instructions' => $this->redirect(ClientResource::getUrl('view', ['record' => $project->id, 'tab' => 'overview'])),
            'project.requestFiles' => $this->redirect(RequestLinksPage::getUrl(['action' => 'create', 'actionArguments' => ['project' => $project->id]])),
            'project.members' => $this->redirect(ClientResource::getUrl('view', ['record' => $project->id, 'tab' => 'members'])),
            default => null,
        };
        if (in_array($action, ['project.pin', 'project.archive'], true)) {
            $this->dispatch('refresh-sidebar')->to(Sidebar::class);
        }
    }

    private function hasAnyProject(): bool
    {
        return Client::query()->where('workspace_id', CurrentWorkspace::id())->where('user_id', CurrentWorkspace::userId())->exists();
    }

    /**
     * In the address with the three levels only: without them the page's address stays as it was.
     *
     * @return array<string, array{except: string}>
     */
    protected function queryString(): array
    {
        return ConsoleV2::frame() ? ['show' => ['except' => '']] : [];
    }

    /**
     * With the three levels + New project is the panel's, only there, and so is Archived. Without them the list has
     * "Archived (N)" while there are archived projects, and All projects back from there.
     */
    protected function getHeaderActions(): array
    {
        // projects_v2: Request files and New project (the one primary button), not with no project yet (its own button).
        if (ConsoleV2::projectsV2()) {
            $can = ! ConsoleAccess::readOnly() && $this->hasAnyProject();

            return [
                Action::make('requestFiles')->label(__('Request files'))->icon(Heroicon::OutlinedInboxArrowDown)->color('gray')
                    ->tooltip(__('A link anyone can use to send you voice notes and files'))
                    ->url(fn (): string => RequestLinksPage::getUrl(['action' => 'create']))
                    ->visible($can && RequestLinksPage::canAccess())->extraAttributes(['data-projects-request' => true]),
                NewProjectV2::action()->hidden(! $can)->extraAttributes(['data-projects-new' => true]),
            ];
        }
        if (ConsoleV2::frame()) {
            return [];
        }
        $archived = $this->show === 'archived';
        $count = $archived ? 0 : Client::query()->where('workspace_id', CurrentWorkspace::id())->where('user_id', CurrentWorkspace::userId())
            ->whereNotNull('archived_at')->count();

        return [
            Action::make('archivedProjects')
                ->label($archived ? __('All projects') : __('Archived (:n)', ['n' => Number::format($count)]))
                ->icon($archived ? Heroicon::OutlinedFolder : Heroicon::OutlinedArchiveBox)
                ->url(ClientResource::getUrl('index', $archived ? [] : ['show' => 'archived']))
                ->color('gray')->link()
                ->visible($archived || $count > 0)
                ->extraAttributes(['data-projects-archived-link' => $archived ? 'back' : (string) $count]),
            CreateAction::make()->label(__('New project'))->icon('heroicon-o-plus')->visible(! $archived),
        ];
    }

    /** The phone's flat list with its search pill, one column wide. */
    public function content(Schema $schema): Schema
    {
        // projects_v2: the apps' All projects (filament.clients.all-projects-v2) in place of the table.
        if (ConsoleV2::projectsV2()) {
            return $schema->components([
                Group::make([
                    View::make('filament.clients.all-projects-v2'),
                    View::make('filament.v2.live-watch'),
                ])->extraAttributes(['class' => 'v2-ap']),
            ]);
        }

        return $schema->components([
            Group::make([
                RenderHook::make(PanelsRenderHook::RESOURCE_PAGES_LIST_RECORDS_TABLE_BEFORE),
                EmbeddedTable::make(),
                RenderHook::make(PanelsRenderHook::RESOURCE_PAGES_LIST_RECORDS_TABLE_AFTER),
                // The projects' counts follow the Library live (LiveList), as a project's own page does.
                View::make('filament.v2.live-watch'),
            ])->extraAttributes(ConsoleV2::frame() ? ['class' => 'el-list v2-projects-overview'] : ['class' => 'el-list', 'style' => 'max-width: 880px']),
        ]);
    }

    /**
     * The person's projects as their cards show them (LiveList): the projects, and the recordings filed in any of them
     * (each card's count and last call), so a recording filed, moved or trashed elsewhere shows without a reload.
     */
    protected function liveStampNow(): string
    {
        $workspace = (int) CurrentWorkspace::id();
        $person = CurrentWorkspace::userId();

        return LiveList::stamp(LiveList::rows(Client::query()->where('workspace_id', $workspace)->where('user_id', $person)),
            LiveList::recordings(CaptureSession::query()->where('workspace_id', $workspace)->where('user_id', $person)->whereNotNull('client_id')));
    }

    /** A list page is the top of its section: no "Sessions > List" trail (C3). */
    public function getBreadcrumbs(): array
    {
        return [];
    }
}
