<?php

declare(strict_types=1);

namespace App\Services\Usage;

use App\Enums\SttProviderKey;
use App\Enums\SttUseCase;
use App\Exceptions\ApiError;
use App\Models\AssistSession;
use App\Models\Device;
use App\Models\SttGrant;
use App\Services\Assist\AssistPlans;
use App\Services\SettingsRepository;
use App\Services\Workspaces\PlanLimits;
use App\Stt\Data\StreamingGrant;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * The streaming grants the server gives (since launch, 2.3; docs/API.md "Streaming grants"). A speech token's streaming
 * is billed from what the device reports (`POST /api/usage`), so each grant on a paid engine is kept (SttGrant) and
 * held to what the person has left:
 *
 * - its streaming lasts at most what the person's minutes (or Practice's budget) and the server's monthly limit leave,
 *   per channel, plus SLACK_SECONDS, and never more than MAX_SESSION_SECONDS (sessionSeconds()); AssemblyAI ends a
 *   session at that length itself. A Live Translate key is redeemable at most what its budget leaves, plus
 *   SLACK_SECONDS (translateSeconds());
 * - a person with open_max live sessions or more that no report came under yet (one per device and kind) gets no new
 *   one (`429 live_sessions_open`, assertRoom()) until one is reported or runs out;
 * - a report counts against the grant it came under (report()), and closes the device's older grants of that kind no
 *   report came under: an app streams one session of a kind at a time, so those were never used. A grant no report
 *   came under by its end is charged at its full length (chargeExpired(), every five minutes): its session on each
 *   channel (a Live Translate key: its lifetime), at its price, in the month it was given. A report that comes after
 *   the charge bills only what goes beyond it. The charge can be turned off (Admin › Settings › Monthly limit).
 */
final class SttGrants
{
    public const KIND_CAPTIONS = 'captions';

    public const KIND_DICTATION = 'dictation';

    public const KIND_PRACTICE = 'practice';

    public const KIND_TRANSLATE = 'translate';

    /** How many grants one person may hold with no report yet (Admin › Settings › Monthly limit). */
    public const SETTING = 'streaming.open_grants';

    /** Whether a grant no report came under is charged at its full length (Admin › Settings › Monthly limit). */
    public const CHARGE_SETTING = 'streaming.charge_unreported';

    public const DEFAULT_OPEN = 6;

    public const MIN_OPEN = 1;

    public const MAX_OPEN = 50;

    /** The longest live session a grant gives (AssemblyAI's own longest, 3 hours). */
    public const MAX_SESSION_SECONDS = 10800;

    /** Soniox's longest stream (300 minutes): how long a stream opened with a Live Translate key may run. */
    public const TRANSLATE_STREAM_SECONDS = 18000;

    /** Live Translate's key is redeemable at most this long (the phone asks for the next one before it runs out). */
    public const TRANSLATE_KEY_SECONDS = 600;

    /** Added to what is left, so a sentence is not cut off at the last second. */
    public const SLACK_SECONDS = 300;

    /** A grant's report counts this long after its streaming can have ended (the last socket's report comes after). */
    public const GRACE_SECONDS = 300;

    /** How long past a grant's end its charge waits for a report still queued on a device that was offline. */
    public const CHARGE_AFTER_SECONDS = 1800;

    /** A device's clock may be this far off when its report's start is matched to a grant. */
    public const SKEW_SECONDS = 120;

    /** Grants charged in one run of the sweep; the next run, five minutes later, takes the rest. */
    public const CHARGE_BATCH = 500;

    /** What a start past openMax() says (the desktop asks again after Retry-After; the phone shows its own words). */
    public const TOO_MANY = 'Too many live sessions are open on your account. Stop captions or dictation on your other devices, then try again in a few minutes.';

    /** What a charge's usage row names as its model: the session's own report never came. */
    public const CHARGE_MODEL = 'unreported session';

    public function __construct(private readonly SettingsRepository $settings, private readonly UsageLedger $ledger) {}

    /** streaming.open_grants: grants one person may hold with no report yet. */
    public function openMax(): int
    {
        $value = $this->settings->get(self::SETTING, self::DEFAULT_OPEN);

        return is_numeric($value) ? max(self::MIN_OPEN, min(self::MAX_OPEN, (int) $value)) : self::DEFAULT_OPEN;
    }

    /**
     * streaming.charge_unreported: whether a grant no report came under is charged at its full length. Off by default:
     * today's apps send no report for a session that never connected, which would count up to 3 hours of minutes.
     */
    public function chargesUnreported(): bool
    {
        return (bool) $this->settings->get(self::CHARGE_SETTING, false);
    }

    /**
     * `429 live_sessions_open` while [$device]'s person has openMax() live sessions or more open elsewhere: grants with no
     * report yet that have not run out, counted once per device and kind (an app streams one session of a kind at a
     * time, so a device's retries that never connected are one session, and never lock it out). The asking device's own
     * [$kind] is not counted: its grant adds no session. Retry-After until the first of them runs out (15 seconds to 10
     * minutes).
     */
    public function assertRoom(Device $device, string $kind): void
    {
        $open = SttGrant::query()->where('user_id', $device->user_id)->whereNull('reported_at')->whereNull('charged_at')
            ->where('open_until', '>', now())
            ->where(fn ($q) => $q->whereNull('device_id')->orWhere('device_id', '!=', $device->id)->orWhere('kind', '!=', $kind))
            // A removed device's grants (device_id null) count one each, so removing a device frees nothing.
            ->groupByRaw('coalesce(device_id, id), kind')->selectRaw('max(open_until) as last_open_until')
            ->orderBy('last_open_until')->limit(self::MAX_OPEN + 1)->pluck('last_open_until');
        if ($open->count() < $this->openMax()) {
            return;
        }
        $first = Carbon::parse($open->first());
        $wait = max(15, min(600, (int) ceil(now()->diffInSeconds($first))));

        throw new ApiError(429, 'live_sessions_open', __(self::TOO_MANY), ['retry_after_ms' => $wait * 1000], ['Retry-After' => (string) $wait]);
    }

    /**
     * How long, on each channel, a speech grant's streaming may last: what is left of the person's minutes ([$practice]:
     * Practice's budget instead) and of the server's monthly limit (minutes and US$), per channel, plus SLACK_SECONDS;
     * at most MAX_SESSION_SECONDS. Both count the final transcripts on their way.
     */
    public function sessionSeconds(Device $device, string $kind, SttProviderKey $provider, int $channels, ?AssistSession $practice = null): int
    {
        $channels = max(1, $channels);
        $useCase = $kind === self::KIND_CAPTIONS ? SttUseCase::LiveCaptions : SttUseCase::Dictation;
        $price = UsageLedger::isBillable($provider) ? $this->settings->priceFor($provider, $useCase) : 0.0;
        $left = [];
        $server = app(UsageSummary::class)->toArray();
        // Since 2.0.0-bh less the final transcripts on their way, as the plan's minutes below.
        $ahead = $server['limit_minutes'] !== null || $server['limit_usd'] !== null ? app(PlanLimits::class)->inFlight(null) : ['minutes' => 0, 'cost_usd' => 0.0];
        // A practice's speech has no billed minutes (its cost counts in the server's spend).
        if ($server['limit_minutes'] !== null && $practice === null) {
            $left[] = ($server['limit_minutes'] - $server['minutes'] - $ahead['minutes']) * 60 / $channels;
        }
        if ($server['limit_usd'] !== null && $price > 0) {
            $left[] = ($server['limit_usd'] - $server['cost_usd'] - $ahead['cost_usd']) / $price * 3600 / $channels;
        }
        if ($practice !== null) {
            if ($price > 0) {
                $cents = app(AssistPlans::class)->left($practice->workspace_id, $practice->user_id, true, $practice->id)['cents_left'];
                $left[] = $cents / 100 / $price * 3600;
            }
        } else {
            $minutes = app(PlanLimits::class)->minutesLeft($device->workspace_id, $device->user_id);
            if ($minutes !== null) {
                $left[] = $minutes * 60 / $channels;
            }
        }

        return self::capped($left, self::MAX_SESSION_SECONDS);
    }

    /**
     * Live Translate's key (since launch, 2.3): how long it is redeemable and how long a stream opened with it may run
     * at most, from what the month's Live Translate budget has left ([$limitUsd]: the budget, or twice it once someone
     * chose to continue past it), plus SLACK_SECONDS.
     *
     * @return array{key_seconds: int, stream_seconds: int}
     */
    public function translateSeconds(float $usedUsd, ?float $limitUsd, SttUseCase $useCase): array
    {
        $price = $this->settings->priceFor(SttProviderKey::Soniox, $useCase);
        $left = $limitUsd !== null && $price > 0 ? [($limitUsd - $usedUsd) / $price * 3600] : [];

        return ['key_seconds' => self::capped($left, self::TRANSLATE_KEY_SECONDS), 'stream_seconds' => self::capped($left, self::TRANSLATE_STREAM_SECONDS)];
    }

    /**
     * What is left (seconds, the least of [$left]) plus SLACK_SECONDS, at most [$max]; [$max] when nothing limits it.
     *
     * @param  list<float|int>  $left
     */
    private static function capped(array $left, int $max): int
    {
        if ($left === []) {
            return $max;
        }

        return max(self::SLACK_SECONDS, min($max, (int) floor(max(0.0, (float) min($left))) + self::SLACK_SECONDS));
    }

    /**
     * Keeps the grant just given to [$device]: [$kind] (captions, dictation, practice or translate), the usage ledger's
     * [$useCase] a charge is written as, its engine and channels, and [$lengthSeconds], its full length on each channel
     * (what it is charged at when no report comes). A report counts against it for [$openSeconds] (the time to open a
     * socket with it and the longest its streaming may run) and GRACE_SECONDS.
     */
    public function note(Device $device, string $kind, string $useCase, string $provider, int $channels, int $lengthSeconds, int $openSeconds): SttGrant
    {
        $now = now();
        $grant = SttGrant::query()->create([
            'user_id' => $device->user_id,
            'workspace_id' => $device->workspace_id,
            'device_id' => $device->id,
            'kind' => $kind,
            'use_case' => $useCase,
            'provider' => $provider,
            'channels' => max(1, min(2, $channels)),
            'length_seconds' => max(1, $lengthSeconds),
            'minted_at' => $now,
            'open_until' => $now->copy()->addSeconds(max(1, $openSeconds) + self::GRACE_SECONDS),
        ]);
        // Checked again once it is kept: two token requests at once from the person's devices may both have passed
        // assertRoom(). Each sees the other's grant here, so they cannot both go past openMax() (the later one, or
        // both, is refused, and its token is never handed out).
        try {
            $this->assertRoom($device, $kind);
        } catch (ApiError $e) {
            $grant->delete();

            throw $e;
        }

        return $grant;
    }

    /**
     * A speech grant's own lengths: how long its sockets may open (its redeem time) and the longest session it names, at
     * most [$fallbackSeconds] (what the person has left), which is also the length of a grant that names none.
     *
     * @return array{redeem_seconds: int, session_seconds: int}
     */
    public static function lengthsOf(StreamingGrant $grant, int $fallbackSeconds): array
    {
        $longest = array_values(array_filter(array_map(fn (array $g): mixed => $g['max_session_seconds'] ?? null, $grant->grants), 'is_int'));
        $redeem = $grant->expiresAt !== null ? max(0, (int) ceil(now()->diffInSeconds($grant->expiresAt))) : 0;

        return ['redeem_seconds' => $redeem, 'session_seconds' => $longest === [] ? $fallbackSeconds : min($fallbackSeconds, max($longest))];
    }

    /**
     * A report of [$streamedMs] (each channel) on [$provider] from [$device], ended at [$endedAt]: marks the grant it came
     * under (one of [$kinds] in that order: the one given last before its streaming began, else the oldest still open)
     * and returns how much of [$countedMs] (what StreamingGrants let count) is billed: all of it, or, under a grant that
     * was charged already, what goes beyond the charge. The device's older grants of that kind no report came under are
     * closed with nothing on them (never used: an app streams one session of a kind at a time), on any engine. A Live
     * Translate report also marks the next key the phone fetched while it streamed (at most one), which no socket may
     * have used. A report under no grant is billed as before.
     *
     * @param  list<string>  $kinds
     */
    public function report(Device $device, array $kinds, string $provider, int $streamedMs, int $countedMs, Carbon $endedAt): int
    {
        try {
            return DB::transaction(function () use ($device, $kinds, $provider, $streamedMs, $countedMs, $endedAt): int {
                $start = $endedAt->copy()->subMilliseconds(max(0, $streamedMs));
                // All the kinds' grants in one query, locked in the index's order whatever order [$kinds] names them
                // in: a dictation report and a practice's report at once never wait on each other.
                $all = SttGrant::query()->where('device_id', $device->id)->whereIn('kind', $kinds)
                    ->where('minted_at', '>=', now()->subHours(StreamingGrants::WINDOW_HOURS))->orderBy('kind')->orderBy('minted_at')->lockForUpdate()->get();
                foreach ($kinds as $kind) {
                    $grants = $all->filter(fn (SttGrant $g): bool => $g->kind === $kind)->sortBy([['minted_at', 'asc'], ['id', 'asc']])->values();
                    $grant = $this->underWhich($grants->filter(fn (SttGrant $g): bool => $g->provider === $provider)->values(), $start);
                    if ($grant === null) {
                        continue;
                    }
                    $prepaid = $grant->charged_at !== null ? max(0, $grant->charged_ms - $grant->reported_ms) : 0;
                    $grant->forceFill(['reported_at' => $grant->reported_at ?? now(), 'reported_ms' => $grant->reported_ms + max(0, $streamedMs)])->save();
                    $grants->filter(fn (SttGrant $g): bool => $g->id !== $grant->id && $g->unsettled() && $g->minted_at->lt($grant->minted_at))
                        ->each(fn (SttGrant $g): bool => $g->forceFill(['reported_at' => now()])->save());
                    if ($kind === self::KIND_TRANSLATE) {
                        $grants->filter(fn (SttGrant $g): bool => $g->id !== $grant->id && $g->unsettled() && $g->provider === $provider
                            && $g->minted_at->betweenIncluded($start, $endedAt->copy()->addSeconds(self::SKEW_SECONDS)))
                            ->first()?->forceFill(['reported_at' => now()])->save();
                    }

                    return $prepaid > 0 ? min($countedMs, max(0, $streamedMs - $prepaid)) : $countedMs;
                }

                return $countedMs;
            });
        } catch (Throwable $e) {
            // The report is stored whatever happens here: the spend happened.
            Log::warning('Streaming grant not matched to its report', ['device' => $device->id, 'error' => $e::class]);

            return $countedMs;
        }
    }

    /**
     * The grant a report that began at [$start] came under: of all of [$grants] (oldest first), reported or charged ones
     * included, the one given last before its start whose streaming could still have begun then (SKEW_SECONDS either
     * side for the device's clock), so a report that comes after its grant was charged finds that grant, never a newer
     * one. Else the oldest no report came under yet; else one charged already with charged time no report took yet.
     *
     * @param  Collection<int, SttGrant>  $grants
     */
    private function underWhich(Collection $grants, Carbon $start): ?SttGrant
    {
        $earliest = $start->copy()->subSeconds(self::SKEW_SECONDS);
        $latest = $start->copy()->addSeconds(self::SKEW_SECONDS);

        return $grants->filter(fn (SttGrant $g): bool => $g->minted_at->lte($latest) && $g->open_until->gte($earliest))->last()
            ?? $grants->first(fn (SttGrant $g): bool => $g->unsettled())
            ?? $grants->first(fn (SttGrant $g): bool => $g->charged_at !== null && $g->charged_ms > $g->reported_ms);
    }

    /**
     * Charges every grant that ran out CHARGE_AFTER_SECONDS ago with no report under it, at its full length: on each
     * channel, priced as its use case, in the month it was given (UsageLedger::recordGrantCharge). Each once. With the
     * charge turned off they are closed with nothing on them, so turning it on again never charges old ones. Returns
     * how many were charged.
     */
    public function chargeExpired(): int
    {
        $charge = $this->chargesUnreported();
        $charged = 0;
        SttGrant::query()->whereNull('reported_at')->whereNull('charged_at')->where('open_until', '<', now()->subSeconds(self::CHARGE_AFTER_SECONDS))
            ->orderBy('open_until')->limit(self::CHARGE_BATCH)->pluck('id')
            ->each(function (string $id) use ($charge, &$charged): void {
                DB::transaction(function () use ($id, $charge, &$charged): void {
                    $grant = SttGrant::query()->lockForUpdate()->find($id);
                    if (! $grant instanceof SttGrant || ! $grant->unsettled()) {
                        return;
                    }
                    if ($charge) {
                        $this->ledger->recordGrantCharge($grant);
                        $charged++;
                    }
                    $grant->forceFill(['charged_at' => now(), 'charged_ms' => $charge ? $grant->length_seconds * 1000 : 0])->save();
                });
            });

        return $charged;
    }
}
