<?php

declare(strict_types=1);

namespace App\Filament\Concerns;

use App\Filament\Support\ConfirmItsYou;
use App\Services\SettingsRepository;
use App\Stt\Drivers\AssemblyAiDriver;
use App\Support\SoundInEurope;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Schemas\Components\Callout;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;

/**
 * "Data region" on the Settings page. The privacy page says Europe (SoundInEurope), so another place shows a warning at once,
 * and is saved only after a yes to one question, each time.
 */
trait AsksBeforeLeavingEurope
{
    private const STAYS_IN_EUROPE = 'The data region stays Europe: a file cannot change that. Choose it here, under Recording.';

    /** The place that somebody said yes to, for the one request in which they did: a browser can neither see nor send it. */
    private ?string $regionYes = null;

    /** @return list<Component> the field and the warning under it */
    private static function regionFields(): array
    {
        return [
            Select::make('assemblyai_region')->label('Data region')->options([AssemblyAiDriver::EUROPE => 'Europe (default)', 'us' => 'United States'])
                ->required()->selectablePlaceholder(false)->live(),
            // In the frame of the red line (filament.admin.problem-line), so its sign and its title look the same.
            Group::make([Callout::make(SoundInEurope::PAGE_SAYS)->danger()->icon(Heroicon::OutlinedGlobeEuropeAfrica)->description(SoundInEurope::THEN_WRONG)])
                ->visible(fn (Get $get): bool => $get('assemblyai_region') !== AssemblyAiDriver::EUROPE)
                ->extraAttributes(['data-problem-line' => true, 'data-region-warning' => true, 'role' => 'alert'])->columnSpanFull(),
        ];
    }

    /** Whether [$region] is a move away from Europe that nobody has said yes to. */
    private function leavesEurope(mixed $region): bool
    {
        return $region !== AssemblyAiDriver::EUROPE && $region !== $this->regionYes && SoundInEurope::isTrue();
    }

    /** What is saved for [$region]: without a yes the stored one stays. save() has asked before; this holds for every other way. */
    private function regionToSave(mixed $region): mixed
    {
        return $this->leavesEurope($region) ? app(SettingsRepository::class)->get('assemblyai.region') : $region;
    }

    /**
     * Takes another place than Europe out of the settings of a file ([$incoming]), which may be older than our promise: it is
     * chosen on the page, by a person who was asked. True when it did.
     *
     * @param  array<string, mixed>  $incoming
     */
    private function keepsEurope(array &$incoming): bool
    {
        if (! array_key_exists('assemblyai.region', $incoming) || ! $this->leavesEurope($incoming['assemblyai.region'])) {
            return false;
        }
        unset($incoming['assemblyai.region']);

        return true;
    }

    /** The question, with the code of "Confirm it's you" in the same window when it is needed. */
    public function otherRegionAction(): Action
    {
        return Action::make('otherRegion')->modalHeading('Send customers\' calls to the United States?')
            ->modalDescription(fn (): string => ConfirmItsYou::withLine(SoundInEurope::PAGE_SAYS.' '.SoundInEurope::THEN_WRONG))
            ->modalIcon(Heroicon::OutlinedGlobeEuropeAfrica)->modalIconColor('danger')->modalWidth('md')
            ->modalSubmitAction(fn (Action $action): Action => $action->label('Yes, use the United States')->color('danger'))
            ->modalCancelAction(false)
            ->extraModalFooterActions([
                Action::make('keepEurope')->label('Keep Europe')->color('gray')->cancelParentActions()
                    ->action(fn () => $this->data['assemblyai_region'] = AssemblyAiDriver::EUROPE),
            ])
            ->beforeFormFilled(fn () => ConfirmItsYou::sendCode())
            ->schema(fn (): array => [ConfirmItsYou::field()])
            ->action(function (array $data, Schema $schema): void {
                ConfirmItsYou::confirm($data, $schema);
                $this->regionYes = $this->data['assemblyai_region'] ?? null;
                $this->save(app(SettingsRepository::class));
            });
    }
}
