<?php

declare(strict_types=1);

namespace App\Services\Assist;

use App\Enums\SttProviderKey;
use App\Enums\SttUseCase;
use App\Exceptions\ApiError;
use App\Models\AssistSession;
use App\Models\Device;
use App\Models\PracticeSpeechGrant;
use App\Models\Scopes\WorkspaceScope;
use App\Models\UsageLedgerEntry;
use App\Models\User;
use App\Services\SettingsRepository;
use App\Services\Usage\StreamingGrants;
use App\Services\Usage\UsageLedger;
use App\Stt\Data\StreamingGrant;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * A practice's speech (V23-08): the desktop hears the person's answers with a streaming speech token and reports the
 * time with use case `practice` and its Live Assist session (docs/API.md 2.0.0-ax). That time is the practice's: its
 * cost comes off the month's Practice budget (AssistPlans::spent), never the person's transcription minutes, so someone
 * with none left can still practise.
 *
 * Only streaming under a practice token counts so: each token is noted as a grant (the device, the practice, when it was
 * minted, how long its streaming may last), and a report counts against that device's grants for the practice that
 * are open (their lifetime plus GRACE_SECONDS), as much from each as it has left, oldest first, while all of the
 * practice's reports fit in its own time and the report's cost fits in what Practice's budget has left. Anything else
 * is billed as dictation: the spend happened, so it is never dropped.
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
        return max(1, (int) ceil($this->cents($provider, self::ROOM_SECONDS * 1000)));
    }

    /** US cents [$ms] of one channel of speech cost on [$provider] at dictation's price, as the usage ledger prices it. */
    private function cents(SttProviderKey $provider, int $ms): float
    {
        $price = UsageLedger::isBillable($provider) ? $this->settings->priceFor($provider, SttUseCase::Dictation) : 0.0;

        return round($price * $ms / 3_600_000 * 100, 6);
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
     * practice's speech, one channel, when it counts against the device's grants for it (claim()), else as dictation
     * (dictationChannels()). A repeat returns the stored row and takes nothing from a grant.
     *
     * @param  array{report_id: string, use_case: string, provider: string, session_id?: string|null, streamed_ms: int|string, channels: int|string, ended_at?: string|null}  $data  validated body
     * @return array{entry: UsageLedgerEntry, duplicate: bool}
     */
    public function report(Device $device, AssistSession $practice, array $data, UsageLedger $ledger): array
    {
        // What the device has left for streaming is kept in the cache, which may be a table of this database: taken before the
        // transaction, so a token given meanwhile is never written over with what the cache held when it began.
        $counted = $ledger->countStreaming($device, $data);

        return DB::transaction(function () use ($device, $practice, $data, $ledger, $counted): array {
            // The person first, as AssistBudget: what is left of the Practice budget is spent by one request at a time. Then
            // the practice's grants: one report at a time takes from them.
            User::query()->whereKey($device->user_id)->lockForUpdate()->value('id');
            $grants = PracticeSpeechGrant::query()->where('assist_session_id', $practice->id)->orderBy('minted_at')->lockForUpdate()->get();
            $stored = UsageLedgerEntry::query()->withoutGlobalScopes()->where('user_id', $device->user_id)->where('report_id', $data['report_id'])->first();
            if ($stored instanceof UsageLedgerEntry) {
                return ['entry' => $stored, 'duplicate' => true];
            }
            if ($this->claim($device, $practice, $grants->all(), (int) $data['streamed_ms'], SttProviderKey::from($data['provider']))) {
                // One channel: a practice's token streams the microphone alone, whatever the report says.
                return $ledger->recordStreaming($device, [...$data, 'channels' => 1], $practice, $counted);
            }

            return $ledger->recordStreaming($device, [...$data, 'use_case' => SttUseCase::Dictation->value, 'channels' => $this->dictationChannels($device, (int) $data['channels'])], counted: $counted);
        }, attempts: 3);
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
     * Whether [$streamedMs] on [$provider] reported by [$device] counts as [$practice]'s speech, taken from the device's
     * [$grants] still open, oldest first, as much from each as it has left (a stream's report may outlast one token).
     * Never for a deleted practice, or one that stopped (endOf()) more than GRACE_SECONDS ago; never past the practice's
     * own time and ALLOWANCE_SECONDS; never when its cost does not fit what Practice's budget has left. What a next practice
     * that runs already holds for its token is not spent: that token left this speech out (onItsWay()).
     *
     * @param  list<PracticeSpeechGrant>  $grants  the practice's grants, oldest first, locked
     */
    private function claim(Device $device, AssistSession $practice, array $grants, int $streamedMs, SttProviderKey $provider): bool
    {
        $now = now();
        if ($streamedMs > $this->mayStillReport($practice, $grants)) {
            return false;
        }
        $open = array_values(array_filter($grants, fn (PracticeSpeechGrant $g): bool => $g->device_id === $device->id && $g->open_until->gte($now) && $g->left() > 0));
        $takes = [];
        $need = $streamedMs;
        foreach ($open as $grant) {
            $take = min($need, $grant->left());
            $takes[] = [$grant, $take];
            $need -= $take;
            if ($need <= 0) {
                break;
            }
        }
        if ($open === [] || $need > 0) {
            return false;
        }
        $centsLeft = $this->plans->left($practice->workspace_id, $practice->user_id, true, $this->plans->onNow($practice->user_id)->id ?? $practice->id)['cents_left'];
        if ($centsLeft <= 0 || $this->cents($provider, $streamedMs) > $centsLeft) {
            return false;
        }
        foreach ($takes as [$grant, $take]) {
            $grant->forceFill(['used_ms' => $grant->used_ms + $take])->save();
        }

        return true;
    }

    /**
     * US cents the speech of the person's practices before [$practice] may still cost: as much as claim() would still take
     * from their tokens, also when a part is reported already. It is spent, and only its report is missing, so the token
     * of [$practice] leaves it out (RelayToken::block()).
     */
    public function onItsWay(AssistSession $practice): int
    {
        $open = PracticeSpeechGrant::query()->where('user_id', $practice->user_id)->where('assist_session_id', '!=', $practice->id)
            ->where('open_until', '>=', now())->whereColumn('used_ms', '<', 'lifetime_ms')->get();
        $cents = 0.0;
        foreach ($open->groupBy('assist_session_id') as $id => $tokens) {
            $before = AssistSession::query()->withoutGlobalScope(WorkspaceScope::class)->find($id);
            $ms = $before instanceof AssistSession ? $this->mayStillReport($before, PracticeSpeechGrant::query()->where('assist_session_id', $id)->get()->all()) : 0;
            if ($ms > 0) {
                // At the dearest engine it was heard with, and no more than its tokens have left.
                $ms = min($ms, (int) $tokens->sum(fn (PracticeSpeechGrant $token): int => $token->left()));
                $cents += $tokens->max(fn (PracticeSpeechGrant $token): float => $this->cents(SttProviderKey::from($token->provider), $ms));
            }
        }

        return (int) ceil($cents);
    }

    /**
     * Milliseconds of speech a report of [$practice] may still say now: its own time and ALLOWANCE_SECONDS, less what its
     * [$grants] took; -1 once it is deleted, or stopped (endOf()) more than GRACE_SECONDS ago.
     *
     * @param  list<PracticeSpeechGrant>  $grants  all of the practice's
     */
    private function mayStillReport(AssistSession $practice, array $grants): int
    {
        $now = now();
        $end = $this->endOf($practice);
        if ($practice->trashed() || ($end !== null && $end->lt($now->copy()->subSeconds(self::GRACE_SECONDS)))) {
            return -1;
        }
        $own = (int) max(0, $practice->started_at->diffInMilliseconds($end ?? $now)) + self::ALLOWANCE_SECONDS * 1000;

        return max(-1, $own - array_sum(array_map(fn (PracticeSpeechGrant $g): int => $g->used_ms, $grants)));
    }

    /**
     * When [$practice] stopped, for its reports: its end; or, while it is still marked on, when its app's last token ran
     * out ((last_token_at or started_at) + token_ttl_seconds, the rule that ends abandoned sessions) once that has
     * passed; null while it runs.
     */
    private function endOf(AssistSession $practice): ?Carbon
    {
        if ($practice->ended()) {
            return $practice->ended_at ?? now();
        }
        $lapsed = ($practice->last_token_at ?? $practice->started_at)->copy()->addSeconds((int) config('assist.token_ttl_seconds', 900));

        return $lapsed->isPast() ? $lapsed : null;
    }
}
