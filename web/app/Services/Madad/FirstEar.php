<?php

declare(strict_types=1);

namespace App\Services\Madad;

use App\Enums\SessionStatus;
use App\Enums\SttProviderKey;
use App\Enums\SttUseCase;
use App\Exceptions\ApiError;
use App\Http\Controllers\Api\SttTokenController;
use App\Models\CaptureSession;
use App\Models\Client;
use App\Models\Device;
use App\Models\SttGrant;
use App\Models\UnsavedCall;
use App\Services\Entitlements\Entitlements;
use App\Services\Health\AlarmKind;
use App\Services\Health\ErrorAlerts;
use App\Services\Madad\Pack\LikelyNames;
use App\Services\Madad\Pack\PackNames;
use App\Services\SettingsRepository;
use App\Services\UnsavedCalls;
use App\Services\Usage\BudgetGuard;
use App\Services\Usage\EngineRoom;
use App\Services\Usage\LiveEngines;
use App\Services\Usage\LiveTokenAnswers;
use App\Services\Usage\StreamingGrants;
use App\Services\Usage\StreamingStarts;
use App\Services\Usage\SttGrants;
use App\Services\Usage\UsageLedger;
use App\Services\Workspaces\PlanLimits;
use App\Stt\Data\StreamingRequest;
use App\Stt\Exceptions\NoTemporaryKey;
use App\Stt\Exceptions\ProviderNotConfigured;
use App\Stt\LanguageChoice;
use App\Stt\LanguageRouter;
use App\Stt\SonioxFallback;
use App\Stt\SttManager;
use Closure;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Throwable;

/**
 * The live streams of a translated call (docs/MADAD_API.md): Soniox hears each side and translates it as it is said. The
 * answer has the shape of `POST /api/stt/token`, and the same guards stand before it in the same order
 * (SttTokenController): a guard that comes there must come here too. It has limits of its own, because Soniox takes only
 * so many streams at the same time. When it says no, the app asks today's address and shows captions without a
 * translation.
 *
 * @phpstan-import-type Name from PackNames
 *
 * @phpstan-type Place array{user: int, call: string, side: string, until: int, grant: string|null}
 */
final class FirstEar
{
    /** The engine's name for these streams. SonioxFallback::model() gets the same one with GT-04; then this one goes. */
    public const MODEL = 'stt-rt-v6';

    /** What a call is translated into, and what a side may speak while nobody has said which language it is. */
    public const LANGUAGES = ['ar', 'ur', 'en'];

    /**
     * How long after the last word a line ends at the latest. A start value: the measurements move it between 700 and
     * 1,500. Shorter cuts sentences in two, longer shows a line late.
     */
    public const LINE_ENDS_AFTER_MS = 1000;

    /** How much sound the app sends at a time. With 20 ms the first word came about 50 ms sooner than with 50, and no word was another one. */
    public const PIECE_MS = 20;

    /** Soniox refuses a stream whose names and words are longer than about 10,000 characters together. */
    public const CONTEXT_CHARS = 9000;

    /** The feature of the plan. */
    public const FEATURE = 'call_translate';

    /** When the app may ask again after a no that has no end of its own. */
    private const TRY_AGAIN_SECONDS = 30;

    /** Why a stream waits when it is our account that has no room, not this person's own number. */
    private const NO_ROOM = 'as many are open as there is room for';

    /** The same when the plan has not this engine: that does not change in the middle of a call. */
    private const PLAN_WAIT_SECONDS = 3600;

    /** A place for each stream started in the last quarter of an hour, also for one that is said to have ended. */
    private const OPEN = 'madad-ear1:open';

    public function __construct(
        private readonly SettingsRepository $settings,
        private readonly CallSwitch $calls,
        private readonly LanguageSwitch $languages,
        private readonly Entitlements $entitlements,
        private readonly SttGrants $grants,
        private readonly StreamingGrants $reports,
        private readonly BudgetGuard $budget,
        private readonly PlanLimits $limits,
        private readonly SttManager $stt,
        private readonly UnsavedCalls $unsaved,
        private readonly EngineRoom $room,
        private readonly LiveEngines $engines,
    ) {}

    /**
     * The streams for the sides [$asked] of the call [$callId] of [$device].
     *
     * @param  array{sides: array<string, array{into: string, language?: string|null, chosen?: bool, speaks?: string|null}>, file_id?: string|null, sample_rate?: int|null, reports_all?: bool}  $asked
     * @return array<string, mixed>
     */
    public function for(Device $device, string $callId, array $asked): array
    {
        [$userId, $workspaceId] = [(int) $device->user_id, (int) $device->workspace_id];
        $call = CaptureSession::query()->where(['device_id' => $device->id, 'user_id' => $userId, 'workspace_id' => $workspaceId])->find($callId);
        // A call read without saving has captions too, as they keep nothing of it: its own row says whether it runs.
        $call ??= $this->unsaved->running($device, $callId) ?? throw new ApiError(404, 'session_not_found', 'Session not found.');
        if ($call instanceof CaptureSession && ! CallTicket::runs($call->status, $call->created_at)) {
            throw new ApiError(409, 'session_not_recording', 'Live captions need an open recording session.');
        }
        $file = $this->file($asked['file_id'] ?? null, $userId, $workspaceId);
        $heard = ['both' => ['me', 'client'], 'client_only' => ['client'], 'off' => []][$this->settings->captionChannels()];
        $sides = array_values(array_intersect($heard, array_keys($asked['sides'])));
        if ($sides === []) {
            return ['provider' => null, 'mode' => 'off', 'expires_at' => null, 'keyterms' => [], 'grants' => [], 'translate' => 'off'];
        }

        $longest = $this->longest($device, self::spoken($asked['sides']), count($sides), (bool) ($asked['reports_all'] ?? false));
        // It has just refused this device as full: the captions go on at another engine meanwhile.
        if ($this->room->on() && $this->room->refusedLately($device, SttProviderKey::Soniox->value)) {
            throw self::unavailable();
        }
        // The names of this project, the likeliest first; then the words today's captions know, and the vocabulary of everybody.
        $names = $file === null ? [] : LikelyNames::all($file);
        $words = LikelyNames::besides($file, $this->stt->keytermsFor($file, neverNumbers: true, workspaceId: $workspaceId));
        $places = array_flip($this->takeRoom($device, $call->id, $sides, $longest));
        $held = $this->atTheEngine($places, $call->id, count($sides));
        try {
            $grant = $this->stt->driver(SttProviderKey::Soniox)->streamingGrant(new StreamingRequest(
                useCase: SttUseCase::LiveCaptions,
                channels: $sides,
                sampleRate: (int) ($asked['sample_rate'] ?? 16000),
                language: null, // each side has its own, in its first message
                keyterms: [...array_map(PackNames::typed(...), $names), ...$words],
                maxSessionSeconds: $longest,
                keyOnConnect: true,
            ));
            // What the app reports counts from here on, and under this grant.
            $this->reports->note($device, count($sides));
            $lengths = SttGrants::lengthsOf($grant, $longest);
            $kept = $this->grants->note($device, SttGrants::KIND_CAPTIONS, SttUseCase::LiveCaptions->value, $grant->provider, count($sides),
                $lengths['session_seconds'], $lengths['redeem_seconds'] + $lengths['session_seconds'], (bool) ($asked['reports_all'] ?? false));
            // Today's captions run on another model of the same engine: the ledger names the one that was used.
            UsageLedger::rememberStreamingModel($grant->provider, $call->id, self::MODEL);
        } catch (Throwable $e) {
            $this->change(static fn (array $open): array => array_diff_key($open, $places));

            throw $this->notStarted($e, count($sides));
        } finally {
            // From here on its grant counts, or nothing does.
            $this->room->giveBack(SttProviderKey::Soniox->value, $held);
        }
        $started = 0;
        $this->change(static function (array $open) use ($userId, $places, $kept, &$started): array {
            $started = count(array_filter($open, static fn (array $place): bool => $place['user'] === $userId));

            return array_replace($open, array_map(static fn (array $place): array => [...$place, 'grant' => $kept->id], array_intersect_key($open, $places)));
        });
        // Worth a look, once: Admin can switch the flag off for this person.
        $many = (int) config('madad.MA-06a.streams_noticed');
        if ($started > $many && $started - count($sides) <= $many) {
            Log::notice('One person started many translated streams in a quarter of an hour', ['person' => $userId, 'started' => $started]);
        }

        // Should this engine refuse the streams as full, the app names it and its captions go on at another one at once.
        $this->engines->given($call->id);
        $other = $this->engines->besidesSoniox($device, count($sides), $call->language, $this->entitlements->engines($workspaceId, $userId), $call->id);

        return [
            ...$grant->toArray(),
            'grants' => array_map(static fn (array $one): array => self::translated($one, $asked['sides'][$one['channel']], $names, $words), $grant->grants),
            'grant_id' => $kept->id,
            'translate' => 'on',
            // An engine takes only so many: the others of this project are heard as they come.
            ...(count($names) > LikelyNames::MOST ? ['names_cut' => true] : []),
            ...($other !== null ? ['other_engine' => $other] : []),
        ];
    }

    /**
     * The first message of one side: today's, with the language it speaks and the one it is translated into. A language
     * nobody chose is a hint and no wall, as people change it in the middle of a call; English comes with every language.
     * The names go in the letters of the language it speaks, and in the captions they get those of theirs.
     *
     * @param  array<string, mixed>  $grant
     * @param  array{into: string, language?: string|null, chosen?: bool}  $side
     * @param  list<Name>  $names
     * @param  list<string>  $words
     * @return array<string, mixed>
     */
    private static function translated(array $grant, array $side, array $names, array $words): array
    {
        $language = LanguageChoice::normalize($side['language'] ?? null);
        $first = [
            ...$grant['init_messages'][0],
            'model' => self::MODEL,
            'language_hints' => $language === null ? self::LANGUAGES : array_values(array_unique([$language, 'en'])),
            'language_hints_strict' => $language !== null && (bool) ($side['chosen'] ?? false),
            'enable_language_identification' => true,
            'max_endpoint_delay_ms' => self::LINE_ENDS_AFTER_MS,
            'translation' => ['type' => 'one_way', 'target_language' => $side['into']],
        ];
        unset($first['context']);
        $told = LikelyNames::heard($names, $words, $language, $side['into'], self::CONTEXT_CHARS);
        if ($told !== []) {
            $first['context'] = ['terms' => array_column($told, 'source'), 'translation_terms' => $told];
        }

        return [...$grant, 'audio' => [...$grant['audio'], 'frame_ms' => self::PIECE_MS], 'init_messages' => [$first]];
    }

    /**
     * What the person may do and what they have left, as for today's captions: how many seconds each stream may last. Never
     * longer than a short grant, also while the server gives long ones: only the engine itself ends a stream for certain,
     * so a place that was given back too early is wrong for that long at most. The apps move to the next stream by then.
     *
     * @param  list<string|null>  $spoken  what both sides speak ([spoken])
     */
    private function longest(Device $device, array $spoken, int $streams, bool $reportsAll): int
    {
        [$userId, $workspaceId] = [(int) $device->user_id, (int) $device->workspace_id];
        $this->calls->check();
        $this->languages->check($device->user, $workspaceId, $spoken);
        if (! $this->entitlements->allows($workspaceId, $userId, self::FEATURE)) {
            throw Entitlements::locked(self::FEATURE);
        }
        $this->grants->requireReports($reportsAll, 'live captions');
        if ($this->budget->limitReached()) {
            throw new ApiError(403, 'budget_exceeded', 'Monthly transcription limit reached');
        }
        $this->limits->assertMinutes($workspaceId, $userId);
        $engines = $this->entitlements->engines($workspaceId, $userId);
        if (! LanguageRouter::streamsAny($engines)) {
            throw new ApiError(403, 'feature_not_in_plan', SttTokenController::CAPTIONS_NOT_IN_PLAN,
                ['feature' => 'live_captions', 'lowest_plan' => $this->entitlements->lowestPlanWithEngine(LanguageRouter::STREAMING_ENGINES)?->key]);
        }
        if (! in_array(SttProviderKey::Soniox->value, $engines, true)) {
            throw self::unavailable(self::PLAN_WAIT_SECONDS, LiveTokenAnswers::PLAN);
        }
        $this->grants->assertRoom($device, SttGrants::KIND_CAPTIONS);

        return min(SttGrants::MAX_SESSION_SECONDS, $this->grants->sessionSeconds($device, SttGrants::KIND_CAPTIONS, SttProviderKey::Soniox, $streams));
    }

    /**
     * What the switch for one language is asked about: of both sides, also of one that gets no stream, the language it is set to
     * and the one it was heard to speak, so that neither opens what the other one closes. Null for a side of which nobody has
     * said any. The engine is asked with `language` alone.
     *
     * @param  array<string, array{into: string, language?: string|null, chosen?: bool, speaks?: string|null}>  $sides
     * @return list<string|null>
     */
    private static function spoken(array $sides): array
    {
        $spoken = [];
        foreach (['me', 'client'] as $side) {
            $set = $sides[$side]['language'] ?? null;
            $heard = $sides[$side]['speaks'] ?? null;
            $spoken = [...$spoken, ...(array_values(array_filter([LanguageSwitch::isUnknown($set) ? null : $set, $heard])) ?: [null])];
        }

        return $spoken;
    }

    /** The project of the call, when it is the person's own in this workspace. */
    private function file(?string $id, int $userId, int $workspaceId): ?Client
    {
        if ($id === null || $id === '') {
            return null;
        }

        return Client::query()->where(['user_id' => $userId, 'workspace_id' => $workspaceId])->find($id) ?? throw new ApiError(404, 'client_not_found', 'Project not found.');
    }

    /**
     * Counts this start and takes a place for each of its [$sides], or says when to ask again.
     *
     * @param  list<string>  $sides
     * @return list<string> the places it took
     */
    private function takeRoom(Device $device, string $callId, array $sides, int $seconds): array
    {
        $starts = [
            'device' => "madad-ear1:device:{$device->id}",
            'user' => "madad-ear1:user:{$device->user_id}",
            'workspace' => "madad-ear1:workspace:{$device->workspace_id}",
            'site' => 'madad-ear1:site',
        ];
        $userId = (int) $device->user_id;
        $places = [];
        $wait = null;
        $noRoom = false;
        $done = $this->change(function (array $open) use ($userId, $callId, $sides, $seconds, $starts, &$places, &$wait, &$noRoom): array {
            foreach ($starts as $scope => $key) {
                if (RateLimiter::tooManyAttempts($key, (int) config("madad.MA-06a.starts_per_minute.{$scope}"))) {
                    $wait = max(1, RateLimiter::availableIn($key));
                    Log::notice('Translated streams held back: too many starts in a minute', ['scope' => $scope, 'streams' => count($sides)]);

                    return $open;
                }
            }
            // Only the engine ends a stream for certain, at its time. An app's word that one has ended makes room for others,
            // but the person's own number counts it until then: false reports would give one person every stream.
            $open = array_filter($open, static fn (array $place): bool => $place['until'] > now()->getTimestamp());
            $own = array_column(array_filter($open, static fn (array $place): bool => $place['user'] === $userId), 'until');
            if (count($own) + count($sides) > (int) config('madad.MA-06a.streams_per_person')) {
                $wait = $own === [] ? self::TRY_AGAIN_SECONDS : min($own) - now()->getTimestamp();
                Log::notice('Translated streams held back: one person started too many in a quarter of an hour', ['started' => count($own), 'streams' => count($sides)]);

                return $open;
            }
            $running = $this->stillOpen($open);
            $full = self::full($running, $userId, $callId, $sides);
            if ($full !== null) {
                $wait = self::TRY_AGAIN_SECONDS;
                $noRoom = $full === self::NO_ROOM;
                Log::notice("Translated streams held back: {$full}", ['open' => count($running), 'streams' => count($sides)]);

                return $open;
            }
            foreach ($starts as $key) {
                RateLimiter::hit($key);
            }
            foreach ($sides as $side) {
                $places[] = $place = (string) Str::ulid();
                $open[$place] = ['user' => $userId, 'call' => $callId, 'side' => $side, 'until' => now()->getTimestamp() + SonioxFallback::KEY_SECONDS + $seconds, 'grant' => null];
            }

            return $open;
        });
        if ($noRoom) {
            ErrorAlerts::company('soniox', AlarmKind::NoRoom, 'Translated streams held back: '.self::NO_ROOM);
        }
        if (! $done || $wait !== null) {
            throw self::unavailable($wait ?? StreamingStarts::LOCK_BUSY_RETRY);
        }

        return $places;
    }

    /**
     * The places at the engine itself, which captions, dictation and Live Translate take from too. A call that is on goes
     * on without one: nothing else translates it, and the engine may have more room than we think. Not at a server of our own
     * tests: what it takes too much is missing for the customers.
     *
     * @param  array<string, int>  $places
     */
    private function atTheEngine(array $places, string $callId, int $streams): string
    {
        if (! $this->room->on()) {
            return EngineRoom::NOT_COUNTED;
        }
        $before = array_diff_key((array) Cache::get(self::OPEN, []), $places);
        $isOn = in_array($callId, array_column($this->stillOpen($before), 'call'), true);
        $held = $this->room->take(SttProviderKey::Soniox->value, $streams, goesOn: $isOn);
        if ($held === null && (! $isOn || $this->room->cap(SttProviderKey::Soniox->value) !== null)) {
            $this->change(static fn (array $open): array => array_diff_key($open, $places));

            throw self::unavailable();
        }

        return $held ?? EngineRoom::NOT_COUNTED;
    }

    /**
     * Why none of [$sides] gets another stream now, or null. A person has one translated call at a time. In that call a
     * side may have a second stream beside its first, however full it is: the new one takes over while the old one still
     * runs, and a call that is on is never cut off for want of room. The old one keeps its place until it has ended.
     *
     * @param  array<string, Place>  $open
     * @param  list<string>  $sides
     */
    private static function full(array $open, int $userId, string $callId, array $sides): ?string
    {
        $others = array_filter($open, static fn (array $place): bool => $place['user'] === $userId && $place['call'] !== $callId);
        if (count(array_unique(array_column($others, 'call'))) >= (int) config('madad.MA-06a.calls_per_person')) {
            return 'the person has another translated call';
        }
        $streams = array_count_values(array_column(array_filter($open, static fn (array $place): bool => $place['call'] === $callId), 'side'));
        $new = 0;
        foreach ($sides as $side) {
            if (($streams[$side] ?? 0) > 1) {
                return 'the stream before the last one of this side is still open';
            }
            $new += isset($streams[$side]) ? 0 : 1;
        }

        return $new > 0 && count($open) + $new > (int) config('madad.MA-06a.open_streams') ? self::NO_ROOM : null;
    }

    /**
     * Those of [$open] whose stream still runs as far as we have heard: its call is being recorded, or read without saving,
     * and the app has not reported what it used, which it does when the stream has ended.
     *
     * @param  array<string, Place>  $open
     * @return array<string, Place>
     */
    private function stillOpen(array $open): array
    {
        $ids = array_unique(array_column($open, 'call'));
        $calls = [...CaptureSession::acrossPeople()->whereKey($ids)->where('status', SessionStatus::Recording)->pluck('id'), ...UnsavedCall::acrossPeople()->whereKey($ids)->pluck('id')];
        $ended = SttGrant::query()->whereKey(array_unique(array_filter(array_column($open, 'grant'))))
            ->where(fn ($q) => $q->whereNotNull('reported_at')->orWhereNotNull('charged_at'))->pluck('id')->all();

        return array_filter($open, static fn (array $place): bool => in_array($place['call'], $calls, true) && ! in_array($place['grant'], $ended, true));
    }

    /**
     * Changes the list of streams, one change at a time. False when it could not get its turn: then nothing changed, and a
     * place that was not given back is free once its time is over.
     *
     * @param  Closure(array<string, Place>): array<string, Place>  $change
     */
    private function change(Closure $change): bool
    {
        try {
            return (bool) Cache::lock(self::OPEN.':lock', 10)->block(StreamingStarts::LOCK_WAIT_SECONDS, static function () use ($change): bool {
                Cache::put(self::OPEN, $change((array) Cache::get(self::OPEN, [])), now()->addDay());

                return true;
            });
        } catch (LockTimeoutException) {
            return false;
        }
    }

    /** What the app hears when no stream came: the engine's own no is a wait, anything else is a fault of ours. */
    private function notStarted(Throwable $e, int $streams): Throwable
    {
        if (! ($e instanceof RequestException || $e instanceof ConnectionException || $e instanceof ProviderNotConfigured || $e instanceof NoTemporaryKey)) {
            return $e;
        }
        Log::warning('Translated streams held back: the engine gave no key', ['streams' => $streams,
            'status' => $e instanceof RequestException ? $e->response->status() : null, 'error' => $e::class]);

        return self::unavailable();
    }

    /** [$because]: the reason under which Admin counts it (LogLiveTokenAnswer). */
    private static function unavailable(int $seconds = self::TRY_AGAIN_SECONDS, string $because = LiveTokenAnswers::BUSY): ApiError
    {
        LiveTokenAnswers::because($because);

        return new ApiError(503, 'translation_unavailable', 'Translation isn\'t available right now. Captions continue.',
            ['fallback' => 'captions_only', 'retry_after_ms' => $seconds * 1000], ['Retry-After' => (string) $seconds]);
    }
}
