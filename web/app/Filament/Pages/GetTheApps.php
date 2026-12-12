<?php

declare(strict_types=1);

namespace App\Filament\Pages;

use App\Filament\Concerns\DismissesSetupChecklist;
use App\Filament\Support\ConsoleV2;
use App\Filament\Support\NavFrame;
use App\Models\AppRelease;
use Filament\Pages\Page;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Filament\Support\Enums\Width;
use Illuminate\Contracts\Support\Htmlable;

/**
 * "Get the apps" (since v1.6, P1): where a new account lands after the web sign-up. The phone and computer apps
 * record calls and meetings; this page links the newest builds of the downloads page and says how to sign in there
 * (the same email). Reachable afterwards from the Dashboard's link; not in the sidebar. In the new frame it is Settings ›
 * Setup & health's second tab (DES-07).
 */
class GetTheApps extends Page
{
    use DismissesSetupChecklist;

    protected static ?string $title = 'Get the apps';

    protected static ?string $slug = 'get-the-apps';

    protected static bool $shouldRegisterNavigation = false;

    /** In the new frame it is a tab of Settings' Setup & health (DES-07), titled by its group as Devices is. */
    public function getTitle(): string
    {
        return ConsoleV2::frame() ? NavFrame::setupTitle() : __('Get the apps');
    }

    public function getSubheading(): ?string
    {
        // In the new frame the page draws its title, tabs and this line itself (filament.pages.get-the-apps-framed).
        return ConsoleV2::frame() ? null : self::ready();
    }

    /** "Your account is ready…": under the title on classic; in the new frame under the tabs, while no setup step is open. */
    public static function ready(): string
    {
        return __('Your account is ready. Record calls on your phone and meetings on your computer: sign in there with the same email.');
    }

    /** In the new frame laid out as Settings' pages are (DES-07): its title, tabs and width line up with Settings › Devices. */
    public function getView(): string
    {
        return ConsoleV2::frame() ? 'filament.pages.get-the-apps-framed' : parent::getView();
    }

    public function getHeading(): string|Htmlable|null
    {
        return ConsoleV2::frame() ? '' : parent::getHeading();
    }

    public function getMaxContentWidth(): Width|string|null
    {
        return ConsoleV2::frame() ? Width::Full : parent::getMaxContentWidth();
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([
            View::make('filament.pages.get-the-apps')->viewData(fn (): array => [
                'releases' => collect(AppRelease::PLATFORMS)->mapWithKeys(fn (string $p): array => [$p => AppRelease::latest($p)])->filter()->all(),
                'labels' => AppRelease::LABELS,
            ]),
        ]);
    }
}
