<?php

declare(strict_types=1);

namespace App\Filament\Admin;

use App\Filament\Admin\Pages\ApiCredentials;
use App\Services\Staff\StaffAccess;
use App\Services\Usage\AiRest;
use Filament\Actions\Action;
use Filament\Schemas\Components\Callout;
use Filament\Schemas\Components\Component;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Carbon;

/**
 * The red banner on the admin dashboard and on Settings while Anthropic answers nothing because our account has no credit
 * or reached a spend limit (AiRest): since when, what stands still, and the button to fix it. One banner, however many
 * questions were refused; it goes away by itself with the first answer. For the staff who manage settings only.
 */
final class AiRestBanner
{
    public const DASHBOARD_URL = 'https://platform.claude.com/settings/billing';

    /** @return list<Component> */
    public static function components(): array
    {
        $open = AiRest::open();
        if ($open === null || ! StaffAccess::can('settings.manage')) {
            return [];
        }
        $limit = $open['kind'] === AiRest::LIMIT;

        return [
            Callout::make($limit ? 'The AI is paused: the Anthropic spend limit is reached' : 'The AI is paused: no Anthropic credit')
                ->danger()
                ->icon(Heroicon::OutlinedExclamationTriangle)
                ->description(($limit ? 'Raise the limit, or wait until it starts again. ' : 'Add credit in the Anthropic dashboard. ')
                    .'Started '.self::time($open['since']).', last refused '.self::time($open['last_at']).'. '
                    .'Views, notes, Ask, Get ready, reports, titles and screen descriptions stand still, and live help uses its second engine where it has one. '
                    .'Recording, transcripts and captions go on. One question tries again every '.intdiv(AiRest::PAUSE_SECONDS, 60).' minutes; the first answer ends this.')
                ->key('ai-rest')
                ->extraAttributes(['data-ai-rest' => true, 'role' => 'alert'])
                ->actions([
                    Action::make('openAnthropicDashboard')->label('Open Anthropic dashboard')->icon(Heroicon::OutlinedArrowTopRightOnSquare)->color('danger')
                        ->url(self::DASHBOARD_URL, shouldOpenInNewTab: true),
                    ...(StaffAccess::can('credentials.manage')
                        ? [Action::make('openAnthropicCredentials')->label(SttRefusalBanner::CREDENTIALS)->icon(Heroicon::OutlinedKey)->color('gray')->url(ApiCredentials::getUrl(panel: 'admin'))]
                        : []),
                ]),
        ];
    }

    private static function time(int $ms): string
    {
        return Carbon::createFromTimestampMs($ms)->diffForHumans();
    }
}
