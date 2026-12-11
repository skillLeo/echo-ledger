<?php

declare(strict_types=1);

namespace App\Filament\Support;

use App\Filament\Support\Notice as Notification;
use App\Models\Client;
use App\Services\Projects\ProjectTree;
use App\Services\Workspaces\ConsoleAccess;
use Filament\Actions\Action;
use Filament\Support\Icons\Heroicon;
use Livewire\Component;

/**
 * UX-09 on the console: Archive and Unarchive a project, from the Projects panel's menu and from the project's own
 * page, as the API does (docs/API.md "Archived projects"): with every subproject in it, and back with the projects
 * above it. Only for the person who made it, never on a read-only console.
 */
final class ProjectArchive
{
    /** Archives [$project], or brings it back when it is archived, and says so. */
    public static function toggle(Client $project): void
    {
        if (ConsoleAccess::readOnly()) {
            return;
        }
        $tree = app(ProjectTree::class);
        if ($project->archived_at === null) {
            $tree->archive($project);
            Notification::make()->title(__('Project archived'))
                ->body(__('“:name” and its subfolders are under Archived, at the end of Projects.', ['name' => $project->name]))->success()->send();

            return;
        }
        $tree->unarchive($project);
        Notification::make()->title(__('Project unarchived'))->success()->send();
    }

    /**
     * The project page's (and the projects list's) Archive, or Unarchive while it is archived. The panel and the
     * sidebar are drawn again after it, so the project moves to or from Archived there at once.
     */
    public static function action(): Action
    {
        return Action::make('archiveProject')
            ->label(fn (Client $record): string => $record->archived_at === null ? __('Archive') : __('Unarchive'))
            ->icon(fn (Client $record): Heroicon => $record->archived_at === null ? Heroicon::OutlinedArchiveBox : Heroicon::OutlinedArchiveBoxXMark)
            ->color('gray')
            ->visible(fn (): bool => ! ConsoleAccess::readOnly())
            ->action(function (Client $record, Component $livewire): void {
                self::toggle($record);
                $livewire->dispatch('refresh-sidebar');
            });
    }

    /**
     * The projects a recording can be filed under (Move to project, File under a project, an upload's project), id =>
     * name, pinned first, then by name: archived ones left out, as nothing new goes into them, but for [$current] (the
     * project the recording is in now), which is listed last and marked Archived.
     *
     * @return array<string, string>
     */
    public static function fileUnderOptions(int $workspaceId, ?int $userId, ?string $current = null): array
    {
        $projects = Client::query()->where('workspace_id', $workspaceId)->where('user_id', $userId)
            ->where(fn ($q) => $q->whereNull('archived_at')->when($current !== null, fn ($q) => $q->orWhere('id', $current)))
            ->orderByDesc('pinned')->orderBy('name')->get(['id', 'name', 'archived_at']);
        $options = [];
        foreach ($projects->sortBy(fn (Client $c): int => $c->archived_at === null ? 0 : 1, SORT_REGULAR, false)->values() as $project) {
            $options[(string) $project->id] = $project->archived_at === null ? (string) $project->name : $project->name.' · '.__('Archived');
        }

        return $options;
    }
}
