<?php

declare(strict_types=1);

namespace App\Filament\Support;

use App\Filament\Support\Notice as Notification;
use App\Models\Client;
use App\Services\Projects\ProjectTree;
use App\Services\Workspaces\ConsoleAccess;
use Filament\Actions\Action;
use Filament\Support\Icons\Heroicon;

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

    /** The project page's Archive, or Unarchive while it is archived. */
    public static function action(): Action
    {
        return Action::make('archiveProject')
            ->label(fn (Client $record): string => $record->archived_at === null ? __('Archive') : __('Unarchive'))
            ->icon(fn (Client $record): Heroicon => $record->archived_at === null ? Heroicon::OutlinedArchiveBox : Heroicon::OutlinedArchiveBoxXMark)
            ->color('gray')
            ->visible(fn (): bool => ! ConsoleAccess::readOnly())
            ->action(fn (Client $record) => self::toggle($record));
    }
}
