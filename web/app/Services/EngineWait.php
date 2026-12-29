<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\SessionStatus;
use App\Enums\SttProviderKey;
use App\Enums\TranscriptErrorCode;
use App\Enums\TranscriptKind;
use App\Enums\TranscriptStatus;
use App\Jobs\TranscribeFinalJob;
use App\Models\CaptureSession;
use App\Models\Transcript;
use App\Services\Health\AlarmKind;
use App\Services\Health\ErrorAlerts;
use App\Services\Workspaces\PlanLimits;
use App\Stt\LanguageRouter;
use Carbon\CarbonInterface;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Since v1.5: Urdu or mixed speech never falls back to a weaker engine. The final transcript of an Urdu or Auto
 * recording (routing key `ur` or `auto`) whose engine failed for a reason that passes by itself (rate limited, a 5xx,
 * unreachable, timed out, interrupted) waits for that engine: it stays pending and the same engine is tried again
 * after 2, 4, 8, 16 and then every 30 minutes (sooner or later when the provider sends Retry-After), until
 * `routing.urdu_wait_hours` (6) have passed since the first failure. Then the next engine of the routing table takes
 * it as a backup (`meta.route.backup`, reason `waited`); an engine that refuses the recording hands it on at once
 * (reason `rejected`, EngineFallbackJob). English, Arabic and the other languages keep the immediate fallback. So does an
 * engine that hangs: one that took the sound and did not answer within its time limit (App\Stt\EngineLimits) is not waited for.
 *
 * Pacing (Groq's limits, any language and kind): an engine with no room right now is tried again when it has room.
 * That is never a failure; for Urdu and Auto it counts towards the same wait.
 *
 * No room for long: a final transcript does not wait for hours while another engine is free. When its engine names a time
 * that is later than it may wait (NO_ROOM_AFTER_MINUTES for all its waits there together; Urdu and Auto: the hours above),
 * the next free engine of its language's own list takes it at once ([next]). When none is, it waits there as before:
 * `meta.route.room` keeps the engine and its time meanwhile, and one that was only busy is asked again before ([goBack]).
 *
 * A person who waits for a page about their call does not wait for hours ([hurry]): `meta.route.most_minutes` is then the
 * whole wait of that one transcript.
 *
 * While a transcript waits, `meta.route.retry_at` / `retry_reason` say when and why; the scheduled run carries that
 * time, so a run queued by anyone else before it (stt:reconcile, a repeated upload) does nothing.
 */
final class EngineWait
{
    /** Minutes before each retry after a failure; the last one repeats. */
    public const BACKOFF_MINUTES = [2, 4, 8, 16, 30];

    public const DEFAULT_HOURS = 6;

    public const MAX_HOURS = 72;

    /** From here on a wait is long enough for another engine to recover ([onceMore]). */
    private const REAL_WAIT_SECONDS = 60;

    /** The shortest wait, whatever Retry-After says. */
    public const MIN_SECONDS = 5;

    /** A scheduled run this late was lost from the queue: stt:reconcile queues it again. */
    public const LOST_AFTER_MINUTES = 10;

    /** A transcript that waits for room this long is a problem of the server (ErrorAlerts), and goes to another engine if one is free. */
    public const NO_ROOM_AFTER_MINUTES = 15;

    /** Why a transcript waits (docs/API.md `retry_reason`). */
    public const RATE_LIMITED = 'rate_limited';

    public const UNAVAILABLE = 'unavailable';

    /** Why a backup engine wrote it (docs/API.md `backup_reason`). */
    public const WAITED = 'waited';

    public const REJECTED = 'rejected';

    public function __construct(private readonly SettingsRepository $settings) {}

    /** Urdu or mixed speech: the transcript's language routes as Urdu or Auto. */
    public static function forUrdu(Transcript $transcript): bool
    {
        return in_array(LanguageRouter::routeKey($transcript->language), ['ur', LanguageRouter::AUTO], true);
    }

    /** How long an Urdu or Auto recording waits for its engine (Settings → Engine per language). */
    public function hours(): float
    {
        return self::clampHours($this->settings->get('routing.urdu_wait_hours', self::DEFAULT_HOURS));
    }

    /** A wait setting as hours: 0 to 72 in half hours, the default when it is not a number. */
    public static function clampHours(mixed $value): float
    {
        return is_numeric($value) ? max(0.0, min((float) self::MAX_HOURS, round((float) $value * 2) / 2)) : (float) self::DEFAULT_HOURS;
    }

    /**
     * Whether a failure may pass by itself, and how: `rate_limited` (a 429, or the provider's words say rate limit,
     * quota or too many requests), `unavailable` (a 5xx, unreachable, timed out, interrupted) or null (the engine
     * refused this recording, or is not set up).
     */
    public static function transient(?TranscriptErrorCode $code, string $error): ?string
    {
        return match ($code) {
            TranscriptErrorCode::ProviderUnreachable, TranscriptErrorCode::ProviderTimeout, TranscriptErrorCode::Interrupted => self::UNAVAILABLE,
            TranscriptErrorCode::ProviderRejected => self::fromWords($error),
            default => null,
        };
    }

    /** The same for a refused HTTP request: its status first, then the provider's words. */
    public static function fromResponse(Response $response, string $reason): ?string
    {
        return match (true) {
            $response->status() === 429 => self::RATE_LIMITED,
            $response->status() === 408, $response->serverError() => self::UNAVAILABLE,
            default => self::fromWords($reason),
        };
    }

    private static function fromWords(string $error): ?string
    {
        if (preg_match('/rate[ _-]?limit|too many requests|quota|resource[ _]exhausted|\bHTTP 429\b/i', $error) === 1) {
            return self::RATE_LIMITED;
        }

        return preg_match('/\bHTTP (5\d\d|408)\b|overloaded|temporarily unavailable|service unavailable|bad gateway|gateway time-?out|internal server error/i', $error) === 1
            ? self::UNAVAILABLE : null;
    }

    /** Seconds the provider asks to wait (Retry-After: seconds or an HTTP date), or null when it does not say. */
    public static function retryAfter(?Response $response): ?int
    {
        $value = trim((string) $response?->header('Retry-After'));
        if ($value === '') {
            return null;
        }
        if (is_numeric($value)) {
            return max(0, (int) ceil((float) $value));
        }
        try {
            return max(0, (int) ceil(now()->diffInSeconds(Carbon::parse($value), false)));
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * Holds a final transcript of an Urdu or Auto recording whose engine failed for [$reason]: back to pending, the
     * same engine again later. False when it does not wait (another language, a recording in the bin, the wait is over, or
     * the engine names a time after it and another one is free): the caller fails it and the next engine takes it.
     */
    public function hold(Transcript $transcript, string $reason, ?int $retryAfter = null): bool
    {
        if ($transcript->kind !== TranscriptKind::Final || ! self::forUrdu($transcript) || self::binned($transcript)) {
            return false;
        }
        $route = self::route($transcript);
        $since = self::since($route) ?? now();
        $deadline = $this->deadline($since, $route);
        if (! now()->lt($deadline)) {
            return false;
        }
        $waits = (int) ($route['waits'] ?? 0);
        $at = $retryAfter !== null ? now()->addSeconds(max(self::MIN_SECONDS, $retryAfter)) : now()->addMinutes(self::backoff($waits));
        $route['wait_started_at'] = $since->toAtomString();
        if ($retryAfter !== null && $at->gt($deadline)) {
            if ($this->leaves($transcript, $route, $at)) {
                return false;
            }
            [$at, $route] = self::askAgain($at, $route);
        }
        $this->schedule($transcript, self::earlier($at, $deadline), $reason, [...$route, 'waits' => $waits + 1]);

        return true;
    }

    /**
     * Pacing (Groq's limits, App\Stt\GroqPacer): the engine has no room for this request for [$seconds]. Any transcript
     * waits for it, without a failure and on the same engine; an Urdu or Auto final one only within its wait. False
     * when that wait is over, when a final one would wait too long while another engine is free, or when the recording is in
     * the bin: the caller fails it without another wait.
     */
    public function pace(Transcript $transcript, int $seconds): bool
    {
        if (self::binned($transcript)) {
            return false;
        }
        $route = self::route($transcript);
        $seconds = max(self::MIN_SECONDS, $seconds);
        $at = now()->addSeconds($seconds);
        if ($transcript->kind === TranscriptKind::Final) {
            // A few minutes are the engine's normal pace. Longer, also in several waits, is no room, and the owner's to know.
            $route['paced_seconds'] = (int) ($route['paced_seconds'] ?? 0) + $seconds;
            $noRoom = $route['paced_seconds'] > self::NO_ROOM_AFTER_MINUTES * 60;
            $tooLong = $noRoom;
            $deadline = null;
            if (self::forUrdu($transcript)) {
                $since = self::since($route) ?? now();
                $deadline = $this->deadline($since, $route);
                if (! now()->lt($deadline)) {
                    return false;
                }
                $route['wait_started_at'] = $since->toAtomString();
                $noRoom = $noRoom || $since->lte(now()->subMinutes(self::NO_ROOM_AFTER_MINUTES));
                $tooLong = $at->gt($deadline);
            }
            if ($tooLong) {
                if ($this->leaves($transcript, $route, $at)) {
                    return false;
                }
                [$at, $route] = self::askAgain($at, $route);
            }
            $engine = $transcript->providerKey();
            if ($noRoom && $engine !== null && ! self::ownKey($transcript)) {
                ErrorAlerts::company($engine->value, AlarmKind::NoRoom, "A transcript waits for room, the engine names {$seconds} s.");
            }
            $at = $deadline !== null ? self::earlier($at, $deadline) : $at;
        }
        $this->schedule($transcript, $at, self::RATE_LIMITED, $route);

        return true;
    }

    /**
     * The first engine that is free for this recording: on its language's list ([listed]), allowed by what is left of the
     * month, and not asked yet (`meta.route.tried`).
     *
     * @param  array<string, mixed>  $route
     */
    public function next(Transcript $transcript, array $route): ?SttProviderKey
    {
        $session = $transcript->captureSession()->first();
        if ($session === null) {
            return null;
        }
        $asked = [$transcript->provider, ...array_column(self::tried($route), 'engine')];
        foreach (self::listed(app(LanguageRouter::class), $transcript, $session) as $engine) {
            if (! in_array($engine->value, $asked, true) && app(PlanLimits::class)->refusesFinal($transcript, $session, $engine) === null) {
                return $engine;
            }
        }

        return null;
    }

    /**
     * The engines that may write this recording after the first one, in their order: the console's list for its language,
     * each with a key and allowed by the plan. A recording is never sent to an engine that the list does not name.
     *
     * @return list<SttProviderKey>
     */
    public static function listed(LanguageRouter $router, Transcript $transcript, CaptureSession $session): array
    {
        $language = $router->languageFor($session, $transcript->language);
        $list = $router->routes('routing.final', LanguageRouter::DEFAULT_FINAL_ROUTES)[LanguageRouter::routeKey($language)] ?? [];

        return array_values(array_filter($router->candidates($language, $session), fn (SttProviderKey $e): bool => in_array($e->value, $list, true)));
    }

    /**
     * No engine after the one that had no room (`meta.route.room`) wrote it: the recording goes back there and waits for its
     * time, as if it had never left. False when it did not come from one, or its own wait is over: then it has failed.
     *
     * @param  array<string, mixed>  $route  with every engine in `tried`
     */
    public function goBack(Transcript $transcript, array $route): bool
    {
        $room = is_array($route['room'] ?? null) ? $route['room'] : [];
        $engine = SttProviderKey::tryFrom((string) ($room['engine'] ?? ''));
        $at = self::parse($room['at'] ?? null);
        if ($engine === null || $at === null || self::binned($transcript)) {
            return false;
        }
        $route['tried'] = array_values(array_filter(self::tried($route), fn (array $t): bool => ($t['engine'] ?? null) !== $engine->value));
        [$at, $route] = self::askAgain($at, $route);
        if (self::forUrdu($transcript)) {
            $deadline = $this->deadline(self::since($route) ?? now(), $route);
            if (! now()->lt($deadline)) {
                return false;
            }
            $at = self::earlier($at, $deadline);
        }
        $at = $at->isPast() ? now() : $at;
        $first = ($route['wanted'] ?? null) === $engine->value;
        unset($route['room']);
        if ($first) {
            unset($route['backup'], $route['backup_reason']);
        }
        $this->schedule($transcript, $at, self::RATE_LIMITED, [...$route, 'used' => $engine->value, 'fallback' => ! $first], $engine, self::parse($room['left_at'] ?? null));

        return true;
    }

    /**
     * Nobody is left for a recording that waited a minute or more. An engine that failed before that wait for a reason that
     * passes by itself (it hung, say) may work by now: the first one of the list is asked once more before the recording fails.
     * Null when there is none. An engine with a second try in the list has had this chance, whatever the time is, so the
     * recording never goes round; one that named a time for its room ([$room]) is left out until then.
     *
     * @param  list<array<string, mixed>>  $tried
     */
    public static function onceMore(LanguageRouter $router, Transcript $transcript, CaptureSession $session, array $tried, mixed $room = null): ?SttProviderKey
    {
        $full = is_array($room) && self::parse($room['at'] ?? null)?->isFuture() === true ? $room['engine'] ?? null : null;
        foreach (self::listed($router, $transcript, $session) as $engine) {
            $tries = array_values(array_filter($tried, fn (array $t): bool => ($t['engine'] ?? null) === $engine->value));
            if ($engine->value !== $full && count($tries) === 1 && isset($tries[0]['transient'], $tries[0]['before_wait'])) {
                return $engine;
            }
        }

        return null;
    }

    /**
     * The engine has no room until [$at], longer than the recording may wait: whether it leaves for another one now. The
     * second run of a recording on Auto leaves for its first text (TranscriptStore::restoreFirst); one made with the
     * person's own key stays with it. Where it left is noted on [$transcript] and not saved here: TranscriptStore::fail
     * stores it under the row's lock, or nothing when somebody else went on with the transcript.
     *
     * @param  array<string, mixed>  $route
     */
    private function leaves(Transcript $transcript, array $route, CarbonInterface $at): bool
    {
        $forFirst = isset(($transcript->meta ?? [])['first_result']) && ! TranscriptStore::asksOthersFirst($transcript);
        if (self::ownKey($transcript) || (! $forFirst && $this->next($transcript, $route) === null)) {
            return false;
        }
        $route['room'] = ['engine' => $transcript->provider, 'at' => $at->copy()->utc()->toAtomString(), 'left_at' => now()->utc()->toAtomString()];
        $transcript->forceFill(['meta' => [...($transcript->meta ?? []), 'route' => $route]]);

        return true;
    }

    /**
     * Every engine has had the recording, and it waits for room until [$at]. Those that answered that they are busy, or could
     * not be reached, may be free before: they count as not asked, and the wait is no longer than the next one of
     * BACKOFF_MINUTES. One that refused it, hung, or took it and did not finish is not asked again now ([onceMore]).
     *
     * @param  array<string, mixed>  $route
     * @return array{CarbonInterface, array<string, mixed>}
     */
    private static function askAgain(CarbonInterface $at, array $route): array
    {
        $tried = self::tried($route);
        $over = array_values(array_filter($tried, fn (array $t): bool => ($t['transient'] ?? null) === null || isset($t['hung'])
            || ! in_array($t['code'] ?? null, [TranscriptErrorCode::ProviderRejected->value, TranscriptErrorCode::ProviderUnreachable->value], true)));
        if (count($over) === count($tried)) {
            return [$at, $route];
        }
        $rounds = (int) ($route['rounds'] ?? 0);

        return [self::earlier($at, now()->addMinutes(self::backoff($rounds))), [...$route, 'tried' => $over, 'rounds' => $rounds + 1]];
    }

    /**
     * Somebody waits for the words of this call now. Once it has waited [$minutes] for its engine, that engine is tried one last
     * time at once, and when it still does not answer the next one takes the call as a backup, as it does today when the hours
     * are over. Nothing happens to a transcript that is being written, that is done, or that waits a shorter time.
     */
    public function hurry(Transcript $transcript, int $minutes): bool
    {
        $route = self::route($transcript);
        $since = self::since($route);
        if ($transcript->kind !== TranscriptKind::Final || $transcript->status !== TranscriptStatus::Pending || ! self::forUrdu($transcript) || self::binned($transcript)
            || ! isset($route['retry_at']) || isset($route['most_minutes']) || $since === null || now()->lt($since->copy()->addMinutes($minutes))) {
            return false;
        }
        $this->schedule($transcript, now(), (string) ($route['retry_reason'] ?? self::UNAVAILABLE), [...$route, 'most_minutes' => $minutes]);

        return true;
    }

    /**
     * Whether a run of the transcript may start now: nothing is scheduled, or this is the scheduled run (or a later
     * one, [$token] null) and its time has come.
     */
    public static function mayRun(Transcript $transcript, ?string $token): bool
    {
        $at = self::route($transcript)['retry_at'] ?? null;
        if (! is_string($at)) {
            return true;
        }
        $time = self::parse($at);
        if ($time !== null && now()->lt($time)) {
            return false;
        }

        return $token === null || $token === $at;
    }

    /** stt:reconcile: a pending transcript may be queued again unless its scheduled run is still due or only just late. */
    public static function due(Transcript $transcript): bool
    {
        $at = self::parse(self::route($transcript)['retry_at'] ?? null);

        return $at === null || $at->copy()->addMinutes(self::LOST_AFTER_MINUTES)->isPast();
    }

    /**
     * The fields every transcript carries (docs/API.md, since v1.5): whether a backup engine wrote it and why, and while
     * an Urdu or Auto transcript waits for its engine, when it is tried again and why.
     *
     * @return array{backup_engine: bool, backup_reason: string|null, retry_at: string|null, retry_reason: string|null}
     */
    public static function fields(Transcript $transcript): array
    {
        $route = self::route($transcript);
        $backup = ($route['backup'] ?? false) === true;
        $reason = $route['backup_reason'] ?? null;
        $at = $transcript->status === TranscriptStatus::Pending && self::forUrdu($transcript) ? self::parse($route['retry_at'] ?? null) : null;
        $why = $route['retry_reason'] ?? null;

        return [
            'backup_engine' => $backup,
            'backup_reason' => $backup && in_array($reason, [self::WAITED, self::REJECTED], true) ? $reason : null,
            'retry_at' => $at?->copy()->utc()->toAtomString(),
            'retry_reason' => $at !== null && in_array($why, [self::RATE_LIMITED, self::UNAVAILABLE], true) ? $why : null,
        ];
    }

    /**
     * The route without a wait that is over (the transcript is finished, failed, or moves to another engine).
     * [$keepSince] keeps when the first failure was, so the next engine does not start a new wait of its own, and where the
     * recording left for want of room.
     *
     * @param  array<string, mixed>  $route
     * @return array<string, mixed>
     */
    public static function cleared(array $route, bool $keepSince = false): array
    {
        unset($route['retry_at'], $route['retry_reason'], $route['waits'], $route['transient'], $route['hung'], $route['paced_seconds']);
        if (! $keepSince) {
            unset($route['wait_started_at'], $route['most_minutes'], $route['room'], $route['rounds']);
        }

        return $route;
    }

    /** Drops the scheduled time once a run has started (the transcript is no longer waiting). */
    public static function started(Transcript $transcript): void
    {
        $route = self::route($transcript);
        if (! isset($route['retry_at']) && ! isset($route['retry_reason'])) {
            return;
        }
        unset($route['retry_at'], $route['retry_reason']);
        $transcript->forceFill(['meta' => [...($transcript->meta ?? []), 'route' => $route]])->save();
    }

    /** When the wait for the engine began, where no failure noted it yet: a job whose result nobody could read since [$at]. */
    public static function began(Transcript $transcript, CarbonInterface $at): void
    {
        $route = self::route($transcript);
        if ($transcript->kind === TranscriptKind::Final && self::forUrdu($transcript) && self::since($route) === null) {
            $transcript->forceFill(['meta' => [...($transcript->meta ?? []), 'route' => [...$route, 'wait_started_at' => $at->toAtomString()]]])->save();
        }
    }

    /**
     * Puts the transcript back to pending until [$at] and queues the run for that time. The copy an async engine kept
     * of the failed attempt is queued for deletion (ProviderCopyEraser), whatever provider_deleted_at still says about
     * an earlier attempt (deleting a copy twice is harmless); the next run starts a new job. Nothing changes when somebody
     * else went on with the run since it was read (its result came after all). [$engine]: the one it goes back to ([goBack]),
     * which it left at [$left]. The time it waits is not the engine's: a long recording has as much left for its runs after it
     * (TranscribeFinalJob::goesOn).
     *
     * @param  array<string, mixed>  $route
     */
    private function schedule(Transcript $transcript, CarbonInterface $at, string $reason, array $route, ?SttProviderKey $engine = null, ?CarbonInterface $left = null): void
    {
        $provider = $transcript->providerKey();
        if ($provider !== null && $transcript->provider_job_id !== null && $transcript->provider_job_id !== '') {
            app(ProviderCopyEraser::class)->schedule($provider, $transcript->provider_job_id, $transcript->provider_transcript_id);
        }
        if (self::tried($route) !== [] && now()->diffInSeconds($at) >= self::REAL_WAIT_SECONDS) {
            $route['tried'] = array_map(fn (array $t): array => [...$t, 'before_wait' => true], self::tried($route)); // for [onceMore]
        }
        $token = $at->copy()->utc()->toAtomString();
        $waited = (int) ceil(($left ?? now())->diffInSeconds($at));
        $waits = DB::transaction(function () use ($transcript, $route, $token, $reason, $engine, $waited): bool {
            $now = Transcript::query()->whereKey($transcript->id)->lockForUpdate()->first();
            if ($now === null || $transcript->wentOn($now) || ($engine !== null && $now->status !== TranscriptStatus::Failed)) {
                return false;
            }
            $meta = ($transcript->isDirty('meta') ? $transcript->meta : $now->meta) ?? [];
            if (is_array($meta['long_run'] ?? null) && ($began = self::parse($meta['long_run']['since'] ?? null)) !== null) {
                $meta['long_run']['since'] = $began->copy()->addSeconds(max(0, $waited))->toAtomString();
            }
            $transcript->update([
                'provider' => $engine !== null ? $engine->value : $transcript->provider,
                'status' => TranscriptStatus::Pending,
                'provider_job_id' => null,
                'provider_transcript_id' => null,
                'provider_deleted_at' => null,
                'submitted_at' => null,
                'error' => null,
                'error_code' => null,
                'meta' => [...$meta, 'route' => [...$route, 'retry_at' => $token, 'retry_reason' => $reason]],
            ]);
            if ($transcript->kind === TranscriptKind::Final) {
                // Touched as well: library sync and the console's live status see the new retry time, however long it waits.
                $transcript->captureSession()->first()?->fill(['status' => SessionStatus::Processing, ...($engine !== null ? ['final_provider' => $engine->value] : [])])->touch();
            }

            return true;
        });
        if ($waits) {
            TranscribeFinalJob::dispatch($transcript->id, $token)->delay($at)->afterCommit();
        }
    }

    /** @param  array<string, mixed>  $route */
    private function deadline(CarbonInterface $since, array $route): CarbonInterface
    {
        $minutes = (int) round($this->hours() * 60);

        return $since->copy()->addMinutes(is_int($route['most_minutes'] ?? null) ? min($minutes, $route['most_minutes']) : $minutes);
    }

    /**
     * Deleted, or in the undo bin (B17): no later run sends it to an engine again. The relation also finds a recording
     * in the bin, so it is asked directly.
     */
    private static function binned(Transcript $transcript): bool
    {
        $session = $transcript->captureSession()->first();

        return $session === null || $session->trashed();
    }

    /** @return array<string, mixed> */
    private static function route(Transcript $transcript): array
    {
        $route = ($transcript->meta ?? [])['route'] ?? null;

        return is_array($route) ? $route : [];
    }

    /**
     * @param  array<string, mixed>  $route
     * @return list<array<string, mixed>> the engines that had the recording (EngineFallbackJob)
     */
    private static function tried(array $route): array
    {
        return array_values(array_filter(is_array($route['tried'] ?? null) ? $route['tried'] : [], is_array(...)));
    }

    private static function ownKey(Transcript $transcript): bool
    {
        return (bool) (($transcript->meta ?? [])['own_key'] ?? false);
    }

    /** Minutes before the try after [$tries] others. */
    private static function backoff(int $tries): int
    {
        return self::BACKOFF_MINUTES[min($tries, count(self::BACKOFF_MINUTES) - 1)];
    }

    /** @param  array<string, mixed>  $route */
    private static function since(array $route): ?CarbonInterface
    {
        return self::parse($route['wait_started_at'] ?? null);
    }

    private static function parse(mixed $value): ?CarbonInterface
    {
        if (! is_string($value) || $value === '') {
            return null;
        }
        try {
            return Carbon::parse($value);
        } catch (Throwable) {
            return null;
        }
    }

    private static function earlier(CarbonInterface $a, CarbonInterface $b): CarbonInterface
    {
        return $a->lt($b) ? $a : $b;
    }
}
