<?php

declare(strict_types=1);

namespace App\Filament\Admin\Pages;

use App\Models\User;
use App\Services\Madad\CallNumbers;
use BackedEnum;
use Filament\Forms\Components\Select;
use Filament\Pages\Page;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Carbon;
use UnitEnum;

/**
 * How well calls are heard, one week at a time beside the week before it, for the super admin (App\Services\Madad\CallNumbers): for each language what
 * people saw, and for each engine how often it was right, how fast it was and what it cost. Counts only. It is there while
 * Madad's door is open (config madad.open).
 */
class CallNumbersPage extends Page
{
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedPhone;

    protected static string|BackedEnum|null $activeNavigationIcon = Heroicon::Phone;

    protected static string|UnitEnum|null $navigationGroup = 'Usage';

    protected static ?int $navigationSort = 3;

    protected static ?string $title = 'Calls: how well we hear';

    protected static ?string $slug = 'call-numbers';

    private const WEEKS = 26;

    /** @var array<string, mixed> as the browser sends it */
    public array $filters = ['week' => ''];

    public static function canAccess(): bool
    {
        $user = auth()->user();

        return config('madad.open') === true && $user instanceof User && $user->is_super_admin && ! $user->isSuspended();
    }

    public function getSubheading(): string
    {
        return 'Counts only: no words, no names, no calls. Each language stands alone, because an average would hide the one that is heard badly.';
    }

    public function mount(): void
    {
        $this->filters['week'] = CallNumbers::week(now());
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([
            Select::make('week')->label('Week from Monday (UTC)')->options(self::weeks())->selectablePlaceholder(false)->live()->maxWidth('xs'),
            View::make('filament.pages.call-numbers')->viewData(fn (): array => ['languages' => CallNumbers::report($this->week()), 'isRunning' => $this->week() === CallNumbers::week(now())]),
        ])->statePath('filters');
    }

    /** @return array<string, string> the last half year, the newest first */
    private static function weeks(): array
    {
        $weeks = [];
        for ($i = 0; $i < self::WEEKS; $i++) {
            $week = CallNumbers::week(now()->subWeeks($i));
            $weeks[$week] = Carbon::parse($week)->format('j F Y').($i === 0 ? ' (this week)' : '');
        }

        return $weeks;
    }

    /** The week that is chosen; one that is not in the list is this week. */
    private function week(): string
    {
        $week = $this->filters['week'] ?? '';

        return is_string($week) && isset(self::weeks()[$week]) ? $week : CallNumbers::week(now());
    }
}
