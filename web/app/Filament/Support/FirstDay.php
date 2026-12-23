<?php

declare(strict_types=1);

namespace App\Filament\Support;

use App\Filament\Pages\GetTheApps;
use App\Models\AssistSession;
use App\Models\CaptureSession;
use App\Models\Device;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * A person's first day in the console, as the apps have it (their Library's Get started): whether this is their first
 * day at all (decided once, the first time the new Library shows: no recording and no device yet; a person who was
 * already using EchoLedger never gets the question or the sample), what EchoLedger is for (asked once; "skipped" for
 * Not now), whether the sample recording was opened, and whether Get started was hidden with ×. Kept per person in
 * `console_preferences.first_day`, so it is the same in every browser and every workspace. The steps' other ticks are
 * the server's own: a practice interview, a signed-in device, a recording.
 */
final class FirstDay
{
    public const USES = ['calls', 'meetings', 'interviews'];

    /** @return array{eligible: bool|null, use: string|null, sample: bool, hidden: bool} */
    public static function state(?User $user): array
    {
        $kept = is_array($user?->console_preferences['first_day'] ?? null) ? $user->console_preferences['first_day'] : [];
        $use = $kept['use'] ?? null;

        return [
            'eligible' => is_bool($kept['eligible'] ?? null) ? $kept['eligible'] : null,
            'use' => is_string($use) && ($use === 'skipped' || in_array($use, self::USES, true)) ? $use : null,
            'sample' => ($kept['sample'] ?? false) === true,
            'hidden' => ($kept['hidden'] ?? false) === true,
        ];
    }

    /**
     * Whether this is the person's first day: nothing recorded and no device the first time it is asked. Only a yes is
     * kept (so the steps stay while they tick); a no is worked out again on each draw, so nothing is written for
     * someone already using EchoLedger.
     */
    public static function decide(User $user): bool
    {
        $eligible = self::state($user)['eligible'];
        if ($eligible !== null) {
            return $eligible;
        }
        // Any recording or device ever (deleted or signed out too): someone who has used EchoLedger isn't new.
        if (CaptureSession::query()->withoutGlobalScopes()->where('user_id', $user->id)->exists()
            || Device::query()->withoutGlobalScopes()->where('user_id', $user->id)->exists()) {
            return false;
        }
        self::store($user, ['eligible' => true]);

        return true;
    }

    /** The question's answer, or "skipped" for Not now: either way it isn't asked again. */
    public static function answer(User $user, string $use): void
    {
        if ($use === 'skipped' || in_array($use, self::USES, true)) {
            self::store($user, ['use' => $use]);
        }
    }

    public static function sampleSeen(User $user): void
    {
        self::store($user, ['sample' => true]);
    }

    public static function hide(User $user): void
    {
        self::store($user, ['hidden' => true]);
    }

    /**
     * Get started's steps, in the apps' order, or null once every one is done. The steps only the apps can do point
     * to them (a practice interview needs the apps until the browser can measure its minutes).
     *
     * @param  array{eligible: bool|null, use: string|null, sample: bool, hidden: bool}  $state
     * @return list<array{id: string, title: string, done: bool, action: string, url: string|null}>|null
     */
    public static function steps(User $user, array $state): ?array
    {
        $apps = GetTheApps::getUrl();
        $steps = [];
        if ($state['use'] === 'interviews') {
            $practised = AssistSession::query()->withoutGlobalScopes()->where('user_id', $user->id)->where('practice', true)->exists();
            $steps[] = ['id' => 'practice', 'title' => __('Practice an interview'), 'done' => $practised, 'action' => __('Get the apps'), 'url' => $apps];
        }
        $signedIn = Device::query()->withoutGlobalScopes()->where('user_id', $user->id)->exists();
        $steps[] = ['id' => 'device', 'title' => __('Sign in your first device'), 'done' => $signedIn, 'action' => __('Get the apps'), 'url' => $apps];
        $recorded = CaptureSession::query()->withoutGlobalScopes()->where('user_id', $user->id)->whereNull('deleted_at')->exists();
        $steps[] = ['id' => 'first', 'title' => __('Make a test recording'), 'done' => $recorded, 'action' => __('Upload'), 'url' => null];
        $steps[] = ['id' => 'sample', 'title' => __('Explore a sample recording'), 'done' => $state['sample'], 'action' => __('Open'), 'url' => null];

        foreach ($steps as $step) {
            if (! $step['done']) {
                return $steps;
            }
        }

        return null;
    }

    /**
     * Writes only `first_day` into `console_preferences`, read again under a lock of the person's row, so a theme or a
     * sort saved by another request at the same moment is never written over.
     *
     * @param  array<string, bool|string>  $change
     */
    private static function store(User $user, array $change): void
    {
        $saved = DB::transaction(function () use ($user, $change): array {
            $row = User::query()->whereKey($user->id)->lockForUpdate()->first(['id', 'console_preferences']);
            $preferences = is_array($row?->console_preferences) ? $row->console_preferences : [];
            $kept = is_array($preferences['first_day'] ?? null) ? $preferences['first_day'] : [];
            $preferences['first_day'] = array_merge($kept, $change);
            User::query()->whereKey($user->id)->update(['console_preferences' => json_encode($preferences)]);

            return $preferences;
        });
        $user->console_preferences = $saved;
        $user->syncOriginalAttribute('console_preferences');
    }
}
