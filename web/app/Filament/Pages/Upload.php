<?php

declare(strict_types=1);

namespace App\Filament\Pages;

use App\Filament\Concerns\FullConsoleOnly;
use App\Filament\Concerns\HearsStoppedUploads;
use App\Filament\Resources\CaptureSessions\Pages\ListCaptureSessions;
use App\Filament\Support\ConsoleV2;
use App\Filament\Support\OnTheWay;
use App\Services\Workspaces\CurrentWorkspace;
use BackedEnum;
use Filament\Pages\Page;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;

/**
 * Upload: the Library's drop zone on a page of its own, for the bottom bar on phones. The same chunked, resumable
 * uploader and batch choices; each file becomes its own recording.
 */
class Upload extends Page
{
    use FullConsoleOnly;
    use HearsStoppedUploads;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedArrowUpTray;

    protected static string|BackedEnum|null $activeNavigationIcon = Heroicon::ArrowUpTray;

    protected static ?int $navigationSort = 4;

    protected static ?string $title = 'Upload';

    protected static ?string $slug = 'upload';

    /** In the console's language (W-217). */
    public function getTitle(): string
    {
        return __('Upload');
    }

    public function getSubheading(): string
    {
        return __('Sound or video files from your computer or phone. Each file becomes its own recording in the Library.');
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([
            // Since v1.6 (P4.6): Record from the phone's bottom bar, and Record now in Ctrl/⌘+K, come here.
            View::make('filament.library.record-here')->viewData(fn (): array => ['asked' => request()->boolean('record')]),
            // Since the new Library: the same rows as there (filament.v2.importing), and the uploads that stopped.
            ConsoleV2::library() ? View::make('filament.v2.importing')->viewData(fn (): array => ['config' => self::config(), 'compact' => false,
                'feed' => OnTheWay::unfinished((int) CurrentWorkspace::id(), (int) CurrentWorkspace::userId())])
                : View::make('filament.library.uploader')->viewData(fn (): array => ['config' => self::config(), 'compact' => false]),
        ]);
    }

    /**
     * The uploader's settings; a project's Record here (projects_v2) comes with ?project=, and the person's own project
     * is then chosen for what is recorded or uploaded (any other id is not offered, so nothing is chosen).
     *
     * @return array<string, mixed>
     */
    private static function config(): array
    {
        $config = ListCaptureSessions::uploaderConfig();
        $asked = request()->query('project');
        $config['project'] = is_string($asked) && collect($config['clients'])->contains('value', $asked) ? $asked : '';

        return $config;
    }
}
