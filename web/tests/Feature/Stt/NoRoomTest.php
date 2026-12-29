<?php

declare(strict_types=1);

use App\Enums\SessionStatus;
use App\Enums\SttProviderKey;
use App\Enums\SttUseCase;
use App\Enums\TranscriptKind;
use App\Enums\TranscriptStatus;
use App\Jobs\EngineFallbackJob;
use App\Jobs\TranscribeFinalJob;
use App\Models\Plan;
use App\Models\ProviderDeletion;
use App\Models\Transcript;
use App\Models\UsageLedgerEntry;
use App\Models\Workspace;
use App\Services\ActivityFeed;
use App\Services\CredentialVault;
use App\Services\EngineWait;
use App\Services\FinalTranscriptCoordinator;
use App\Services\Health\AlarmKind;
use App\Services\Health\Alarms;
use App\Services\Health\ErrorAlerts;
use App\Services\SettingsRepository;
use App\Services\Workspaces\PlanLimits;
use App\Stt\Audio\AudioPrep;
use App\Stt\GroqPacer;
use App\Stt\LanguageRouter;
use GuzzleHttp\Psr7\Response as PsrResponse;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\Feature\Api\Support\Fixtures;
use Tests\Feature\Api\Support\InteractsWithDeviceApi;

uses(InteractsWithDeviceApi::class);

/*
 * A finished recording never waits for hours at an engine that has no room while the next one of its language's list is
 * free (App\Services\EngineWait). The engines are pretended: AssemblyAI, Groq and Soniox answer what a test says, and the
 * worker below runs what is queued at the time it is queued for.
 */

const NO_ROOM_KEY = 'gsk_no_room_key_1234567890';
const NO_ROOM_START = '2026-12-28 12:00:00';
const NO_ROOM_HUNG = 'cURL error 28: Operation timed out after 60000 milliseconds with 0 bytes received';

beforeEach(function () {
    Queue::fake();
    Carbon::setTestNow(NO_ROOM_START);
    config(['echoledger.alerts.email' => 'owner@example.test']);
    [$this->device] = $this->enroll(platform: 'android');
    $this->configureAssemblyAi();
    app(CredentialVault::class)->put('groq', 'api_key', NO_ROOM_KEY);
    app(CredentialVault::class)->put('soniox', 'api_key', 'soniox_test_key_1234567890');
    $this->lists = fn (array $list) => app(SettingsRepository::class)->set('routing.final', array_fill_keys(array_keys(LanguageRouter::DEFAULT_FINAL_ROUTES), $list));
    ($this->lists)(['assemblyai', 'groq', 'soniox']); // as on the live server, for every language
    app(SettingsRepository::class)->set('groq.plan', 'developer'); // these recordings are longer than Groq's Free plan takes in an hour (GroqPacingTest)
    noRoomPrep(600);
    // What each engine answers now, and what it got.
    $this->assembly = 402;
    $this->soniox = 200;
    $this->groqFullUntil = null;
    $this->groqSlow = null;
    $this->groqRefuses = false;
    $this->asked = ['assemblyai' => 0, 'groq' => [], 'soniox' => []];
    $this->deleted = [];
    $this->elsewhere = [];
    Http::fake(function (HttpRequest $request) {
        $path = (string) parse_url($request->url(), PHP_URL_PATH);
        $host = parse_url($request->url(), PHP_URL_HOST);
        if ($host === 'api.groq.com') {
            if ($this->groqFullUntil?->isFuture()) {
                return Http::response(['error' => ['message' => 'Rate limit reached']], 429, ['retry-after' => (string) (int) now()->diffInSeconds($this->groqFullUntil)]);
            }
            if ($this->groqRefuses) {
                return Http::response(['error' => ['message' => 'This file cannot be read']], 400);
            }
            preg_match('/piece \d+-\d+/', $request->body(), $piece);
            $this->asked['groq'][] = $piece[0] ?? 'whole';
            $n = count($this->asked['groq']);
            if ($this->groqSlow !== null) {
                ($this->groqSlow)($n);
            }

            return Http::response(['task' => 'transcribe', 'language' => 'english', 'text' => "Groq wrote part {$n}.", 'words' => [],
                'segments' => [['id' => 0, 'start' => 1.0, 'end' => 3.0, 'text' => "Groq wrote part {$n}.", 'avg_logprob' => -0.2, 'compression_ratio' => 1.2, 'no_speech_prob' => 0.01]]]);
        }
        if ($request->method() === 'DELETE') {
            $this->deleted[] = $path;

            return Http::response([], $host === 'api.soniox.com' ? 204 : 200);
        }
        if ($host === 'api.soniox.com') {
            if ($path === '/v1/files' && $request->method() === 'POST') { // the check of lost files only reads the list
                $this->asked['soniox'][] = now()->toDateTimeString();
                if (is_string($this->soniox)) {
                    throw new ConnectionException($this->soniox);
                }
                if ($this->soniox !== 200) {
                    return Http::response(['message' => $this->soniox === 429 ? 'Too many requests' : 'This file cannot be read'], $this->soniox);
                }
            }

            return match (true) {
                $path === '/v1/files' => $request->method() === 'POST' ? Http::response(['id' => 'file_1'], 201) : Http::response(['files' => []]),
                $request->method() === 'POST' => Http::response(['id' => 'job_s'], 201),
                str_ends_with($path, '/transcript') => Http::response(['text' => 'Soniox wrote it.', 'tokens' => [['text' => 'Soniox wrote it.', 'start_ms' => 0, 'end_ms' => 900]]]),
                default => Http::response($this->sonioxJob ?? ['id' => 'job_s', 'status' => 'completed']),
            };
        }
        if ($host === 'api.assemblyai.com') {
            if ($path === '/v2/upload') {
                $this->asked['assemblyai']++;
                if (is_string($this->assembly)) {
                    throw new ConnectionException($this->assembly);
                }

                return $this->assembly === 200 ? Http::response(['upload_url' => 'https://cdn.assemblyai.com/upload/abc']) : Http::response(['error' => 'Insufficient funds'], $this->assembly);
            }

            return $request->method() === 'POST' ? Http::response(['id' => 'job_a', 'status' => 'queued']) : Http::response(Fixtures::assemblyAiResult('job_a'));
        }
        $this->elsewhere[] = $request->url();

        return Http::response(['error' => 'not in this test'], 500);
    });
    /** Groq said a moment ago that it has no room for [$seconds]. */
    $this->groqFull = function (int $seconds): void {
        $this->groqFullUntil = now()->addSeconds($seconds);
        app(GroqPacer::class)->observe(GroqPacer::keyId(NO_ROOM_KEY), new Response(new PsrResponse(429, ['retry-after' => (string) $seconds])));
    };
    /** The worker: runs each queued run at its time, and the check of stt:reconcile five minutes after a job was taken, until [$minutes] from now. */
    $this->worked = [];
    $this->work = function (int $minutes, ?Closure $before = null): void {
        $end = now()->addMinutes($minutes);
        for ($n = 0; $n < 400; $n++) {
            $next = null;
            foreach ([TranscribeFinalJob::class, EngineFallbackJob::class] as $class) {
                foreach (Queue::pushed($class) as $job) {
                    $at = $job->delay instanceof DateTimeInterface ? Carbon::instance($job->delay) : Carbon::parse(NO_ROOM_START);
                    if (! in_array(spl_object_id($job), $this->worked, true) && ($next === null || $at->lt($next[0]))) {
                        $next = [$at, $job];
                    }
                }
            }
            $taken = Transcript::query()->where('status', TranscriptStatus::Submitted->value)->min('submitted_at');
            $read = $taken !== null ? Carbon::parse($taken)->addMinutes(11) : null;
            if ($next === null && $read === null) {
                return;
            }
            $at = $next === null || ($read !== null && $read->lt($next[0])) ? $read : $next[0];
            if ($at->gt($end)) {
                break;
            }
            if ($at->isFuture()) {
                Carbon::setTestNow($at);
            }
            if ($before !== null) {
                $before();
            }
            if ($at === $read) {
                $this->artisan('stt:reconcile')->assertSuccessful();

                continue;
            }
            $this->worked[] = spl_object_id($next[1]);
            app()->call([$next[1], 'handle']);
        }
        expect($n)->toBeLessThan(400, 'the recording goes round and round');
        Carbon::setTestNow($end);
    };
    $this->alarm = fn (string $engine): bool => ErrorAlerts::isOpen(Alarms::companyKey($engine, AlarmKind::NoRoom));
});

/** Audio prep that finds one side of [$seconds], cut into pieces of ten minutes. */
function noRoomPrep(float $seconds): void
{
    app()->instance(AudioPrep::class, new class(app(SettingsRepository::class), $seconds) extends AudioPrep
    {
        public function __construct(SettingsRepository $settings, private readonly float $seconds)
        {
            parent::__construct($settings);
        }

        public function available(): bool
        {
            return true;
        }

        public function extractChannel(string $input, ?int $channel, string $out): string
        {
            file_put_contents($out, 'wav');

            return $out;
        }

        public function durationSeconds(string $wav): float
        {
            return $this->seconds;
        }

        public function silences(string $wav): array
        {
            return $this->seconds > 600 ? array_map(fn (int $n): array => [600.0 * $n - 1.0, 600.0 * $n + 1.0], range(1, max(1, (int) floor($this->seconds / 600) - 1))) : [];
        }

        public function cut(string $wav, float $startS, float $endS, string $out): string
        {
            file_put_contents($out, sprintf('piece %d-%d', $startS, $endS));

            return $out;
        }
    });
}

/** A finished recording in [$language] (null: Auto) that is queued for [$engine], as after its upload. */
function noRoomRecording(object $test, ?string $language, string $engine = 'groq', array $meta = []): Transcript
{
    $session = $test->makeReadySession($test->device, Fixtures::audio(4000), ['language' => $language, 'final_provider' => $engine, 'duration_ms' => 600_000], ['channels' => 1, 'duration_ms' => 600_000]);
    $transcript = $session->transcripts()->create(['kind' => TranscriptKind::Final, 'provider' => $engine, 'status' => TranscriptStatus::Pending, 'language' => $language,
        'meta' => ['route' => ['used' => $engine, 'wanted' => $engine, 'language' => $language, 'fallback' => false], ...$meta]]);
    TranscribeFinalJob::dispatch($transcript->id);

    return $transcript;
}

/** One finished text by [$engine], and no trace of the wait. */
function expectOneText(Transcript $transcript, string $engine): void
{
    expect($transcript->refresh()->status)->toBe(TranscriptStatus::Completed)
        ->and($transcript->provider)->toBe($engine)
        ->and($transcript->text)->toContain(['groq' => 'Groq wrote', 'soniox' => 'Soniox wrote it.', 'assemblyai' => 'Hello there.'][$engine])
        ->and($transcript->meta['route'] ?? [])->not->toHaveKeys(['retry_at', 'retry_reason', 'room', 'rounds', 'paced_seconds'])
        ->and($transcript->captureSession->status)->toBe(SessionStatus::Completed)
        ->and($transcript->captureSession->final_provider)->toBe($engine)
        ->and($transcript->captureSession->transcripts()->count())->toBe(1);
}

dataset('every order', [
    'assemblyai, groq, soniox' => [['assemblyai', 'groq', 'soniox']], 'assemblyai, soniox, groq' => [['assemblyai', 'soniox', 'groq']],
    'groq, assemblyai, soniox' => [['groq', 'assemblyai', 'soniox']], 'groq, soniox, assemblyai' => [['groq', 'soniox', 'assemblyai']],
    'soniox, assemblyai, groq' => [['soniox', 'assemblyai', 'groq']], 'soniox, groq, assemblyai' => [['soniox', 'groq', 'assemblyai']],
]);

dataset('every language', ['English' => ['en'], 'Arabic' => ['ar'], 'Hindi' => ['hi'], 'Urdu' => ['ur'], 'French' => ['fr'], 'Auto' => [null]]);

describe('Groq has no room', function () {
    it('for 20 seconds: the recording waits for it and stays there', function (?string $language) {
        ($this->groqFull)(20);
        $transcript = noRoomRecording($this, $language, 'assemblyai');

        ($this->work)(1);

        expectOneText($transcript, 'groq');
        expect(now()->diffInMinutes(Carbon::parse(NO_ROOM_START), true))->toBeLessThanOrEqual(1.0)
            ->and($this->asked['soniox'])->toBe([])
            ->and(($this->alarm)('groq'))->toBeFalse();
    })->with('every language');

    it('for 20 hours: the next engine writes it at once, and the owner is told', function (?string $language, float $hours) {
        app(SettingsRepository::class)->set('routing.urdu_wait_hours', $hours); // live: 0; shipped: 6
        ($this->groqFull)(72_000);
        $transcript = noRoomRecording($this, $language, 'assemblyai');

        ($this->work)(15);

        expectOneText($transcript, 'soniox');
        expect($this->asked['groq'])->toBe([])
            ->and($this->asked['soniox'])->toBe([NO_ROOM_START])
            ->and($this->deleted)->toContain('/v1/transcriptions/job_s')->toContain('/v1/files/file_1')
            ->and(array_column($transcript->meta['route']['tried'], 'engine'))->toBe(['assemblyai', 'groq'])
            ->and(UsageLedgerEntry::query()->pluck('provider')->all())->toBe(['soniox'])
            ->and(($this->alarm)('groq'))->toBeTrue();
    })->with('every language')->with(['live' => [0.0], 'shipped' => [6.0]]);

    it('and says so itself for the first time: the next engine writes it at once', function (?string $language) {
        $this->groqFullUntil = now()->addHours(20); // nobody asked Groq before
        $transcript = noRoomRecording($this, $language);

        ($this->work)(15);

        expectOneText($transcript, 'soniox');
        expect(($this->alarm)('groq'))->toBeTrue();
    })->with('every language');

    it('for a few minutes, again and again: not for more than 15 minutes together', function (?string $language) {
        app(SettingsRepository::class)->set('routing.urdu_wait_hours', 0.5);
        ($this->groqFull)(400);
        $transcript = noRoomRecording($this, $language);

        // Each time that Groq had room, others took it.
        ($this->work)(60, function (): void {
            if (! $this->groqFullUntil->isFuture()) {
                ($this->groqFull)(400);
            }
        });

        expectOneText($transcript, 'soniox');
        $minutes = Carbon::parse(NO_ROOM_START)->diffInMinutes(Carbon::parse($this->asked['soniox'][0]));
        expect($minutes)->toBeGreaterThan(10.0)->toBeLessThanOrEqual($language === null || in_array($language, ['ur', 'hi'], true) ? 30.0 : 15.0);
    })->with('every language');

    it('while the admin lets Urdu and Auto wait longer than that: they wait, as he chose', function (?string $language) {
        ($this->groqFull)(3 * 3600); // three of the six hours
        $transcript = noRoomRecording($this, $language);

        ($this->work)(170);
        expect($transcript->refresh()->status)->toBe(TranscriptStatus::Pending)->and($transcript->provider)->toBe('groq')
            ->and($this->asked['soniox'])->toBe([]);

        ($this->work)(20);
        expectOneText($transcript, 'groq');
    })->with(['Urdu' => ['ur'], 'Auto' => [null]]);

    it('while 0 hours are chosen: Urdu and Auto go on at once, also for 20 seconds, as before', function (?string $language) {
        app(SettingsRepository::class)->set('routing.urdu_wait_hours', 0);
        ($this->groqFull)(20);
        $transcript = noRoomRecording($this, $language);

        ($this->work)(15);

        expectOneText($transcript, 'soniox');
    })->with(['Urdu' => ['ur'], 'Auto' => [null]]);
});

describe('a customer on Free', function () {
    beforeEach(function () {
        app(SettingsRepository::class)->setMany(['routing.urdu_wait_hours' => 0, 'groq.plan' => 'free']); // as on the live server
        // The launch's values: Groq is the only engine of ours that the plan names.
        Plan::free()->forceFill(['monthly_minutes' => 120, 'engines' => ['own_groq', 'on_device', 'groq'],
            'features' => [...(array) Plan::free()->features, 'platform_transcription' => true]])->save();
        Workspace::query()->whereKey($this->device->workspace_id)->update(['plan_id' => Plan::free()->id]);
        /** Their recording in [$language] starts as after its upload, with the engines in the order of [$list]. */
        $this->uploaded = function (?string $language, array $list): Transcript {
            ($this->lists)($list);
            $session = $this->makeReadySession($this->device, Fixtures::audio(4000), ['language' => $language, 'final_provider' => null, 'duration_ms' => 600_000], ['channels' => 1, 'duration_ms' => 600_000]);
            $session->update(['final_provider' => app(LanguageRouter::class)->final($language, SttUseCase::FinalTranscript, $session)->provider->value]);

            return app(FinalTranscriptCoordinator::class)->start($session);
        };
    });

    it('does not wait while Groq is full: Soniox takes the recording at once', function (?string $language) {
        ($this->groqFull)(72_000);
        $transcript = ($this->uploaded)($language, ['groq', 'soniox', 'assemblyai']);

        ($this->work)(15);

        expectOneText($transcript, 'soniox');
        expect($this->asked['soniox'])->toBe([NO_ROOM_START])
            ->and($this->asked['groq'])->toBe([])
            ->and($this->asked['assemblyai'])->toBe(0);
    })->with(['English' => ['en'], 'Urdu' => ['ur'], 'Arabic' => ['ar'], 'Auto' => [null]]);

    it('does not wait while Groq is full and Soniox refuses: AssemblyAI takes it at once', function (?string $language) {
        [$this->soniox, $this->assembly] = [402, 200];
        ($this->groqFull)(72_000);
        $transcript = ($this->uploaded)($language, ['groq', 'soniox', 'assemblyai']);

        ($this->work)(15);

        expectOneText($transcript, 'assemblyai');
        expect($this->asked['soniox'])->toBe([NO_ROOM_START])
            ->and($this->asked['groq'])->toBe([])
            ->and($this->asked['assemblyai'])->toBe(1)
            ->and($transcript->submitted_at?->toDateTimeString())->toBe(NO_ROOM_START);
    })->with(['English' => ['en'], 'Urdu' => ['ur'], 'Arabic' => ['ar'], 'Auto' => [null]]);

    it('is heard by Soniox although the plan names only Groq, and Groq is not asked while it is the last on the list', function (?string $language) {
        $transcript = ($this->uploaded)($language, ['soniox', 'assemblyai', 'groq']);

        ($this->work)(15);

        expectOneText($transcript, 'soniox');
        expect($this->asked['soniox'])->toBe([NO_ROOM_START])->and($this->asked['groq'])->toBe([])->and($this->asked['assemblyai'])->toBe(0);
    })->with(['English' => ['en'], 'Urdu' => ['ur'], 'Arabic' => ['ar'], 'Auto' => [null]]);
});

describe('no other engine is free', function () {
    it('the recording waits for the room as before, and the owner is told', function (?string $language) {
        app(SettingsRepository::class)->set('routing.urdu_wait_hours', 24);
        ($this->groqFull)(72_000);
        $transcript = noRoomRecording($this, $language, 'assemblyai');
        $this->soniox = 400; // refuses this recording for good

        ($this->work)(1199);
        expect($transcript->refresh()->status)->toBe(TranscriptStatus::Pending)
            ->and($transcript->provider)->toBe('groq')
            ->and($transcript->error)->toBeNull()
            ->and($transcript->captureSession->status)->toBe(SessionStatus::Processing)
            ->and($transcript->captureSession->final_provider)->toBe('groq')
            ->and($this->asked['assemblyai'])->toBe(1)
            // A no is a no. Urdu and Auto may wait 24 hours for Groq here, and it names 20.
            ->and($this->asked['soniox'])->toHaveCount($language === null || in_array($language, ['ur', 'hi'], true) ? 0 : 1)
            ->and($transcript->captureSession->user->notifications()->get()->filter(fn ($n): bool => ActivityFeed::kindOf($n) === 'transcript_failed'))->toHaveCount(0)
            ->and(($this->alarm)('groq'))->toBeTrue();

        ($this->work)(2);
        expectOneText($transcript, 'groq');
    })->with('every language');

    it('the same when Groq is alone on the list, whoever else has a key', function (?string $language) {
        app(SettingsRepository::class)->set('routing.urdu_wait_hours', 24);
        ($this->lists)(['groq']);
        app(CredentialVault::class)->put('elevenlabs', 'api_key', 'el_test_key_1234567890');
        app(CredentialVault::class)->put('gemini', 'api_key', 'gemini_test_key_1234567890');
        elevenLabsHearsCustomers(lists: false); // both may hear: it is the list alone that keeps them out
        geminiHearsCustomers();
        ($this->groqFull)(72_000);
        $transcript = noRoomRecording($this, $language);

        ($this->work)(1199);
        expect($transcript->refresh()->status)->toBe(TranscriptStatus::Pending)->and($transcript->provider)->toBe('groq')
            ->and(($this->alarm)('groq'))->toBeTrue();
        ($this->work)(2);

        expectOneText($transcript, 'groq');
        expect($this->asked['assemblyai'])->toBe(0)->and($this->asked['soniox'])->toBe([])->and($this->elsewhere)->toBe([]);
    })->with('every language');

    it('none that the list does not name is asked after the last one of the list was full too', function (?string $language) {
        app(SettingsRepository::class)->set('routing.urdu_wait_hours', 24);
        app(CredentialVault::class)->put('elevenlabs', 'api_key', 'el_test_key_1234567890');
        app(CredentialVault::class)->put('gemini', 'api_key', 'gemini_test_key_1234567890');
        elevenLabsHearsCustomers(lists: false); // both may hear: it is the list alone that keeps them out
        geminiHearsCustomers();
        ($this->groqFull)(7_200);
        $this->soniox = 400;
        $transcript = noRoomRecording($this, $language, 'groq');

        ($this->work)(180);

        expectOneText($transcript, 'groq');
        expect($this->elsewhere)->toBe([]);
    })->with(['English' => ['en'], 'Arabic' => ['ar']]);

    it('one that may not hear customers is not free, also with its key and its name on the list', function (string $closed, ?string $language) {
        app(SettingsRepository::class)->set('routing.urdu_wait_hours', 24);
        ($this->lists)(['assemblyai', $closed, 'groq']); // the first one behind the one that refuses
        app(CredentialVault::class)->put($closed, 'api_key', "{$closed}_test_key_1234567890");
        ($this->groqFull)(7_200);
        $transcript = noRoomRecording($this, $language, 'assemblyai');

        ($this->work)(180);

        expectOneText($transcript, 'groq');
        expect($this->elsewhere)->toBe([])
            ->and(array_column($transcript->meta['route']['tried'], 'engine'))->not->toContain($closed)
            // The same way with its switch on: it is the switch that kept it out.
            ->and(array_column(EngineWait::listed(app(LanguageRouter::class), $transcript, $transcript->captureSession), 'value'))->not->toContain($closed);
        $closed === 'elevenlabs' ? elevenLabsHearsCustomers(lists: false) : geminiHearsCustomers();
        expect(array_column(EngineWait::listed(app(LanguageRouter::class), $transcript, $transcript->captureSession), 'value'))->toContain($closed);
    })->with(['ElevenLabs' => ['elevenlabs'], 'Google Gemini' => ['gemini']])->with(['English' => ['en'], 'Arabic' => ['ar'], 'Urdu' => ['ur'], 'Auto' => [null]]);

    it('one that was only busy is asked again, and writes it as soon as it is free', function (?string $language) {
        app(SettingsRepository::class)->set('routing.urdu_wait_hours', 6);
        ($this->groqFull)(72_000);
        $this->soniox = 429;
        $transcript = noRoomRecording($this, $language, 'assemblyai');

        ($this->work)(60);
        expect($transcript->refresh()->status)->toBe(TranscriptStatus::Pending)
            ->and(count($this->asked['soniox']))->toBeGreaterThan(3)->toBeLessThan(8)
            ->and(($this->alarm)('soniox'))->toBeTrue();
        $this->soniox = 200;
        ($this->work)(45);

        expectOneText($transcript, 'soniox');
        expect($this->asked['assemblyai'])->toBe(1)->and($this->asked['groq'])->toBe([]);
    })->with('every language');

    it('one that could not be reached for a moment is asked again too', function (string $language, string $error) {
        ($this->groqFull)(72_000);
        $this->soniox = $error;
        $transcript = noRoomRecording($this, $language, 'assemblyai');

        ($this->work)(1);
        expect($transcript->refresh()->status)->toBe(TranscriptStatus::Pending)->and($this->asked['soniox'])->toHaveCount(1);
        $this->soniox = 200;
        ($this->work)(14);

        expectOneText($transcript, 'soniox');
        expect($this->asked['soniox'])->toHaveCount(2);
    })->with(['English' => 'en', 'Arabic' => 'ar'])->with([
        'refused' => 'cURL error 7: Failed to connect to api.soniox.com port 443',
        'no connection in time' => 'cURL error 28: Connection timed out after 15001 milliseconds',
        'no connection in time, newer curl' => 'cURL error 28: Failed to connect to api.soniox.com port 443 after 15002 ms: Timeout was reached',
        'no address in time' => 'cURL error 28: Resolving timed out after 15000 milliseconds',
        'no TLS in time' => 'cURL error 28: SSL connection timeout',
    ]);

    it('one that hung is not asked again: it would hold the worker, and may have taken the sound', function () {
        ($this->groqFull)(7_200);
        $this->soniox = 'cURL error 28: Operation timed out after 60000 milliseconds with 0 bytes received';
        $transcript = noRoomRecording($this, 'en', 'assemblyai');

        ($this->work)(121);

        expectOneText($transcript, 'groq');
        expect($this->asked['soniox'])->toHaveCount(1);
    });

    it('one that hung before the wait is asked once more when the hours are over, before the recording fails', function (?string $language) {
        app(SettingsRepository::class)->set('routing.urdu_wait_hours', 6);
        ($this->groqFull)(72_000);
        $this->soniox = 'cURL error 28: Operation timed out after 60000 milliseconds with 0 bytes received';
        $transcript = noRoomRecording($this, $language, 'assemblyai');

        ($this->work)(5);
        $this->soniox = 200;
        ($this->work)(350);
        expect($transcript->refresh()->status)->toBe(TranscriptStatus::Pending)->and($transcript->provider)->toBe('groq')->and($this->asked['soniox'])->toHaveCount(1);
        ($this->work)(20);

        expectOneText($transcript, 'soniox');
        expect($this->asked['soniox'])->toHaveCount(2)->and($this->asked['assemblyai'])->toBe(1);
    })->with(['Urdu' => ['ur'], 'Auto' => [null]]);

    it('one that hung before the wait is asked once more when Groq then refuses the recording', function (string $language) {
        ($this->groqFull)(7_200);
        $this->soniox = 'cURL error 28: Operation timed out after 60000 milliseconds with 0 bytes received';
        $this->groqRefuses = true;
        $transcript = noRoomRecording($this, $language, 'assemblyai');

        ($this->work)(5);
        $this->soniox = 200;
        ($this->work)(135);

        expectOneText($transcript, 'soniox');
        expect($this->asked['soniox'])->toHaveCount(2);
    })->with(['English' => 'en', 'Arabic' => 'ar']);

    it('somebody waits for the page of the call: the last chance comes at once and only once', function (?string $language, string $error, bool $works) {
        app(SettingsRepository::class)->set('routing.urdu_wait_hours', 6);
        ($this->groqFull)(72_000);
        $this->soniox = $error;
        $transcript = noRoomRecording($this, $language, 'assemblyai');
        ($this->work)(4);
        $asked = count($this->asked['soniox']);
        expect($transcript->refresh()->status)->toBe(TranscriptStatus::Pending)->and($transcript->provider)->toBe('groq');

        $this->soniox = $works ? 200 : $error;
        expect(app(EngineWait::class)->hurry($transcript, 3))->toBeTrue();
        ($this->work)(12);

        expect($this->asked['soniox'])->toHaveCount($asked + 1)->and($this->asked['assemblyai'])->toBe(1);
        if ($works) {
            expectOneText($transcript, 'soniox');
        } else {
            expect($transcript->refresh()->status)->toBe(TranscriptStatus::Failed)
                ->and(count($transcript->meta['route']['tried']))->toBeLessThan(6)
                ->and($transcript->captureSession->user->notifications()->get()->filter(fn ($n): bool => ActivityFeed::kindOf($n) === 'transcript_failed'))->toHaveCount(1);
        }
    })->with(['Urdu' => ['ur'], 'Auto' => [null]])->with([
        'it hung' => 'cURL error 28: Operation timed out after 60000 milliseconds with 0 bytes received',
        'no connection in time' => 'cURL error 28: Connection timed out after 15001 milliseconds',
    ])->with(['and works again' => true, 'and still does' => false]);

    it('one that hung is asked once more also when it stands before Groq on the list', function (?string $language, array $list, bool $works) {
        ($this->lists)($list);
        app(SettingsRepository::class)->set('routing.urdu_wait_hours', 6);
        ($this->groqFull)(72_000);
        $this->soniox = $error = 'cURL error 28: Operation timed out after 60000 milliseconds with 0 bytes received';
        $transcript = noRoomRecording($this, $language, $list[0]);

        ($this->work)(350);
        expect($transcript->refresh()->status)->toBe(TranscriptStatus::Pending)->and($transcript->provider)->toBe('groq')->and($this->asked['soniox'])->toHaveCount(1);
        $this->soniox = $works ? 200 : $error;
        ($this->work)(1_500);

        expect($this->asked['soniox'])->toHaveCount(2);
        $works ? expectOneText($transcript, 'soniox') : expect($transcript->refresh()->status)->toBe(TranscriptStatus::Failed);
    })->with(['Urdu' => ['ur'], 'Auto' => [null]])->with([
        'Soniox first' => [['soniox', 'groq']],
        'Soniox second' => [['assemblyai', 'soniox', 'groq']],
    ])->with(['and works again' => true, 'and still hangs' => false]);

    it('one that works again after a few minutes writes it in the end, in every order of the list', function (array $list, string $engine, int|string $first, int|string $other, bool $hurry) {
        ($this->lists)($list);
        app(SettingsRepository::class)->set('routing.urdu_wait_hours', 6);
        ($this->groqFull)(72_000);
        [$this->assembly, $this->soniox] = $engine === 'soniox' ? [$other, $first] : [$first, $other]; // the other one stays as it is
        $transcript = noRoomRecording($this, 'ur', $list[0]);
        ($this->work)(4);
        expect($transcript->refresh()->status)->toBe(TranscriptStatus::Pending);

        $engine === 'soniox' ? $this->soniox = 200 : $this->assembly = 200;
        if ($hurry) {
            app(EngineWait::class)->hurry($transcript, 3);
        }
        ($this->work)($hurry ? 30 : 450);

        expectOneText($transcript, $engine);
        expect($this->asked['groq'])->toBe([])->and($this->asked['assemblyai'])->toBeLessThan(20)->and(count($this->asked['soniox']))->toBeLessThan(20);
    })->with('every order')->with(['Soniox works again' => 'soniox', 'AssemblyAI works again' => 'assemblyai'])->with([
        'it hung, the other is down' => [NO_ROOM_HUNG, 503, false],
        'it hung, the other is down, somebody waits' => [NO_ROOM_HUNG, 503, true],
        'both hung' => [NO_ROOM_HUNG, NO_ROOM_HUNG, false],
        'it was down, the other hung, somebody waits' => [503, NO_ROOM_HUNG, true],
        'it hung, the other refuses, somebody waits' => [NO_ROOM_HUNG, 402, true],
    ]);

    it('all of them hang or refuse to the end: it fails once, and the person can try again', function (?string $language) {
        app(SettingsRepository::class)->set('routing.urdu_wait_hours', 6);
        ($this->groqFull)(7_200);
        $this->soniox = 'cURL error 28: Operation timed out after 60000 milliseconds with 0 bytes received';
        $this->groqRefuses = true;
        $transcript = noRoomRecording($this, $language, 'assemblyai');

        ($this->work)(1_500);

        expect($transcript->refresh()->status)->toBe(TranscriptStatus::Failed)
            ->and($transcript->error)->toContain('(Tried: ')
            ->and(count($this->asked['soniox']))->toBeLessThan($language === 'en' ? 3 : 20)
            ->and($this->asked['assemblyai'])->toBe(1)
            ->and($transcript->captureSession->user->notifications()->get()->filter(fn ($n): bool => ActivityFeed::kindOf($n) === 'transcript_failed'))->toHaveCount(1);
    })->with(['English' => ['en'], 'Urdu' => ['ur']]);

    it('none that the list does not name is asked when Groq said it to this very recording', function (?string $language) {
        app(SettingsRepository::class)->set('routing.urdu_wait_hours', 0);
        app(CredentialVault::class)->put('elevenlabs', 'api_key', 'el_test_key_1234567890');
        app(CredentialVault::class)->put('gemini', 'api_key', 'gemini_test_key_1234567890');
        elevenLabsHearsCustomers(lists: false); // both may hear: it is the list alone that keeps them out
        geminiHearsCustomers();
        $this->groqFullUntil = now()->addHours(20); // nobody asked Groq before
        $this->soniox = 429;
        $transcript = noRoomRecording($this, $language, 'assemblyai');

        ($this->work)(15);

        expect($this->elsewhere)->toBe([])
            ->and($transcript->refresh()->status)->toBe(TranscriptStatus::Failed) // as before: the person can try again
            ->and($transcript->error)->toContain('(Tried: ');
    })->with(['English' => ['en'], 'Arabic' => ['ar'], 'Urdu' => ['ur'], 'Auto' => [null]]);

    it('for 20 hours: it ends with the text of Groq, and asks the busy one no more than each half hour', function () {
        ($this->groqFull)(72_000);
        $this->soniox = 429;
        $transcript = noRoomRecording($this, 'en', 'assemblyai');

        ($this->work)(1201);

        expectOneText($transcript, 'groq');
        expect(count($this->asked['soniox']))->toBeGreaterThan(30)->toBeLessThan(50)
            ->and(count($transcript->meta['route']['tried']))->toBeLessThan(4)
            ->and(UsageLedgerEntry::query()->pluck('provider')->all())->toBe(['groq']);
    });
});

describe('a long recording', function () {
    beforeEach(function () {
        noRoomPrep(6_000); // ten pieces
        // The room ends after the fourth piece.
        $this->groqSlow = function (int $n): void {
            if ($n === 4) {
                app(GroqPacer::class)->observe(GroqPacer::keyId(NO_ROOM_KEY), new Response(new PsrResponse(429, ['retry-after' => '72000'])));
            }
        };
    });

    it('half written at Groq when the room ends is written once, whole, by the next engine', function (string $language) {
        app(SettingsRepository::class)->set('routing.urdu_wait_hours', 0);
        $transcript = noRoomRecording($this, $language);

        ($this->work)(15);

        expectOneText($transcript, 'soniox');
        expect($this->asked['groq'])->toHaveCount(4)->and($this->asked['soniox'])->toHaveCount(1)
            ->and($transcript->text)->not->toContain('Groq wrote')
            ->and(UsageLedgerEntry::query()->pluck('provider')->all())->toBe(['soniox']);
    })->with(['English' => 'en', 'Arabic' => 'ar', 'Urdu' => 'ur']);

    it('half written at Groq goes on there with the next piece when nobody else was free: no piece is sent twice', function () {
        $this->soniox = 429;
        $transcript = noRoomRecording($this, 'en');

        ($this->work)(1201);

        expectOneText($transcript, 'groq');
        expect($this->asked['groq'])->toHaveCount(10)->and(array_unique($this->asked['groq']))->toHaveCount(10)
            ->and($transcript->text)->toContain('part 1.')->toContain('part 10.');
    });

    it('written slowly at Groq is not given up there for the hours that it waited for room', function () {
        noRoomPrep(18_000); // thirty pieces, each takes Groq 100 seconds: seven or eight in one run
        $this->groqSlow = function (int $n): void {
            Carbon::setTestNow(now()->addSeconds(100));
            if ($n === 12) {
                app(GroqPacer::class)->observe(GroqPacer::keyId(NO_ROOM_KEY), new Response(new PsrResponse(429, ['retry-after' => '72000'])));
            }
        };
        $this->soniox = 429;
        $transcript = noRoomRecording($this, 'en');
        $transcript->captureSession->update(['duration_ms' => 18_000_000]);
        $transcript->captureSession->recordings()->update(['duration_ms' => 18_000_000]);

        ($this->work)(1500);

        expectOneText($transcript, 'groq');
        expect($this->asked['groq'])->toHaveCount(30)->and(array_unique($this->asked['groq']))->toHaveCount(30);
    });
});

it('does not hold a person\'s own key to the plan of our account: Groq says itself what theirs may', function (?string $language) {
    app(SettingsRepository::class)->setMany(['groq.plan' => 'free', 'routing.urdu_wait_hours' => 0]); // ours: half an hour of sound an hour
    noRoomPrep(2_700);
    $transcript = noRoomRecording($this, $language, meta: ['own_key' => true]);
    $transcript->captureSession->user->forceFill(['transcription_key' => 'gsk_their_own_key_1234567890', 'transcription_key_provider' => 'groq'])->save();
    $transcript->captureSession->update(['duration_ms' => 2_700_000]);
    $transcript->captureSession->recordings()->update(['duration_ms' => 2_700_000]);

    ($this->work)(1);

    expectOneText($transcript, 'groq');
    expect(count($this->asked['groq']))->toBeGreaterThan(3)
        ->and($this->asked['soniox'])->toBe([])->and($this->asked['assemblyai'])->toBe(0);
})->with(['English' => ['en'], 'Urdu' => ['ur'], 'Arabic' => ['ar']]);

it('never leaves the person\'s own key', function (?string $language) {
    app(SettingsRepository::class)->set('routing.urdu_wait_hours', 24);
    $transcript = noRoomRecording($this, $language, meta: ['own_key' => true]);
    $transcript->captureSession->user->forceFill(['transcription_key' => 'gsk_their_own_key_1234567890', 'transcription_key_provider' => 'groq'])->save();
    app(GroqPacer::class)->observe(GroqPacer::keyId('gsk_their_own_key_1234567890'), new Response(new PsrResponse(429, ['retry-after' => '72000'])));

    ($this->work)(1199);
    expect($transcript->refresh()->status)->toBe(TranscriptStatus::Pending)->and($transcript->provider)->toBe('groq')
        // Their account is theirs: nothing of ours is full.
        ->and(($this->alarm)('groq'))->toBeFalse();
    ($this->work)(2);

    expectOneText($transcript, 'groq');
    expect($this->asked['assemblyai'])->toBe(0)->and($this->asked['soniox'])->toBe([]);
})->with(['English' => ['en'], 'Arabic' => ['ar'], 'Auto' => [null]]);

it('has the copy at the engine before deleted when Groq has no room and the third one writes it', function () {
    ($this->lists)(['soniox', 'groq', 'assemblyai']);
    $this->assembly = 200;
    $this->sonioxJob = ['id' => 'job_s', 'status' => 'error', 'error_message' => 'The job failed.'];
    ($this->groqFull)(72_000);
    $transcript = noRoomRecording($this, 'en', 'soniox');

    ($this->work)(40);

    expectOneText($transcript, 'assemblyai');
    expect($this->deleted)->toContain('/v1/transcriptions/job_s')->toContain('/v1/files/file_1')
        ->and(ProviderDeletion::query()->count())->toBe(0);
});

it('gives the finished first text of a recording on Auto when its second engine has no room', function () {
    ($this->groqFull)(72_000);
    $transcript = noRoomRecording($this, 'ar', meta: ['rerouted_from' => 'assemblyai', 'first_result' => ['provider' => 'assemblyai', 'sent_to' => 'groq', 'language' => 'ar', 'text' => 'Hello there.',
        'segments' => [['channel' => 1, 'speaker' => 'Speaker', 'start_ms' => 0, 'end_ms' => 900, 'text' => 'Hello there.']], 'meta' => []]]);

    ($this->work)(1);

    expectOneText($transcript, 'assemblyai');
    expect($this->asked['soniox'])->toBe([]);
});

it('sends a recording that was deleted while it waited to nobody', function () {
    ($this->groqFull)(72_000);
    $this->soniox = 429;
    $transcript = noRoomRecording($this, 'en');
    ($this->work)(5);
    $asked = count($this->asked['soniox']);
    $transcript->captureSession->delete();

    ($this->work)(1300);

    expect($this->asked['soniox'])->toHaveCount($asked)->and($this->asked['groq'])->toBe([])
        ->and($transcript->refresh()->status)->toBe(TranscriptStatus::Failed);
});

it('writes two recordings of the same second once each', function () {
    Model::preventLazyLoading(false); // as on the live server: stt:reconcile reads the sessions of its rows one by one
    ($this->groqFull)(72_000);
    [$one, $two] = [noRoomRecording($this, 'en'), noRoomRecording($this, 'ar')];
    TranscribeFinalJob::dispatch($one->id); // and one of them is queued twice

    ($this->work)(30);

    expectOneText($one, 'soniox');
    expectOneText($two, 'soniox');
    expect($this->asked['soniox'])->toHaveCount(2)->and(UsageLedgerEntry::query()->count())->toBe(2);
});

it('stays when the month\'s limit has no room for another engine', function () {
    ($this->lists)(['groq', 'assemblyai']);
    ($this->groqFull)(3_600);
    $transcript = noRoomRecording($this, 'en');
    // Ten minutes cost about 2 cents at Groq and 3 at AssemblyAI (UsageLedger): what is left is enough for one of them.
    $cost = fn (SttProviderKey $e): float => app(PlanLimits::class)->estimatedCost($transcript->captureSession, $e, PlanLimits::estimatedMinutes($transcript->captureSession, $e));
    expect($cost(SttProviderKey::Groq))->toBeLessThan($cost(SttProviderKey::AssemblyAi));
    app(SettingsRepository::class)->set('budget.monthly_usd', ($cost(SttProviderKey::Groq) + $cost(SttProviderKey::AssemblyAi)) / 2);

    ($this->work)(59);
    expect($transcript->refresh()->status)->toBe(TranscriptStatus::Pending)->and($this->asked['assemblyai'])->toBe(0);
    ($this->work)(2);

    expectOneText($transcript, 'groq');
});
