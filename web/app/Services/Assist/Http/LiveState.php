<?php

declare(strict_types=1);

namespace App\Services\Assist\Http;

use App\Models\AssistSession;
use Illuminate\Support\Facades\Cache;

/**
 * What the requests of one HTTP-mode session share, apart from the call's words (those are LiveContext and the stored
 * turns): the mode last announced to the app, how many finals the other side has sent, whether Me is speaking now
 * (`me_speaking`), and the session's Go deeper count. Counters and names only.
 */
class LiveState
{
    public const TTL_SECONDS = 10800;

    /** `me_speaking` on lasts this long without a refresh (the relay's ME_SPEAKING_TTL): a lost "off" never leaves it on. */
    public const SPEAKING_MS = 4000;

    /** @return array{mode: string|null, limited: bool} the mode the app was last told, and whether the budget put it there */
    public function mode(AssistSession $session): array
    {
        $stored = Cache::get('assist.live.mode.'.$session->id);

        return is_array($stored) ? ['mode' => is_string($stored['mode'] ?? null) ? $stored['mode'] : null, 'limited' => (bool) ($stored['limited'] ?? false)] : ['mode' => null, 'limited' => false];
    }

    public function setMode(AssistSession $session, string $mode, bool $limited = false): void
    {
        Cache::put('assist.live.mode.'.$session->id, ['mode' => $mode, 'limited' => $limited], self::TTL_SECONDS);
    }

    /** How many finals the other side has sent: a held question ends when this moves past its own. */
    public function otherFinals(AssistSession $session): int
    {
        return (int) Cache::get('assist.live.other.'.$session->id, 0);
    }

    public function otherFinalSent(AssistSession $session): int
    {
        $key = 'assist.live.other.'.$session->id;
        Cache::add($key, 0, self::TTL_SECONDS);

        return (int) Cache::increment($key);
    }

    /** `me_speaking`: on (for SPEAKING_MS unless refreshed) or off. */
    public function setSpeaking(AssistSession $session, bool $on): void
    {
        $key = 'assist.live.speaking.'.$session->id;
        if ($on) {
            Cache::put($key, microtime(true) + self::SPEAKING_MS / 1000, self::TTL_SECONDS);
        } else {
            Cache::forget($key);
        }
    }

    /**
     * Whether Me is speaking now: then a new question's answer is announced beside the card, and nothing carries
     * `replaces`.
     *
     * @phpstan-impure
     */
    public function speaking(AssistSession $session): bool
    {
        $until = Cache::get('assist.live.speaking.'.$session->id);

        return is_float($until) && microtime(true) < $until;
    }

    /** Go deepers on a heavier model this session (the card's), counted once their first words reached the card. */
    public function deepers(AssistSession $session): int
    {
        return (int) Cache::get('assist.live.deepers.'.$session->id, 0);
    }

    public function deeperShown(AssistSession $session): void
    {
        $key = 'assist.live.deepers.'.$session->id;
        Cache::add($key, 0, self::TTL_SECONDS);
        Cache::increment($key);
    }

    /** Whether the app has had `budget_light` for the deep jobs running on Light now (it comes once, ModeChoice). */
    public function lightNoticed(AssistSession $session): bool
    {
        return (bool) Cache::get('assist.live.light.'.$session->id, false);
    }

    public function setLightNoticed(AssistSession $session, bool $noticed): void
    {
        Cache::put('assist.live.light.'.$session->id, $noticed, self::TTL_SECONDS);
    }

    public function forget(AssistSession $session): void
    {
        Cache::forget('assist.live.mode.'.$session->id);
        Cache::forget('assist.live.light.'.$session->id);
        Cache::forget('assist.live.other.'.$session->id);
        Cache::forget('assist.live.speaking.'.$session->id);
    }
}
