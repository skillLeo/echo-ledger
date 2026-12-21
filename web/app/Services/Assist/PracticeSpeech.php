<?php

declare(strict_types=1);

namespace App\Services\Assist;

use App\Enums\SttProviderKey;
use App\Enums\SttUseCase;
use App\Exceptions\ApiError;
use App\Models\AssistSession;
use App\Models\Device;
use App\Models\PracticeSpeechGrant;
use App\Models\UsageLedgerEntry;
use App\Services\SettingsRepository;
use App\Services\Usage\StreamingGrants;
use App\Services\Usage\UsageLedger;
use App\Stt\Data\StreamingGrant;
use Illuminate\Support\Facades\DB;

/**
 * A practice's speech (V23-08): the desktop hears the person's answers with a streaming speech token and reports the
 * time with use case `practice` and its Live Assist session (docs/API.md 2.0.0-aw). That time is the practice's: its
 * cost comes off the month's Practice budget (AssistPlans::spent), never the person's transcription minutes, so someone
 * with none left can still practise.
 *
 * Only streaming under a practice token counts so: each token is noted as a grant (the device, the practice, when it was
 * minted, how long its streaming may last), and a report counts against one of that device's grants for the practice,
 * while the grant is open (its lifetime plus GRACE_SECONDS) and has that much time left, and while all of the
 * practice's reports fit in its own time. Anything else is billed as dictation, as is a report once Practice's budget is
 * used up: the spend happened, so it is never dropped.
 */
final class PracticeSpeech
{
    /** The use case of a practice's speech, in `POST /api/stt/token`, `POST /api/usage` and the usage ledger. */
    public const USE_CASE = 'practice';

    /** A practice is given no speech token this long after it started (a recording's live captions neither). */
    public const MAX_HOURS = 4;

    /** A grant's reports count this long after its token's lifetime: the last socket's report comes after it closed. */
    public const GRACE_SECONDS = 300;

    /** What a practice's reports may add up to beyond its own time (its end, or now, less its start). */
    public const ALLOWANCE_SECONDS = 60;

    /** A practice token needs room in Practice's budget for this much speech at dictation's price. */
    public const ROOM_SECONDS = 180;

    public function __construct(private readonly AssistPlans $plans, private readonly SettingsRepository $settings, private readonly StreamingGrants $grants) {}

    /**
     * The practice session [$sessionId] names, when it is [$device]'s person's: null when none is named or it is not a
     * practice (dictation then), `404 session_not_found` when it is nobody's or someone else's.
     */
    public function session(Device $device, ?string $sessionId): ?AssistSession
    {
        if ($sessionId === null || $sessionId === '') {
            return null;
        }
        $session = AssistSession::query()->withoutGlobalScopes()->withTrashed()->whereKey($sessionId)->where('user_id', $device->user_id)->first();
        if (! $session instanceof AssistSession) {
            throw new ApiError(404, 'session_not_found', 'Session not found.');
        }

        return $session->practice ? $session : null;
    }

    /**
     * The practice a speech token is asked for, as session() finds it, and only while it can be heard: one [$device]
     * started (`404 session_not_found` otherwise), not deleted, ended or abandoned (its app stopped refreshing its token,
     * the rule that ends such sessions), and younger than MAX_HOURS (`409 session_ended`).
     */
    public function forToken(Device $device, ?string $sessionId): ?AssistSession
    {
        $practice = $this->session($device, $sessionId);
        if ($practice === null) {
            return null;
        }
        if ($practice->device_id !== $device->id) {
            throw new ApiError(404, 'session_not_found', 'Session not found.');
        }
        $quiet = now()->subSeconds((int) config('assist.abandoned_after_seconds', 1200));
        if ($practice->trashed() || $practice->ended() || $practice->started_at->lte(now()->subHours(self::MAX_HOURS))
            || ($practice->last_token_at ?? $practice->started_at)->lt($quiet)) {
            throw new ApiError(409, 'session_ended', 'This practice has ended.');
        }

        return $practice;
    }

    /**
     * `402 budget_exhausted` unless Practice's budget has time left and room for ROOM_SECONDS of speech at dictation's
     * price on [$provider]; what the practice's own relay token holds is left out (it is the same practice).
     */
    public function assertRoom(AssistSession $practice, SttProviderKey $provider): void
    {
        $this->plans->assertLeft($practice->workspace_id, $practice->user_id, true, $practice->id, $this->roomCents($provider));
    }

    /** US cents ROOM_SECONDS of one channel of dictation cost on [$provider]; 1 for a free engine (some budget left). */
    public function roomCents(SttProviderKey $provider): int
    {
        $price = UsageLedger::isBillable($provider) ? $this->settings->priceFor($provider, SttUseCase::Dictation) : 0.0;

        return max(1, (int) ceil(round($price * self::ROOM_SECONDS / 3600 * 100, 6)));
    }

    /**
     * Notes the token [$grant] just minted for [$device] to hear [$practice]. Its streaming lasts as long as the
     * provider lets a socket opened with it last (the time to open it and the longest session), at most MAX_HOURS.
     */
    public function grant(Device $device, AssistSession $practice, StreamingGrant $grant): PracticeSpeechGrant
    {
        $now = now();
        $longest = array_values(array_filter(array_map(fn (array $g): mixed => $g['max_session_seconds'] ?? null, $grant->grants), 'is_int'));
        $redeem = $grant->expiresAt !== null ? max(0, (int) ceil($now->diffInSeconds($grant->expiresAt))) : 0;
        $lifetime = min(self::MAX_HOURS * 3600, $longest === [] ? self::MAX_HOURS * 3600 : $redeem + max($longest));

        return PracticeSpeechGrant::query()->create([
            'user_id' => $device->user_id,
            'device_id' => $device->id,
            'assist_session_id' => $practice->id,
            'provider' => $grant->provider,
            'minted_at' => $now,
            'lifetime_ms' => $lifetime * 1000,
            'open_until' => $now->copy()->addSeconds($lifetime + self::GRACE_SECONDS),
        ]);
    }

    /**
     * Stores [$device]'s report [$data] of use case `practice` about [$practice] (UsageLedger::recordStreaming): as the
     * practice's speech, one channel, when it counts against one of the device's grants for it (claim()), else as
     * dictation (dictationChannels()). A repeat returns the stored row and takes nothing from a grant.
     *
     * @param  array{report_id: string, use_case: string, provider: string, session_id?: string|null, streamed_ms: int|string, channels: int|string, ended_at?: string|null}  $data  validated body
     * @return array{entry: UsageLedgerEntry, duplicate: bool}
     */
    public function report(Device $device, AssistSession $practice, array $data, UsageLedger $ledger): array
    {
        return DB::transaction(function () use ($device, $practice, $data, $ledger): array {
            // The practice's grants first: one report at a time takes from them.
            $grants = PracticeSpeechGrant::query()->where('assist_session_id', $practice->id)->orderBy('minted_at')->lockForUpdate()->get();
            $stored = UsageLedgerEntry::query()->withoutGlobalScopes()->where('user_id', $device->user_id)->where('report_id', $data['report_id'])->first();
            if ($stored instanceof UsageLedgerEntry) {
                return ['entry' => $stored, 'duplicate' => true];
            }
            if ($this->claim($device, $practice, $grants->all(), (int) $data['streamed_ms'])) {
                // One channel: a practice's token streams the microphone alone, whatever the report says.
                return $ledger->recordStreaming($device, [...$data, 'channels' => 1], $practice);
            }

            return $ledger->recordStreaming($device, [...$data, 'use_case' => SttUseCase::Dictation->value, 'channels' => $this->dictationChannels($device, (int) $data['channels'])]);
        });
    }

    /**
     * The channels a report that names a practice but is billed as dictation counts: what it says, or what the device's
     * latest speech token had, the more (a call's two channels never pass for one).
     */
    public function dictationChannels(Device $device, int $reported): int
    {
        return max($reported, $this->grants->latestChannels($device) ?? $reported);
    }

    /**
     * Whether [$streamedMs] reported by [$device] counts as [$practice]'s speech, taken from the first of the device's
     * [$grants] still open with that much left. Never for a deleted practice, or one that ended more than GRACE_SECONDS
     * ago; never past the practice's own time and ALLOWANCE_SECONDS; never once Practice's budget is used up.
     *
     * @param  list<PracticeSpeechGrant>  $grants  the practice's grants, oldest first, locked
     */
    private function claim(Device $device, AssistSession $practice, array $grants, int $streamedMs): bool
    {
        $now = now();
        if ($practice->trashed() || ($practice->ended() && ($practice->ended_at ?? $now)->lt($now->copy()->subSeconds(self::GRACE_SECONDS)))) {
            return false;
        }
        $own = (int) max(0, $practice->started_at->diffInMilliseconds($practice->ended_at ?? $now)) + self::ALLOWANCE_SECONDS * 1000;
        $used = array_sum(array_map(fn (PracticeSpeechGrant $g): int => $g->used_ms, $grants));
        if ($used + $streamedMs > $own) {
            return false;
        }
        $grant = null;
        foreach ($grants as $candidate) {
            if ($candidate->device_id === $device->id && $candidate->open_until->gte($now) && $candidate->left() >= $streamedMs) {
                $grant = $candidate;
                break;
            }
        }
        if ($grant === null || $this->plans->left($practice->workspace_id, $practice->user_id, true, $practice->id)['cents_left'] <= 0) {
            return false;
        }
        $grant->forceFill(['used_ms' => $grant->used_ms + $streamedMs])->save();

        return true;
    }
}
