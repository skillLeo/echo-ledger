<?php

declare(strict_types=1);

namespace App\Filament\Admin\Pages;

use App\Filament\Support\ConfirmItsYou;
use App\Filament\Support\Notice as Notification;
use App\Services\Madad\CheckSwitches;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Pages\Page;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use UnitEnum;

/**
 * How often each of the nine checks was wrong in the last weeks, for the super admin, who can switch one off for everybody
 * and on again (App\Services\Madad\CheckSwitches). Counts only. It stands beside "Calls: how well we hear" and is there while
 * Madad's door is open (config madad.open).
 */
class CallChecksPage extends Page implements HasTable
{
    use InteractsWithTable;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedShieldCheck;

    protected static string|BackedEnum|null $activeNavigationIcon = Heroicon::ShieldCheck;

    protected static string|UnitEnum|null $navigationGroup = 'Usage';

    protected static ?int $navigationSort = 4;

    protected static ?string $title = 'Checks: how often are they wrong?';

    protected static ?string $slug = 'call-checks';

    public static function canAccess(): bool
    {
        return CallNumbersPage::canAccess();
    }

    public function getSubheading(): string
    {
        return 'The last '.config('madad.MM-07a.weeks').' weeks, counts only: no words, no names, no calls. A check that is proven to be wrong more than 1 time in 20 goes off by itself for new people; who had it keeps it. For that it must be called wrong in '.config('madad.MM-07a.calls_wrong').' calls, and of one person only one call a week counts. What people say after they tried a sentence stands apart and switches nothing off.';
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([
            EmbeddedTable::make(),
            Text::make(function (): string {
                $held = app(CheckSwitches::class)->heldBefore();

                return $held === [] ? 'No number was held back before the checks.' : 'Numbers held back before any check looked at them, most often: '.implode(', ', $held).'.';
            }),
            Text::make(fn (): string => 'Sentences people tried where nothing would show: '.(self::tried(app(CheckSwitches::class)->triedInSilence()) ?? 'nobody said how good that was').'.'),
        ]);
    }

    public function table(Table $table): Table
    {
        return $table
            ->records(fn (): array => app(CheckSwitches::class)->report())
            ->paginated(false)
            ->columns([
                TextColumn::make('name')->label('Check')->weight('medium')->wrap()
                    ->description(fn (array $record): ?string => $record['languages'] === [] ? null : 'Wrong in '.implode(', ', $record['languages'])),
                TextColumn::make('shown')->label('Shown')->numeric()->alignEnd(),
                TextColumn::make('wrong')->label('Wrong')->numeric()->alignEnd()
                    ->description(fn (array $record): ?string => $record['wrong'] > 0 ? 'in '.$record['calls_wrong'].($record['calls_wrong'] === 1 ? ' call' : ' calls').' or more' : null),
                TextColumn::make('range')->label('Wrong, 95% sure')->alignEnd()
                    ->state(fn (array $record): string => $record['range'] === null ? '—' : number_format($record['range'][0], 1).' to '.number_format($record['range'][1], 1).'%'),
                TextColumn::make('held')->label('Held back most by')->listWithLineBreaks()->placeholder('—'),
                TextColumn::make('tried')->label('When tried')->placeholder('—')
                    ->state(fn (array $record): ?string => self::tried($record['tried'])),
                TextColumn::make('state')->label('State')->badge()
                    ->state(fn (array $record): string => match ($record['by']) {
                        CheckSwitches::BY_HAND => 'Off for everybody', CheckSwitches::BY_RULE => 'Off for new people', default => in_array($record['check'], CheckSwitches::ALWAYS_ON, true) ? 'Always on' : 'On',
                    })
                    ->color(fn (string $state): string => match ($state) {
                        'On', 'Always on' => 'success', 'Off for new people' => 'warning', default => 'danger',
                    })
                    ->description(fn (array $record): ?string => match (true) {
                        in_array($record['check'], CheckSwitches::ALWAYS_ON, true) => 'a number that was not heard for sure must never look sure',
                        $record['off'] !== null => 'since '.$record['off']->format('j F Y'),
                        $record['from'] !== null => 'counted again from '.$record['from']->format('j F Y'),
                        default => null,
                    }),
            ])
            ->recordActions([
                Action::make('off')->label('Switch off')->icon(Heroicon::OutlinedPause)->color('danger')
                    ->visible(fn (array $record): bool => $record['by'] !== CheckSwitches::BY_HAND && ! in_array($record['check'], CheckSwitches::ALWAYS_ON, true))
                    ->authorize(fn (): bool => self::canAccess())
                    ->requiresConfirmation()->modalHeading(fn (array $record): string => "Switch off \"{$record['name']}\"?")
                    ->modalDescription('For everybody, also for people who have it now. A call that is going on hears of it with its next ticket, within 15 minutes.')
                    ->schema([ConfirmItsYou::field()])
                    ->action(function (array $record, array $data, Schema $schema): void {
                        ConfirmItsYou::confirm($data, $schema);
                        app(CheckSwitches::class)->switchOff($record['check']);
                        $this->flushCachedTableRecords(); // the rows were read before the change, and the page is drawn from them
                        Notification::make()->title("\"{$record['name']}\" is off for everybody")->success()->send();
                    }),
                Action::make('on')->label('On again')->icon(Heroicon::OutlinedPlay)->color('gray')
                    ->visible(fn (array $record): bool => $record['off'] !== null)
                    ->authorize(fn (): bool => self::canAccess())
                    ->requiresConfirmation()->modalHeading(fn (array $record): string => "Switch \"{$record['name']}\" on again?")
                    ->modalDescription('For everybody. Whether it is wrong too often is counted anew from next Monday.')
                    ->schema([ConfirmItsYou::field()])
                    ->action(function (array $record, array $data, Schema $schema): void {
                        ConfirmItsYou::confirm($data, $schema);
                        app(CheckSwitches::class)->switchOn($record['check']);
                        $this->flushCachedTableRecords();
                        Notification::make()->title("\"{$record['name']}\" is on again")->success()->send();
                    }),
            ]);
    }

    /** @param  array{good: int, wrong: int}|null  $said */
    private static function tried(?array $said): ?string
    {
        return $said === null ? null : number_format($said['good']).' good, '.number_format($said['wrong']).' corrected';
    }
}
