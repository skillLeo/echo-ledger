<?php

declare(strict_types=1);

namespace App\Services\Usage;

use App\Enums\SttProviderKey;
use App\Enums\SttUseCase;
use App\Exceptions\ApiError;
use App\Models\AssistSession;
use App\Models\Device;
use App\Models\SttGrant;
use App\Models\User;
use App\Services\Assist\AssistPlans;
use App\Services\Health\AlarmKind;
use App\Services\Health\ErrorAlerts;
use App\Services\SettingsRepository;
use App\Services\Workspaces\PlanLimits;
use App\Stt\Data\StreamingGrant;
use App\Support\Brand;
use Illuminate\Database\DeadlockException;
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
 *   per channel, plus SLACK_SECONDS, and never more than longestSession() (since 2.0.0-bz 15 minutes while
 *   streaming.short_grants is on, else 3 hours; sessionSeconds()); the provider ends a session at that length itself
 *   (AssemblyAI; since 2.0.0-by Soniox too, and ElevenLabs while short grants are on, from their keys). A Live Translate key is redeemable at most what its budget leaves, plus
 *   SLACK_SECONDS, and since 2.0.0-cb what the server's limit leaves before AI stops at (translateSeconds(),
 *   translateLeftUsd());
 * - a person with open_max live sessions or more that no report came under yet gets no new one (`429
 *   live_sessions_open`, assertRoom()) until one is reported or runs out. A device's grants of one kind are one session
 *   for the first RETRIES_FREE (a start and a retry that never connected); since 2.0.0-bx each one more counts as one
 *   more, so one device cannot hold many either. An app settles a retry with a 0 ms report;
 * - since 2.0.0-bx a person starts at most so many grants in any hour, across devices (20 on a free plan, 60 on a paid
 *   one, Admin › Settings › Monthly limit), and the owner is told (ErrorAlerts) once someone reaches 80 % of it;
 * - a report counts against the grant it came under (report(): the one it names, else matched by time), and closes no
 *   other. A grant from an app that reports every grant (`reports_all`) with no report by its end is charged (every
 *   five minutes, chargeExpired()) at most CHARGE_CAP_SECONDS on each channel (a Live Translate key: its lifetime, if
 *   shorter), at its price, in the month it was given: such an app reports a run a crash cut short once it starts
 *   again, so a crash costs only what it streamed. A report that comes after the charge bills only what goes beyond it.
 *   The charge can be turned off (Admin › Settings › Monthly limit);
 * - until it is reported or runs out, each open grant counts in the server's monthly limit at its full cost
 *   (inFlightUsd()), so sessions that never report cannot pass it. That charges nobody.
 */
final class SttGrants
{
    public const KIND_CAPTIONS = 'captions';

    public const KIND_DICTATION = 'dictation';

    public const KIND_PRACTICE = 'practice';

    public const KIND_TRANSLATE = 'translate';

    /** How many grants one person may hold with no report yet (Admin › Settings › Monthly limit). */
    public const SETTING = 'streaming.open_grants';

    /**
     * streaming.short_grants (since 2.0.0-bz): whether a grant's session lasts at most MAX_SESSION_SECONDS (on) or
     * LONG_SESSION_SECONDS (off, the default). Off, nothing else changes: the redeem window, grant ids, reports_all and
     * the charge of unreported grants stay as they are.
     */
    public function shortGrants(): bool
    {
        return (bool) $this->settings->get(self::SHORT_SETTING, false);
    }

    /**
     * streaming.require_reports_all (since 2.0.0-ca): while on, a speech or Live Translate key goes only to an app that
     * reports every grant it is given (`reports_all`); an older app is told to update (requireReports). Off, the default:
     * every app gets its key as before. Turned on together with short grants on the day the apps that report every grant
     * are out (docs/runbooks/RELEASE_DAY_COSTS.md).
     */
    public function reportsRequired(): bool
    {
        return (bool) $this->settings->get(self::REPORTS_SETTING, false);
    }

    /**
     * Refuses a key to an app that does not report every grant while reportsRequired() is on: `403 not_allowed`, whose
     * message the desktop apps from before 2.0.0-bx show as it comes (their plain codes) and the phone's say as "not
     * available"; [$feature] names what stops, in the sentence's own words. Nothing is noted or counted.
     */
    public function requireReports(bool $reportsAll, string $feature): void
    {
        if (! $reportsAll && $this->reportsRequired()) {
            LiveTokenAnswers::because(LiveTokenAnswers::REPORTS_ALL);
            throw new ApiError(403, 'not_allowed', 'Update '.Brand::name()." to keep using {$feature}.");
        }
    }

    /** The longest session a grant gives now: MAX_SESSION_SECONDS with short grants on, else LONG_SESSION_SECONDS. */
    public function longestSession(): int
    {
        return $this->shortGrants() ? self::MAX_SESSION_SECONDS : self::LONG_SESSION_SECONDS;
    }

    /** Whether a grant no report came under is charged at its full length (Admin › Settings › Monthly limit). */
    public const CHARGE_SETTING = 'streaming.charge_unreported';

    /** The grants one person may start in any hour, on a free plan and on a paid one (Admin › Settings › Monthly limit). */
    public const HOUR_SETTING_FREE = 'streaming.grants_per_hour_free';

    public const HOUR_SETTING_PAID = 'streaming.grants_per_hour_paid';

    public const DEFAULT_HOUR_FREE = 20;

    public const DEFAULT_HOUR_PAID = 60;

    public const MIN_HOUR = 10;

    public const MAX_HOUR = 500;

    /** The owner is told once someone has started this share of their hourly grants. */
    public const ALERT_SHARE = 0.8;

    /** A device's grants of one kind with no report that count as one session: a start and a retry. */
    public const RETRIES_FREE = 2;

    /** The most a grant with no report is charged, on each channel: a crash must not cost an honest app more. */
    public const CHARGE_CAP_SECONDS = 600;

    public const DEFAULT_OPEN = 6;

    public const MIN_OPEN = 1;

    public const MAX_OPEN = 50;

    /**
     * The longest session of a grant while streaming.short_grants is on (since 2.0.0-by): 15 minutes. The apps move to a
     * new grant at this length, so a client that reports falsely holds a session this long at most.
     */
    public const MAX_SESSION_SECONDS = 900;

    /** The longest session of a grant while streaming.short_grants is off (since 2.0.0-bz; before 2.0.0-by, always): AssemblyAI's 3 hours. */
    public const LONG_SESSION_SECONDS = 10800;

    /**
     * Whether grants end at MAX_SESSION_SECONDS (Admin › Settings › Monthly limit). Off until the apps that move to the
     * next grant without a pause are out: an older app's stream that ends at 15 minutes reconnects after a pause.
     */
    public const SHORT_SETTING = 'streaming.short_grants';

    /**
     * Whether a key goes only to an app that reports every grant (Admin › Settings › Monthly limit). Off until the apps
     * that send `reports_all` are out: an older app would lose its live captions, dictation and Live Translate.
     */
    public const REPORTS_SETTING = 'streaming.require_reports_all';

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
     * streaming.charge_unreported: whether a grant no report came under, from an app that reports every grant, is
     * charged (at most CHARGE_CAP_SECONDS on each channel). On by default since 2.0.0-bx; grants from older apps, which
     * send no report for a session that never connected, are never charged.
     */
    public function chargesUnreported(): bool
    {
        return (bool) $this->settings->get(self::CHARGE_SETTING, true);
    }

    /** The grants [$device]'s person may start in any hour: their workspace's plan free or paid (Admin › Settings). */
    public function perHour(Device $device): int
    {
        $free = app(PlanLimits::class)->plan((int) $device->workspace_id)->costsNothing();
        $value = $this->settings->get($free ? self::HOUR_SETTING_FREE : self::HOUR_SETTING_PAID, $free ? self::DEFAULT_HOUR_FREE : self::DEFAULT_HOUR_PAID);

        return is_numeric($value) ? max(self::MIN_HOUR, min(self::MAX_HOUR, (int) $value)) : ($free ? self::DEFAULT_HOUR_FREE : self::DEFAULT_HOUR_PAID);
    }

    /**
     * `429 live_sessions_open` when [$device]'s person cannot hold one more live session ([$asking]: a grant about to be
     * given for [$kind]; else the grants as kept, checked again after a grant is kept):
     *
     * - started perHour() grants in the last hour, across devices (since 2.0.0-bx). Retry-After until the oldest of them
     *   is an hour old;
     * - or more than openMax() live sessions open: grants with no report yet that have not run out. A device's grants of
     *   one kind are one session for the first RETRIES_FREE (a start and a retry that never connected), and each one more
     *   is another; a removed device's grants count one each, so removing a device frees nothing. Retry-After until the
     *   first of them runs out.
     *
     * Retry-After is 15 seconds to 10 minutes (an hour for the hourly limit).
     */
    public function assertRoom(Device $device, string $kind, bool $asking = true): void
    {
        $hour = SttGrant::query()->where('user_id', $device->user_id)->where('minted_at', '>', now()->subHour());
        $started = (clone $hour)->count();
        if ($started + ($asking ? 1 : 0) > $this->perHour($device)) {
            $oldest = Carbon::parse((clone $hour)->min('minted_at'));
            LiveTokenAnswers::because(LiveTokenAnswers::HOURLY);
            self::refuse(max(15, min(3600, (int) ceil(now()->diffInSeconds($oldest->copy()->addHour())))));
        }
        $groups = SttGrant::query()->where('user_id', $device->user_id)->whereNull('reported_at')->whereNull('charged_at')
            ->where('open_until', '>', now())
            ->groupByRaw('coalesce(device_id, id), kind')
            ->selectRaw('coalesce(device_id, id) as holder, kind, count(*) as grants, min(open_until) as first_until')
            ->limit(1000)->get();
        $sessions = 0;
        $mine = false;
        foreach ($groups as $group) {
            $own = $asking && (string) $group->getAttribute('holder') === (string) $device->id && $group->getAttribute('kind') === $kind;
            $mine = $mine || $own;
            $sessions += 1 + max(0, (int) $group->getAttribute('grants') + ($own ? 1 : 0) - self::RETRIES_FREE);
        }
        if ($asking && ! $mine) {
            $sessions++;
        }
        if ($sessions <= $this->openMax()) {
            return;
        }
        $first = Carbon::parse($groups->min('first_until'));
        LiveTokenAnswers::because(LiveTokenAnswers::OPEN);
        self::refuse(max(15, min(600, (int) ceil(now()->diffInSeconds($first)))));
    }

    /** @return never */
    private static function refuse(int $wait): void
    {
        throw new ApiError(429, 'live_sessions_open', __(self::TOO_MANY), ['retry_after_ms' => $wait * 1000], ['Retry-After' => (string) $wait]);
    }

    /**
     * What the open grants on the whole server may still cost (since 2.0.0-bx): each grant with no report that has not
     * run out, at its full length on each channel and its price. The server's monthly US$ limit counts it (BudgetGuard,
     * sessionSeconds()), so sessions that never report cannot pass the limit. Since 2.0.0-cb the open Live Translate
     * keys too (translateInFlightUsd()); a key's streams end before AI stops at (translateLeftUsd()), so they never
     * take what is kept for transcription.
     */
    public function inFlightUsd(): float
    {
        $total = $this->translateInFlightUsd();
        SttGrant::query()->whereNull('reported_at')->whereNull('charged_at')->where('open_until', '>', now())->where('kind', '!=', self::KIND_TRANSLATE)
            ->groupBy('provider', 'use_case', 'kind')->selectRaw('provider, use_case, kind, sum(length_seconds * channels) as seconds')->get()
            ->each(function (SttGrant $row) use (&$total): void {
                $provider = SttProviderKey::tryFrom((string) $row->getAttribute('provider'));
                if ($provider === null || ! UsageLedger::isBillable($provider)) {
                    return;
                }
                $useCase = $row->getAttribute('kind') === self::KIND_PRACTICE ? SttUseCase::Dictation : (SttUseCase::tryFrom((string) $row->getAttribute('use_case')) ?? SttUseCase::Dictation);
                $total += (int) $row->getAttribute('seconds') / 3600 * $this->settings->priceFor($provider, $useCase);
            });

        return $total;
    }

    /**
     * The open Live Translate keys (since 2.0.0-cb), each in full at the longest its streams may run: a key's stream may
     * start at its last second and run its full length, so from when the key was given to its open_until less
     * GRACE_SECONDS, until a report settles it or it runs out. A key fetched ahead counts as much as the one before.
     */
    public function translateInFlightUsd(): float
    {
        $total = 0.0;
        SttGrant::query()->whereNull('reported_at')->whereNull('charged_at')->where('open_until', '>', now())->where('kind', self::KIND_TRANSLATE)
            ->get(['use_case', 'channels', 'minted_at', 'open_until'])
            ->each(function (SttGrant $key) use (&$total): void {
                $seconds = max(0, $key->open_until->getTimestamp() - self::GRACE_SECONDS - $key->minted_at->getTimestamp());
                $useCase = SttUseCase::tryFrom((string) $key->use_case) ?? SttUseCase::GameTranslate;
                $total += $seconds * max(1, (int) $key->channels) / 3600 * $this->settings->priceFor(SttProviderKey::Soniox, $useCase);
            });

        return $total;
    }

    /**
     * What the server's US$ limit leaves before AI stops at (since 2.0.0-cb), less what is on its way: the final
     * transcripts, the open speech grants and the open Live Translate keys. Null without a US$ limit. A Live Translate
     * key is given only while it is more than nothing, and its streams end within it (translateSeconds()).
     */
    public function translateLeftUsd(): ?float
    {
        $server = app(UsageSummary::class)->toArray();
        if ($server['limit_usd'] === null) {
            return null;
        }

        return $server['limit_usd'] * $this->settings->aiStopPercent() / 100 - $server['cost_usd'] - app(PlanLimits::class)->inFlight(null)['cost_usd'] - $this->inFlightUsd();
    }

    /**
     * How long, on each channel, a speech grant's streaming may last: what is left of the person's minutes ([$practice]:
     * Practice's budget instead) and of the server's monthly limit (minutes and US$), per channel, plus SLACK_SECONDS;
     * at most longestSession(). Both count the final transcripts on their way.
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
        // Since 2.0.0-bx the open grants too, at their full cost (inFlightUsd()).
        if ($server['limit_usd'] !== null) {
            $ahead['cost_usd'] += $this->inFlightUsd();
        }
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

        return self::capped($left, $this->longestSession());
    }

    /**
     * Live Translate's key (since launch, 2.3): how long it is redeemable and how long a stream opened with it may run
     * at most, from what the month's Live Translate budget has left ([$limitUsd]: the budget, or twice it once someone
     * chose to continue past it), plus SLACK_SECONDS. Since 2.0.0-cb also from [$serverLeftUsd], what the server's US$
     * limit leaves before AI stops at (translateLeftUsd()).
     *
     * @return array{key_seconds: int, stream_seconds: int}
     */
    public function translateSeconds(float $usedUsd, ?float $limitUsd, SttUseCase $useCase, ?float $serverLeftUsd = null): array
    {
        $price = $this->settings->priceFor(SttProviderKey::Soniox, $useCase);
        $left = $limitUsd !== null && $price > 0 ? [($limitUsd - $usedUsd) / $price * 3600] : [];
        if ($serverLeftUsd !== null && $price > 0) {
            $left[] = $serverLeftUsd / $price * 3600;
        }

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
     * (a charge is at most CHARGE_CAP_SECONDS of it). A report counts against it for [$openSeconds] (the time to open a
     * socket with it and the longest its streaming may run) and GRACE_SECONDS. [$reportsAll]: the app said it reports
     * every grant (`reports_all`), so this one is charged if no report comes.
     */
    public function note(Device $device, string $kind, string $useCase, string $provider, int $channels, int $lengthSeconds, int $openSeconds, bool $reportsAll = false): SttGrant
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
            'reports_all' => $reportsAll,
            'minted_at' => $now,
            'open_until' => $now->copy()->addSeconds(max(1, $openSeconds) + self::GRACE_SECONDS),
        ]);
        // Checked again once it is kept: two token requests at once from the person's devices may both have passed
        // assertRoom(). Each sees the other's grant here, so they cannot both go past openMax() (the later one, or
        // both, is refused, and its token is never handed out).
        try {
            $this->assertRoom($device, $kind, asking: false);
        } catch (ApiError $e) {
            $grant->delete();

            throw $e;
        }
        $this->watch($device);

        return $grant;
    }

    /**
     * Tells the owner (ErrorAlerts, one mail for the person until it was quiet for a day) when [$device]'s person has started
     * ALERT_SHARE of their hourly grants: one person starting live sessions that fast is worth a look.
     */
    private function watch(Device $device): void
    {
        $limit = $this->perHour($device);
        $started = SttGrant::query()->where('user_id', $device->user_id)->where('minted_at', '>', now()->subHour())->count();
        if ($started < (int) ceil($limit * self::ALERT_SHARE)) {
            return;
        }
        $open = SttGrant::query()->where('user_id', $device->user_id)->whereNull('reported_at')->whereNull('charged_at')->where('open_until', '>', now())->count();
        ErrorAlerts::problem('stt-grants:'.$device->user_id, 'One person is starting many live sessions', [
            "Person #{$device->user_id} started {$started} live sessions in the last hour; the limit is {$limit}.",
            "{$open} of them have no usage report yet.",
            'Look them up in Admin › Customers. Past the limit their apps wait until an hour has passed.',
        ], AlarmKind::ManyStarts, now: false);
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
     * under (one of [$kinds]: the one it names in [$grantId] since 2.0.0-bx, else, in that order, the one given last
     * before its streaming began, else the oldest still open) and returns how much of [$countedMs] (what StreamingGrants
     * let count) is billed: all of it, or, under a grant that was charged already, what goes beyond the charge. Since
     * 2.0.0-bx it closes no other grant: an app settles each grant it never used with a 0 ms report naming it. A Live
     * Translate report also marks the next key the phone fetched while it streamed (at most one), which no socket may
     * have used. A report under no grant is billed as before.
     *
     * @param  list<string>  $kinds
     */
    public function report(Device $device, array $kinds, string $provider, int $streamedMs, int $countedMs, Carbon $endedAt, ?string $grantId = null): int
    {
        try {
            return DB::transaction(function () use ($device, $kinds, $provider, $streamedMs, $countedMs, $endedAt, $grantId): int {
                $start = $endedAt->copy()->subMilliseconds(max(0, $streamedMs));
                // All the kinds' grants in one query, locked in the index's order whatever order [$kinds] names them
                // in: a dictation report and a practice's report at once never wait on each other.
                $all = SttGrant::query()->where('device_id', $device->id)->whereIn('kind', $kinds)
                    ->where('minted_at', '>=', now()->subHours(StreamingGrants::WINDOW_HOURS))->orderBy('kind')->orderBy('minted_at')->lockForUpdate()->get();
                $named = $grantId !== null ? $all->first(fn (SttGrant $g): bool => $g->id === $grantId && $g->provider === $provider) : null;
                foreach ($named !== null ? [$named->kind] : $kinds as $kind) {
                    $grants = $all->filter(fn (SttGrant $g): bool => $g->kind === $kind)->sortBy([['minted_at', 'asc'], ['id', 'asc']])->values();
                    $grant = $named ?? $this->underWhich($grants->filter(fn (SttGrant $g): bool => $g->provider === $provider)->values(), $start);
                    if ($grant === null) {
                        continue;
                    }
                    $prepaid = $grant->charged_at !== null ? max(0, $grant->charged_ms - $grant->reported_ms) : 0;
                    $grant->forceFill(['reported_at' => $grant->reported_at ?? now(), 'reported_ms' => $grant->reported_ms + max(0, $streamedMs)])->save();
                    if ($kind === self::KIND_TRANSLATE) {
                        $grants->filter(fn (SttGrant $g): bool => $g->id !== $grant->id && $g->unsettled() && $g->provider === $provider
                            && $g->minted_at->betweenIncluded($start, $endedAt->copy()->addSeconds(self::SKEW_SECONDS)))
                            ->first()?->forceFill(['reported_at' => now()])->save();
                    }

                    return $prepaid > 0 ? min($countedMs, max(0, $streamedMs - $prepaid)) : $countedMs;
                }

                return $countedMs;
            });
        } catch (DeadlockException $e) {
            throw $e; // The transaction around this one is undone: whoever began it runs it again.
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
     * Charges every grant that ran out CHARGE_AFTER_SECONDS ago with no report under it, from an app that reports every
     * grant: at most CHARGE_CAP_SECONDS (its full length when shorter) on each channel, priced as its use case, in the
     * month it was given (UsageLedger::recordGrantCharge). Each once. Older apps' grants, and all of them while the charge
     * is turned off, are closed with nothing on them, so turning it on again never charges old ones. Returns how many
     * were charged.
     */
    public function chargeExpired(): int
    {
        $charge = $this->chargesUnreported();
        $charged = 0;
        SttGrant::query()->whereNull('reported_at')->whereNull('charged_at')->where('open_until', '<', now()->subSeconds(self::CHARGE_AFTER_SECONDS))
            ->orderBy('open_until')->limit(self::CHARGE_BATCH)->pluck('user_id', 'id')
            ->each(function (int $userId, string $id) use ($charge, &$charged): void {
                $row = null;
                $grant = DB::transaction(function () use ($userId, $id, $charge, &$charged, &$row): ?SttGrant {
                    // The person before the grant, as PracticeSpeech::report: a charge and a late report never wait on each other.
                    User::query()->whereKey($userId)->lockForUpdate()->value('id');
                    $grant = SttGrant::query()->lockForUpdate()->find($id);
                    if (! $grant instanceof SttGrant || ! $grant->unsettled()) {
                        return null;
                    }
                    $seconds = $charge && $grant->reports_all ? min(self::CHARGE_CAP_SECONDS, $grant->length_seconds) : 0;
                    if ($seconds > 0) {
                        $row = $this->ledger->recordGrantCharge($grant, $seconds);
                        $charged++;
                    }
                    $grant->forceFill(['charged_at' => now(), 'charged_ms' => $seconds * 1000])->save();

                    return $grant;
                });
                // What its recording's lines had shown already is not counted twice.
                if ($grant instanceof SttGrant) {
                    app(CaptionTime::class)->checkCharge($grant, $row);
                }
            });

        return $charged;
    }
}
