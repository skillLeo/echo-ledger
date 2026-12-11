<?php

declare(strict_types=1);

namespace App\Filament\Admin;

use App\Filament\Admin\Pages\ApiCredentials;
use App\Services\AuditLog;
use App\Services\Staff\StaffAccess;
use App\Stt\SttRefusals;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Callout;
use Filament\Schemas\Components\Component;
use Filament\Support\Icons\Heroicon;

/**
 * ADM-01: the red banner on the admin dashboard and on Settings while AssemblyAI refused a live session for no credit
 * or a bad key in the last 24 hours (App\Stt\SttRefusals::alert): how many, since when, the last one, a link to
 * AssemblyAI's billing and "I've added credit", which takes it away until the next refusal. For the staff who manage
 * settings only; it is added only while there is something to say.
 */
final class SttRefusalBanner
{
    /** @return list<Component> */
    public static function components(): array
    {
        if (! StaffAccess::can('settings.manage')) {
            return [];
        }
        $alert = app(SttRefusals::class)->alert();
        if ($alert === null) {
            return [];
        }
        $noCredit = $alert['kinds']['no_credit'] ?? 0;
        $badKey = $alert['kinds']['bad_key'] ?? 0;
        $heading = match (true) {
            $noCredit > 0 && $badKey > 0 => 'Live sessions refused: no AssemblyAI credit, and the key is not accepted',
            $noCredit > 0 => 'Live sessions refused: no AssemblyAI credit',
            default => 'Live sessions refused: AssemblyAI does not accept the key',
        };
        $count = $alert['count'];
        $lines = [
            $count.' live '.($count === 1 ? 'session' : 'sessions').' refused since '.$alert['since']->format('Y-m-d H:i T')
                .'. The last one at '.$alert['last_at']->format('Y-m-d H:i T').' ('.$alert['last_at']->diffForHumans().').',
            $noCredit > 0 ? 'Live captions, dictation and Live Assist can\'t start until credit is added: in AssemblyAI, Workspace › Settings › Billing.' : null,
            $badKey > 0 ? 'AssemblyAI does not accept the server\'s key: check it on API Credentials.' : null,
            // Reports from the apps are believed only after a streaming token (SttRefusalController), yet a refusal the
            // server saw itself is the firmer sign, so the admin is told which it is.
            $alert['server'] ? 'The server\'s own request to AssemblyAI was refused too.' : 'Only the apps reported it so far; the server\'s own requests to AssemblyAI have not been refused.',
        ];

        return [
            Callout::make($heading)
                ->danger()
                ->icon(Heroicon::OutlinedExclamationTriangle)
                ->description(implode(' ', array_filter($lines)))
                ->key('stt-refusals')
                ->extraAttributes(['data-stt-refusals' => true, 'role' => 'alert'])
                ->actions([
                    Action::make('openAssemblyAiBilling')->label('Open AssemblyAI billing')->icon(Heroicon::OutlinedArrowTopRightOnSquare)
                        ->url(SttRefusals::BILLING_URL, shouldOpenInNewTab: true)->color('danger'),
                    ...($badKey > 0 ? [Action::make('openApiCredentials')->label('API Credentials')->color('gray')
                        ->url(ApiCredentials::getUrl(panel: 'admin'))] : []),
                    Action::make('sttCreditAdded')->label($noCredit > 0 ? 'I\'ve added credit' : 'I\'ve fixed the key')->color('gray')
                        ->requiresConfirmation()
                        ->modalHeading('Hide this alert?')
                        ->modalDescription('It comes back with the next refused live session.')
                        ->modalSubmitActionLabel('Hide it')
                        ->visible(fn (): bool => StaffAccess::can('settings.manage'))
                        ->action(function (): void {
                            app(SttRefusals::class)->clear();
                            app(AuditLog::class)->record('stt_refusals_cleared', (int) auth()->id(), null, 'Hid the refused live sessions alert');
                            Notification::make()->title('Alert hidden. It comes back with the next refused live session.')->success()->send();
                        }),
                ]),
        ];
    }
}
