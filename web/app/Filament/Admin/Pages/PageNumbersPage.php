<?php

declare(strict_types=1);

namespace App\Filament\Admin\Pages;

use App\Services\Madad\PageNumbers;
use BackedEnum;
use Filament\Pages\Page;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use UnitEnum;

/**
 * The pages after a call, day by day, for the super admin (App\Services\Madad\PageNumbers): made, sent, opened, answered, how long
 * the answer took and what a page cost. Counts only. It stands beside "Calls: how well we hear" and is there while Madad's
 * door is open (config madad.open).
 */
class PageNumbersPage extends Page
{
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedDocumentCheck;

    protected static string|BackedEnum|null $activeNavigationIcon = Heroicon::DocumentCheck;

    protected static string|UnitEnum|null $navigationGroup = 'Usage';

    protected static ?int $navigationSort = 5;

    protected static ?string $title = 'Pages after a call';

    protected static ?string $slug = 'page-numbers';

    public static function canAccess(): bool
    {
        return CallNumbersPage::canAccess();
    }

    public function getSubheading(): string
    {
        return 'The last '.PageNumbers::DAYS.' days, counts only: no names, no words, no sums of a page. A page counts once for each step, on the day of the first time.';
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([
            View::make('filament.pages.page-numbers')->viewData(static fn (): array => ['days' => app(PageNumbers::class)->days(), 'total' => app(PageNumbers::class)->total()]),
        ]);
    }
}
