<?php

declare(strict_types=1);

namespace App\Filament\Resources\CaptureSessions\Widgets;

use App\Filament\Auth\EditProfile;
use App\Filament\Support\ConsoleV2;
use App\Filament\Support\SettingsContext;
use App\Services\Entitlements\Entitlements;
use App\Services\Workspaces\CurrentWorkspace;
use App\Services\Workspaces\PlanLimits;
use Filament\Widgets\Widget;

/**
 * "This month's minutes are used up · Plan & usage" above the Library (since v1.6.1): one slim line while the plan's
 * minutes are used up (full storage has its banner over every page since PARITY); on Free without a Groq key (since v1.7) "Transcripts use your own Groq key · Add
 * key". A notice about something still true: no timer, × and a swipe close it until the next visit.
 */
class PlanLimitWidget extends Widget
{
    protected static bool $isLazy = false;

    protected int|string|array $columnSpan = 'full';

    protected string $view = 'filament.widgets.plan-limit-chip';

    public static function canView(): bool
    {
        return self::reached() !== null;
    }

    /**
     * Which limit is used up now: 'minutes' (not where the person's own key goes on, on Free), or, on a plan without
     * included transcription and without a Groq key, 'key'; else none. Full storage has its own banner over every page (filament.storage-banner).
     */
    public static function reached(): ?string
    {
        $workspace = (int) CurrentWorkspace::id();
        if ($workspace <= 0) {
            return null;
        }
        $limits = app(PlanLimits::class);
        $minutes = $limits->limit($workspace, 'monthly_minutes', CurrentWorkspace::userId());
        if ($minutes !== null && $minutes > 0 && $limits->minutesReached($workspace, CurrentWorkspace::userId())
            && ! app(Entitlements::class)->goesOnWithOwnKey($workspace, CurrentWorkspace::userId())) {
            return 'minutes';
        }
        $context = SettingsContext::current();

        return $context !== null && $context->flag('needs_key') ? 'key' : null;
    }

    /** @return array{label: string, action: string, url: string, state: string, limit: string|null} */
    protected function getViewData(): array
    {
        $limit = self::reached();

        return [
            'limit' => $limit,
            // In the console's language (QA-M13); English as before.
            'label' => match ($limit) {
                'key' => __('Transcripts use your own Groq key.'),
                default => __('This month\'s minutes are used up'),
            },
            // UX-18: the page's name in the new console is the account menu's (classic keeps its words).
            'action' => __($limit === 'key' ? 'Add key' : (ConsoleV2::any() ? 'Plan & billing' : 'Plan & usage')),
            'url' => $limit === 'key' ? EditProfile::settingsUrl('transcription-key') : EditProfile::settingsUrl('plan'),
            'state' => $limit.':'.now()->format('Y-m'),
        ];
    }
}
