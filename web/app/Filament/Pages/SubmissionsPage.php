<?php

declare(strict_types=1);

namespace App\Filament\Pages;

use App\Livewire\Submissions;
use App\Services\Workspaces\ConsoleAccess;
use Filament\Pages\Page;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;

/**
 * The Library's Submissions (request messages, since 2.0.0-cc; flag request_messages): what came through request links
 * with no project, as the desktop's Library shows it. A project's own are on its Submissions tab.
 */
class SubmissionsPage extends Page
{
    protected static ?string $slug = 'submissions';

    protected static bool $shouldRegisterNavigation = false;

    /** The whole console (as Request links, where links are made), with the flag on for the person. */
    public static function canAccess(): bool
    {
        return ConsoleAccess::full() && Submissions::shownTo();
    }

    public function getTitle(): string
    {
        return __('Submissions');
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([View::make('filament.pages.submissions')]);
    }
}
