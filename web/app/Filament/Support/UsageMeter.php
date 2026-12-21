<?php

declare(strict_types=1);

namespace App\Filament\Support;

use App\Models\Plan;
use App\Services\Entitlements\Entitlements;
use App\Support\AssistName;
use Illuminate\Support\Carbon;

/**
 * Settings › Profile's meter (PR-H02): the month's minutes and the assistant's live time in words, with a bar where
 * there is a limit, from the same numbers as GET /api/me/entitlements (Entitlements::meters()). "52 of 120 free minutes
 * left this month" on Free, "… minutes left this month" on other plans, ":used minutes used this month" without a limit
 * (no bar, no "left"); "Call Assistant: 12 of 15 minutes left" (Live Assist until the ca_names flag is on for the
 * person, AssistName); since CA-A10 "Screen help: 3 of 5 looks left". Nothing for a
 * meter whose limit is 0 (not in the plan). Upgrade only on Free, for someone who may ask for a plan and has no request
 * open.
 */
final class UsageMeter
{
    /** From this share used, the bar turns amber. */
    public const HIGH = 0.9;

    /**
     * @return array{lines: list<array{words: string, label: string, used: int, limit: int|null, percent: int, high: bool}>, resets: string, upgrade: string|null}|null
     */
    public static function for(SettingsContext $context): ?array
    {
        $meters = app(Entitlements::class)->meters($context->user, $context->workspaceId());
        $free = $context->plan()->key === Plan::FREE;
        $lines = [];

        $minutes = $meters['monthly_minutes'];
        $limit = $minutes['limit'] === null ? null : (int) $minutes['limit'];
        if ($limit === null) {
            $lines[] = self::line(__(':used minutes used this month', ['used' => number_format($minutes['used'])]), __('Minutes this month'), $minutes['used'], null);
        } elseif ($limit > 0) {
            $left = max(0, $limit - $minutes['used']);
            $words = $free
                ? __(':left of :limit free minutes left this month', ['left' => number_format($left), 'limit' => number_format($limit)])
                : __(':left of :limit minutes left this month', ['left' => number_format($left), 'limit' => number_format($limit)]);
            $lines[] = self::line($words, __('Minutes this month'), min($limit, $minutes['used']), $limit);
        }

        $assist = $meters['assist_seconds'];
        // The assistant's name as the ca_names flag says for the person.
        $name = fn (string $new, array $replace = []): string => AssistName::t($new, $replace, $context->user);
        if ($assist['limit'] === null) {
            // The super admin: no limit, so no bar (the words of Call Assistant › Sessions).
            $lines[] = self::line($name('Call Assistant: No time limit'), $name('Call Assistant this month'), intdiv($assist['used'], 60), null);
        } elseif ($assist['limit'] > 0) {
            $all = intdiv($assist['limit'], 60);
            $left = intdiv(max(0, $assist['limit'] - $assist['used']), 60);
            $lines[] = self::line($name('Call Assistant: :left of :limit minutes left', ['left' => number_format($left), 'limit' => number_format($all)]), $name('Call Assistant this month'), $all - $left, $all);
        }
        // Since CA-A10: Screen help's looks (pictures of a window sent to the Assistant), under the assistant's time, while the
        // ca_screen_help flag is on for the person (until every app ships screen help).
        $looks = $meters['screen_looks'];
        if ($context->flag('ca_screen_help') && $looks['limit'] === null) {
            $lines[] = self::line(__('Screen help: No limit'), __('Screen help this month'), $looks['used'], null);
        } elseif ($context->flag('ca_screen_help') && $looks['limit'] > 0) {
            $left = max(0, $looks['limit'] - $looks['used']);
            $lines[] = self::line(__('Screen help: :left of :limit looks left', ['left' => number_format($left), 'limit' => number_format($looks['limit'])]), __('Screen help this month'), $looks['used'], $looks['limit']);
        }
        if ($lines === []) {
            return null;
        }
        $buyer = $free && $context->flag('buyer') && ! $context->flag('member') && ! $context->hasOpenRequest() && $context->higherPlans() !== [];

        return [
            'lines' => $lines,
            'resets' => __('Resets :date', ['date' => self::day($minutes['resets_at'])]),
            'upgrade' => $buyer ? UpgradeFlow::chooseUrl($context->higherPlans()[0]->key) : null,
        ];
    }

    /**
     * "1 Jan" · "1 جنوری", with the year in another year: the day as written in [$at]'s own offset (the 1st, not the
     * 31st in UTC), in the console's language.
     */
    private static function day(string $at): string
    {
        $date = Carbon::parse($at);
        $thisYear = $date->year === Carbon::now($date->getTimezone())->year;

        return ConsoleDates::format($date, $thisYear ? 'j M' : 'j M Y', $thisYear ? 'j F' : 'j F Y');
    }

    /** @return array{words: string, label: string, used: int, limit: int|null, percent: int, high: bool} */
    private static function line(string $words, string $label, int $used, ?int $limit): array
    {
        $share = $limit !== null && $limit > 0 ? min(1, $used / $limit) : 0;

        return ['words' => $words, 'label' => $label, 'used' => $used, 'limit' => $limit, 'percent' => (int) round($share * 100), 'high' => $share >= self::HIGH];
    }
}
