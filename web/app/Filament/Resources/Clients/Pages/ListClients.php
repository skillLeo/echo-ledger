<?php

declare(strict_types=1);

namespace App\Filament\Resources\Clients\Pages;

use App\Filament\Concerns\FollowsLiveList;
use App\Filament\Resources\Clients\ClientResource;
use App\Filament\Support\ConsoleV2;
use App\Filament\Support\LiveList;
use App\Models\CaptureSession;
use App\Models\Client;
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
        return $this->show === 'archived' ? __('Archived projects') : parent::getTitle();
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
