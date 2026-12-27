<?php

declare(strict_types=1);

namespace App\Filament\Admin\Pages;

use App\Filament\Support\ConfirmItsYou;
use App\Filament\Support\Notice as Notification;
use App\Services\Accuracy\AccuracyLab as Lab;
use App\Services\AuditLog;
use App\Services\Staff\StaffAccess;
use App\Services\Workspaces\CurrentWorkspace;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Pages\Page;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Str;
use UnitEnum;

/**
 * Accuracy Lab (since v1.2, owner only): engines scored against the owner's reference transcripts, per category (since
 * v1.5 Urdu, English and mixed, the original transcript and the Roman Urdu view apart), and "Apply winners" to put the
 * best one first in Settings → Engine per language.
 */
class AccuracyLab extends Page
{
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedBeaker;

    protected static string|BackedEnum|null $activeNavigationIcon = Heroicon::Beaker;

    protected static string|UnitEnum|null $navigationGroup = 'System';

    protected static ?int $navigationSort = 6;

    protected static ?string $title = 'Accuracy Lab';

    protected string $view = 'filament.pages.accuracy-lab';

    public static function canAccess(): bool
    {
        return StaffAccess::can('devices.reports');
    }

    /** @return array<string, mixed> */
    protected function getViewData(): array
    {
        return ['report' => app(Lab::class)->report((int) CurrentWorkspace::id()), 'settingsUrl' => Settings::getUrl(panel: 'admin')];
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('apply_winners')->label('Apply winners')->icon(Heroicon::OutlinedTrophy)
                // It changes Settings → Engine per language (routing.final): a settings change, not a report.
                ->authorize(fn (): bool => StaffAccess::can('settings.manage'))
                ->requiresConfirmation()
                ->modalDescription('For each category, the engine with the lowest word error rate on the original transcript (the Roman Urdu view breaks ties) becomes the first engine of its list in Settings → Engine per language: Urdu, English, Auto for mixed calls, and Arabic. The other engines keep their order behind it. Engines not scored yet never win, and the list the other languages share is left as it is. Mixed Arabic and English has no list of its own, and Microsoft never becomes first for Arabic, Urdu or mixed calls. A model chosen by name puts its engine first only when it is the model set on Settings, as that is the one new recordings run.')
                ->visible(fn (): bool => app(Lab::class)->report((int) CurrentWorkspace::id())['languages'] !== [])
                ->schema([ConfirmItsYou::field()])
                ->action(function (array $data, Schema $schema): void {
                    ConfirmItsYou::confirm($data, $schema);
                    $lab = app(Lab::class);
                    // Winners that change no list, each with its reason.
                    $kept = implode(' ', array_map(fn (array $l): string => $l['label'].': '.$l['winner_note'], array_filter(
                        $lab->report((int) CurrentWorkspace::id())['languages'], fn (array $l): bool => $l['winner_note'] !== null)));
                    $changed = $lab->useWinners((int) CurrentWorkspace::id());
                    if ($changed !== []) {
                        app(AuditLog::class)->record('settings_changed', (int) auth()->id(), null, Str::limit('Accuracy Lab winners applied: '.implode(', ', array_map(
                            fn (array $c): string => $c['language'].' → '.$c['provider'], $changed)), 250, '…'), ['keys' => ['routing.final']]);
                    }
                    if ($changed === [] && $kept !== '') {
                        Notification::make()->title('No list was changed.')->body($kept)->warning()->send();

                        return;
                    }
                    Notification::make()->title($changed === [] ? 'Nothing to change yet.' : 'First engine now: '.implode(', ', array_map(
                        fn (array $c): string => $c['language'].' → '.$c['provider'], $changed)))
                        ->body($kept !== '' ? $kept : null)->url($changed !== [] && Settings::canAccess() ? Settings::getUrl(panel: 'admin') : null)->success()->send();
                }),
        ];
    }
}
