<?php

declare(strict_types=1);

use App\Enums\SttProviderKey;
use App\Enums\TranscriptErrorCode;
use App\Enums\TranscriptKind;
use App\Enums\TranscriptStatus;
use App\Filament\Admin\Pages\Dashboard;
use App\Jobs\EngineFallbackJob;
use App\Jobs\TranscribeFinalJob;
use App\Models\CaptureSession;
use App\Models\ProviderDeletion;
use App\Models\Transcript;
use App\Services\CredentialVault;
use App\Services\ProviderCopyEraser;
use App\Stt\Drivers\GeminiDriver;
use App\Stt\LanguageRouter;
use App\Stt\SttManager;
use Filament\Facades\Filament;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Sleep;
use Tests\Feature\Admin\Support\AdminTestHelpers;
use Tests\Feature\Api\Support\Fixtures;
use Tests\Feature\Api\Support\InteractsWithDeviceApi;

uses(InteractsWithDeviceApi::class, AdminTestHelpers::class);

/*
 * The copy a speech company keeps of a recording (audio or transcript) is deleted once its result is stored or its job
 * failed; a delete that failed is asked for again until the company confirms it, at every company that keeps a copy
 * (App\Services\ProviderCopyEraser, SttProvider::keepsCopy), and the admin sees how many are left.
 */

beforeEach(function () {
    Queue::fake();
    Sleep::fake();
    foreach (['assemblyai', 'elevenlabs', 'soniox', 'gemini', 'groq', 'azure'] as $company) {
        app(CredentialVault::class)->put($company, 'api_key', "{$company}_test_key_1234567890");
    }
    // Every delete the companies were asked for, and what they answer: 200, or $this->refuse.
    $this->deletes = [];
    $this->refuse = null;
    Http::fake(function (HttpRequest $request) {
        if ($request->method() !== 'DELETE') {
            return ($this->other ?? fn () => Http::response([], 500))($request);
        }
        $this->deletes[] = (string) parse_url($request->url(), PHP_URL_PATH);

        return is_callable($this->refuse) ? ($this->refuse)($request) : Http::response($this->refuse === null ? [] : ['error' => 'Ali said the price is fifty thousand'], $this->refuse ?? 200);
    });
    // A finished transcript of $engine whose copy nobody deleted yet.
    $this->finished = fn (SttProviderKey $engine, TranscriptStatus $status = TranscriptStatus::Completed, string $job = 'job_1'): Transcript => CaptureSession::factory()->create()->transcripts()->create([
        'kind' => TranscriptKind::Final, 'provider' => $engine->value, 'status' => $status, 'language' => 'en', 'submitted_at' => now()->subHour(),
        // An upload at Google has its own name.
        'provider_job_id' => $engine === SttProviderKey::Gemini ? "files/{$job}" : $job, 'provider_transcript_id' => $engine === SttProviderKey::Gemini ? null : "tr_{$job}",
    ]);
    $this->reconcile = fn () => $this->artisan('stt:reconcile')->assertSuccessful();
});

describe('every engine', function () {
    it('says that its company keeps a copy exactly when it asks for a delete', function (SttProviderKey $engine) {
        $driver = app(SttManager::class)->driver($engine);

        $driver->deleteRemote(($this->finished)($engine));

        expect($this->deletes !== [])->toBe($driver->keepsCopy());
    })->with(SttProviderKey::cases());

    it('has a delete that failed asked for again, where the company keeps a copy', function (SttProviderKey $engine, TranscriptStatus $status) {
        $transcript = ($this->finished)($engine, $status);
        $this->refuse = 503;

        ($this->reconcile)();

        $asked = count($this->deletes);
        if (! app(SttManager::class)->driver($engine)->keepsCopy()) {
            expect($asked)->toBe(0)->and(ProviderDeletion::query()->count())->toBe(0);

            return;
        }
        expect($asked)->toBeGreaterThan(0)->and($transcript->refresh()->provider_deleted_at)->toBeNull()->and(ProviderDeletion::query()->count())->toBe(1);

        // Not again before its time, then once more, and the time is written on the transcript.
        ($this->reconcile)();
        expect(count($this->deletes))->toBe($asked);
        $this->refuse = null;
        $this->travel(ProviderCopyEraser::FIRST_RETRY_MINUTES)->minutes();
        ($this->reconcile)();
        expect(count($this->deletes))->toBeGreaterThan($asked)->and($transcript->refresh()->provider_deleted_at)->not->toBeNull()->and(ProviderDeletion::query()->count())->toBe(0);

        $asked = count($this->deletes);
        $this->travel(1)->day();
        ($this->reconcile)();
        expect(count($this->deletes))->toBe($asked, 'a deleted copy is not asked for again');
    })->with(SttProviderKey::cases())->with([TranscriptStatus::Completed, TranscriptStatus::Failed]);
});

it('asks for every copy of a deleted recording, also after one company refused', function () {
    $first = ($this->finished)(SttProviderKey::Soniox, job: 'job_1');
    $first->replicate()->forceFill(['kind' => TranscriptKind::Alternate, 'provider' => SttProviderKey::AssemblyAi->value, 'provider_job_id' => 'job_2', 'provider_transcript_id' => 'tr_job_2'])->save();
    $first->replicate()->forceFill(['kind' => TranscriptKind::Alternate, 'provider' => SttProviderKey::Soniox->value, 'provider_job_id' => 'job_3', 'provider_transcript_id' => 'tr_job_3'])->save();
    // The first company does not answer, the others do.
    $this->refuse = fn (HttpRequest $request) => Http::response([], str_contains($request->url(), 'job_1') ? 503 : 200);

    // As the app deletes one for good (AccountEraser, WorkspaceEraser): into Trash, its media, then the row.
    $session = $first->captureSession;
    $session->delete();
    $session->purgeMedia();
    $session->forceDelete();

    // The rows are gone, so nothing could find a forgotten copy later: each was asked for, and the one refused waits.
    expect(implode(' ', $this->deletes))->toContain('job_1')->toContain('job_2')->toContain('job_3')
        ->and(Transcript::query()->count())->toBe(0)
        ->and(ProviderDeletion::query()->pluck('provider_job_id')->all())->toBe(['job_1']);
});

describe('a delete that keeps failing', function () {
    it('is still asked for the next day after three failures, and the admin sees it counted, without a word of the call', function () {
        $logged = '';
        Event::listen(MessageLogged::class, function (MessageLogged $event) use (&$logged): void {
            $logged .= $event->message.' '.json_encode($event->context).' '.(($event->context['exception'] ?? null) instanceof Throwable ? $event->context['exception']->getMessage() : '');
        });
        $transcript = ($this->finished)(SttProviderKey::Soniox);
        $eraser = app(ProviderCopyEraser::class);
        $this->refuse = 500;

        foreach ([0, 5, 10] as $minutes) {
            expect($eraser->stuck())->toBe([]);
            $this->travel($minutes)->minutes();
            ($this->reconcile)();
        }
        expect($this->deletes)->toHaveCount(6) // the transcription and its file, three times
            ->and($eraser->stuck())->toHaveCount(1)
            ->and($eraser->stuck()[0])->toMatchArray(['company' => SttProviderKey::Soniox->getLabel(), 'copies' => 1]);
        expect($logged)->toContain('soniox')->toContain('HTTP 500')->not->toContain('fifty')->not->toContain('Ali said')
            ->and((string) ProviderDeletion::query()->value('last_error'))->toBe('HTTP 500');

        $this->signInAsAdmin();
        Filament::setCurrentPanel('admin');
        $this->panelComponent(Dashboard::class)->assertSeeHtml('data-copies-not-deleted')->assertSee(SttProviderKey::Soniox->getLabel())->assertSee('1 copy');

        $this->travel(1)->day();
        $this->refuse = null;
        ($this->reconcile)();
        expect($transcript->refresh()->provider_deleted_at)->not->toBeNull()->and($eraser->stuck())->toBe([]);
        $this->panelComponent(Dashboard::class)->assertDontSeeHtml('data-copies-not-deleted');
    });

    it('is asked for once a day after a week, and is never given up', function () {
        $copy = ProviderDeletion::query()->create(['provider' => 'soniox', 'provider_job_id' => 'job_1', 'attempts' => 60, 'next_attempt_at' => now()]);
        $copy->forceFill(['created_at' => now()->subDays(40)])->save();
        $this->refuse = 500;

        ($this->reconcile)();

        expect($copy->refresh()->attempts)->toBe(61)->and($copy->next_attempt_at->diffInHours(now(), true))->toEqualWithDelta(24, 0.1);
        $this->travel(25)->hours();
        ($this->reconcile)();
        expect($this->deletes)->toHaveCount(2);
    });

    it('keeps the others going: a file goes although its job\'s delete is refused', function () {
        $transcript = ($this->finished)(SttProviderKey::Soniox);
        $this->refuse = fn (HttpRequest $request) => Http::response([], str_contains($request->url(), '/v1/files/') ? 200 : 500);

        expect(app(ProviderCopyEraser::class)->erase($transcript))->toBeFalse()
            ->and($this->deletes)->toBe(['/v1/transcriptions/job_1', '/v1/files/tr_job_1']);
    });

    it('asks Soniox once when it does not answer at all, and again for every id later', function () {
        $transcript = ($this->finished)(SttProviderKey::Soniox, job: 'job_1,job_2');
        $transcript->update(['provider_transcript_id' => 'file_1,file_2']);
        $this->refuse = fn () => throw new ConnectionException('cURL error 28: Operation timed out');

        expect(app(ProviderCopyEraser::class)->erase($transcript))->toBeFalse()->and($this->deletes)->toBe(['/v1/transcriptions/job_1']);

        $this->refuse = null;
        $this->deletes = [];
        $this->travel(ProviderCopyEraser::FIRST_RETRY_MINUTES)->minutes();
        ($this->reconcile)();
        expect($this->deletes)->toBe(['/v1/transcriptions/job_1', '/v1/transcriptions/job_2', '/v1/files/file_1', '/v1/files/file_2'])
            ->and($transcript->refresh()->provider_deleted_at)->not->toBeNull();
    });

    it('never counts as deleted what ElevenLabs keeps without having told us its id, and the admin sees it', function () {
        $transcript = ($this->finished)(SttProviderKey::ElevenLabs, TranscriptStatus::Failed);
        $transcript->update(['provider_transcript_id' => null]);
        $eraser = app(ProviderCopyEraser::class);

        foreach ([0, 5, 10] as $minutes) {
            $this->travel($minutes)->minutes();
            ($this->reconcile)();
        }
        expect($this->deletes)->toBe([])->and($transcript->refresh()->provider_deleted_at)->toBeNull()
            ->and($eraser->stuck()[0])->toMatchArray(['company' => SttProviderKey::ElevenLabs->getLabel(), 'copies' => 1]);

        // Its id becomes known: the same row on the list deletes the copy.
        $eraser->schedule(SttProviderKey::ElevenLabs, 'job_1', 'tr_late');
        $this->travel(ProviderCopyEraser::FIRST_RETRY_MINUTES)->minutes();
        ($this->reconcile)();
        expect($this->deletes)->toBe(['/v1/speech-to-text/transcripts/tr_late'])->and($transcript->refresh()->provider_deleted_at)->not->toBeNull()
            ->and($eraser->stuck())->toBe([]);
    });
});

describe('a copy no transcript names', function () {
    it('is queued when Soniox refused the start and then the delete, with a file and no job', function () {
        [$device] = $this->enroll();
        $session = $this->makeReadySession($device, Fixtures::audio(4000), ['language' => 'en', 'final_provider' => 'soniox']);
        $transcript = $session->transcripts()->create(['kind' => TranscriptKind::Final, 'provider' => 'soniox', 'status' => TranscriptStatus::Pending, 'language' => 'en']);
        $this->other = fn (HttpRequest $request) => str_ends_with($request->url(), '/v1/files') ? Http::response(['id' => 'file_1'], 201) : Http::response(['error' => 'refused'], 400);
        $this->refuse = 503;

        app()->call([new TranscribeFinalJob($transcript->id), 'handle']);

        expect(ProviderDeletion::query()->get(['provider', 'provider_job_id'])->toArray())->toBe([['provider' => 'soniox', 'provider_job_id' => 'files/file_1']]);
        $this->refuse = null;
        $this->deletes = [];
        $this->travel(ProviderCopyEraser::FIRST_RETRY_MINUTES)->minutes();
        ($this->reconcile)();
        expect($this->deletes)->toBe(['/v1/files/file_1'])->and(ProviderDeletion::query()->count())->toBe(0);
    });

    it('is queued when the delete of a double-checked clip fails at Soniox', function () {
        $clip = tempnam(sys_get_temp_dir(), 'clip');
        file_put_contents($clip, 'x');
        $this->other = fn (HttpRequest $request) => Http::response(match (true) {
            str_ends_with($request->url(), '/v1/files') => ['id' => 'file_2'],
            str_ends_with($request->url(), '/transcript') => ['tokens' => [], 'text' => ''],
            default => ['id' => 'job_2', 'status' => 'completed'],
        }, 200);
        $this->refuse = 503;

        try {
            app(SttManager::class)->driver(SttProviderKey::Soniox)->transcribeClip($clip, 2.0, 'en');
        } finally {
            unlink($clip);
        }

        expect(ProviderDeletion::query()->orderBy('id')->pluck('provider_job_id')->all())->toBe(['job_2', 'files/file_2']);
    });

    it('is asked for at Google until Google has deleted the upload itself', function () {
        app(ProviderCopyEraser::class)->schedule(SttProviderKey::Gemini, 'files/audio1', null);
        $this->refuse = 403;
        $this->travel(ProviderCopyEraser::FIRST_RETRY_MINUTES)->minutes();
        ($this->reconcile)();
        expect($this->deletes)->toBe(['/v1beta/files/audio1'])->and(ProviderDeletion::query()->count())->toBe(1);

        // Google answers 403 also for a file that is gone: after its 48 hours nobody asks.
        $this->travel(GeminiDriver::UPLOAD_HOURS)->hours();
        ($this->reconcile)();
        expect($this->deletes)->toHaveCount(1)->and(ProviderDeletion::query()->count())->toBe(0);
    });
});

it('asks for the copy of an engine that was given up when the next engine takes the recording over', function () {
    [$device] = $this->enroll();
    $session = $this->makeReadySession($device, Fixtures::audio(4000), ['language' => 'en', 'final_provider' => 'soniox']);
    $transcript = $session->transcripts()->create(['kind' => TranscriptKind::Final, 'provider' => 'soniox', 'status' => TranscriptStatus::Failed, 'language' => 'en',
        'error_code' => TranscriptErrorCode::ProviderTimeout->value, 'provider_job_id' => 'job_late', 'provider_transcript_id' => 'file_late', 'submitted_at' => now()->subHours(7)]);

    (new EngineFallbackJob($transcript->id))->handle(app(LanguageRouter::class));

    expect($transcript->refresh()->provider)->not->toBe('soniox')->and($transcript->provider_job_id)->toBeNull();
    $this->travel(ProviderCopyEraser::FIRST_RETRY_MINUTES)->minutes();
    ($this->reconcile)();
    expect($this->deletes)->toBe(['/v1/transcriptions/job_late', '/v1/files/file_late'])->and(ProviderDeletion::query()->count())->toBe(0)
        ->and($transcript->refresh()->provider_deleted_at)->toBeNull('the next engine has no copy deleted yet');
});
