<?php

declare(strict_types=1);

use App\Enums\TranscriptErrorCode;
use App\Enums\TranscriptKind;
use App\Enums\TranscriptStatus;
use App\Jobs\EngineFallbackJob;
use App\Jobs\TranscribeFinalJob;
use App\Models\ProviderDeletion;
use App\Models\Transcript;
use App\Services\CredentialVault;
use App\Services\EngineWait;
use App\Services\Health\AlarmKind;
use App\Services\Health\Alarms;
use App\Services\Health\ErrorAlerts;
use App\Services\ProviderCopyEraser;
use App\Services\SettingsRepository;
use App\Stt\EngineLimits;
use App\Stt\LanguageRouter;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Mail\Events\MessageSending;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\Feature\Api\Support\Fixtures;
use Tests\Feature\Api\Support\InteractsWithDeviceApi;

require_once __DIR__.'/../../Support/alarm_mails.php';

uses(InteractsWithDeviceApi::class);

/*
 * An engine took the recording, and its result cannot be read (stt:reconcile): the recording never stays "Transcribing".
 * A refused key fails that engine at once, anything else after the time limit for its length (EngineLimits). Then the
 * next engine takes the recording over, or the person can try again, and the copy the engine kept stays on the list of
 * deletes.
 */

const ENGINES_THAT_ANSWER_LATER = ['assemblyai', 'soniox'];

beforeEach(function () {
    Queue::fake();
    [$this->device, $this->token] = $this->enroll();
    $this->answer = null;
    $this->deletes = [];
    Http::fake(function (HttpRequest $request) {
        if ($request->method() === 'DELETE') {
            $this->deletes[] = (string) parse_url($request->url(), PHP_URL_PATH);
        }

        return match (true) {
            is_int($this->answer) => Http::response(['error' => 'Ali said the price is fifty thousand'], $this->answer),
            $this->answer === 'silent' => throw new ConnectionException('cURL error 28: Operation timed out for '.$request->url()),
            default => Http::response(['id' => 'job_1', 'status' => 'processing'], 200),
        };
    });
    // A recording [$engine] took [$minutes] ago; [$next] is the engine behind it.
    $this->taken = function (string $engine, int $minutes, ?string $next = 'groq', string $language = 'en'): Transcript {
        foreach (array_filter([$engine, $next]) as $company) {
            app(CredentialVault::class)->put($company, 'api_key', "{$company}_test_key_1234567890");
        }
        app(SettingsRepository::class)->set('routing.final', [$language => array_values(array_filter([$engine, $next]))]);
        $this->session = $this->makeReadySession($this->device, Fixtures::audio(4000), ['language' => $language, 'final_provider' => $engine]);

        return $this->session->transcripts()->create(['kind' => TranscriptKind::Final, 'provider' => $engine, 'status' => TranscriptStatus::Submitted, 'language' => $language,
            'provider_job_id' => 'job_1', 'provider_transcript_id' => 'file_1', 'submitted_at' => now()->subMinutes($minutes)]);
    };
    $this->reconcile = fn () => $this->artisan('stt:reconcile')->assertSuccessful();
    $this->handOver = function (Transcript $transcript): void {
        Queue::assertPushed(EngineFallbackJob::class, 1);
        (new EngineFallbackJob($transcript->id))->handle(app(LanguageRouter::class));
        $transcript->refresh();
    };
});

it('gives the recording to the next engine when no read worked until its time limit', function (string $engine, int|string $answer) {
    $transcript = ($this->taken)($engine, EngineLimits::finishMinutes(60_000) - 10);
    $this->answer = $answer;

    ($this->reconcile)();
    expect($transcript->refresh()->status)->toBe(TranscriptStatus::Submitted, 'a passing problem: asked again on the next run');
    Queue::assertNotPushed(EngineFallbackJob::class);

    $this->travel(11)->minutes();
    ($this->reconcile)();
    expect($transcript->refresh()->status)->toBe(TranscriptStatus::Failed)->and($transcript->error_code)->toBe(TranscriptErrorCode::ProviderTimeout->value);
    ($this->handOver)($transcript);

    expect($transcript->status)->toBe(TranscriptStatus::Pending)->and($transcript->provider)->toBe('groq')
        ->and($transcript->provider_job_id)->toBeNull()->and($transcript->provider_deleted_at)->toBeNull()
        ->and(ProviderDeletion::query()->pluck('provider_job_id')->all())->toBe(['job_1']);
    Queue::assertPushed(TranscribeFinalJob::class);

    // The copy goes once the engine answers again.
    [$this->answer, $this->deletes] = [null, []];
    $this->travel(ProviderCopyEraser::FIRST_RETRY_MINUTES)->minutes();
    ($this->reconcile)();
    expect($this->deletes)->not->toBe([])->and(ProviderDeletion::query()->count())->toBe(0);
})->with(ENGINES_THAT_ANSWER_LATER)->with([429, 500, 'silent']);

it('does so at once when the engine refuses the key, has no credit for us or knows no such job', function (string $engine, int $answer) {
    $transcript = ($this->taken)($engine, 11);
    $this->answer = $answer;

    ($this->reconcile)();

    expect($transcript->refresh()->status)->toBe(TranscriptStatus::Failed)->and($transcript->error_code)->toBe(TranscriptErrorCode::ProviderRejected->value);
    ($this->handOver)($transcript);
    expect($transcript->status)->toBe(TranscriptStatus::Pending)->and($transcript->provider)->toBe('groq');
})->with(ENGINES_THAT_ANSWER_LATER)->with([401, 402, 403, 404]);

it('tells the owner once, in one mail, that an engine has no credit for us when it was met while a result was read', function (string $engine) {
    config(['echoledger.alerts.email' => 'owner@example.test']);
    ($this->taken)($engine, 11);
    $this->answer = 402;

    ($this->reconcile)();
    expect(ErrorAlerts::isOpen(Alarms::companyKey($engine, AlarmKind::NoCredit)))->toBeTrue();
    expect(alarmMails())->toBe([], 'no recording waits for a mail');

    // The copy it keeps could not be deleted either: the same account, the same problem, no mail of its own.
    $this->artisan('echoledger:alarms');
    $this->artisan('echoledger:alarms');
    expect(alarmMails())->toHaveCount(1)->and(alarmMails()[0]['lines'][0])->toContain('takes nothing more from us');
    expectThreeLines(alarmMails()[0]);
})->with(ENGINES_THAT_ANSWER_LATER);

it('tells of each thing that went wrong at an engine, not only of the first one', function (string $engine) {
    config(['echoledger.alerts.email' => 'owner@example.test']);
    ($this->taken)($engine, 361);
    $this->answer = 500;

    ($this->reconcile)();

    // Its result could not be read, and its copy could not be deleted: two things to look at.
    expect(ErrorAlerts::isOpen("refused:{$engine}:result"))->toBeTrue()->and(ErrorAlerts::isOpen("refused:{$engine}:copy"))->toBeTrue()
        ->and(alarmMails())->toHaveCount(2);
    foreach (alarmMails() as $mail) {
        expectThreeLines($mail);
    }
    // The same at another engine is one more.
    $other = $engine === 'soniox' ? 'assemblyai' : 'soniox';
    ErrorAlerts::companyRefused($other, 'result', new RuntimeException('any'), "A result at {$other} could not be read.");
    expect(alarmMails())->toHaveCount(3);
})->with(ENGINES_THAT_ANSWER_LATER);

it('says nothing of our account when an engine is only busy while a result is read', function (string $engine) {
    config(['echoledger.alerts.email' => 'owner@example.test']);
    ($this->taken)($engine, 11);
    $this->answer = 429;

    ($this->reconcile)();

    foreach ([AlarmKind::NoRoom, AlarmKind::NoCredit, AlarmKind::BadKey] as $kind) {
        expect(ErrorAlerts::isOpen(Alarms::companyKey($engine, $kind)))->toBeFalse($kind->value);
    }
})->with(ENGINES_THAT_ANSWER_LATER);

it('lets the recording go on before anybody is told that a result could not be read', function (int $answer, int $minutes) {
    config(['echoledger.alerts.email' => 'owner@example.test']);
    $transcript = ($this->taken)('soniox', $minutes);
    $this->answer = $answer;
    $meanwhile = [];
    Event::listen(MessageSending::class, function () use (&$meanwhile, $transcript): void {
        $meanwhile[] = [Transcript::query()->findOrFail($transcript->id)->status, Queue::pushed(EngineFallbackJob::class)->count()];
    });

    ($this->reconcile)();

    expect($meanwhile)->not->toBe([])->and($meanwhile[0])->toBe([TranscriptStatus::Failed, 1]);
})->with([[404, 11], [500, 361]]);

it('does so at once when the engine\'s key was taken away', function (string $engine) {
    $transcript = ($this->taken)($engine, 11);
    app(CredentialVault::class)->forget($engine, 'api_key');

    ($this->reconcile)();

    expect($transcript->refresh()->error_code)->toBe(TranscriptErrorCode::ProviderNotConfigured->value)
        ->and(ProviderDeletion::query()->pluck('provider_job_id')->all())->toBe(['job_1']);
    ($this->handOver)($transcript);
    expect($transcript->provider)->toBe('groq');
})->with(ENGINES_THAT_ANSWER_LATER);

it('fails the recording when no engine is behind it, keeps the copy on the list, and lets the person try again', function (string $engine, int $answer, int $minutes) {
    $transcript = ($this->taken)($engine, $minutes, next: null);
    $this->answer = $answer;

    ($this->reconcile)();
    ($this->handOver)($transcript->refresh());

    expect($transcript->status)->toBe(TranscriptStatus::Failed)->and($transcript->error)->toContain('(Tried: ')
        ->and(ProviderDeletion::query()->pluck('provider_job_id')->all())->toBe(['job_1']);
    $this->asToken($this->token)->postJson("/api/sessions/{$this->session->id}/retranscribe", ['language' => 'en'])->assertStatus(202);
    expect($transcript->refresh()->status)->toBe(TranscriptStatus::Pending)->and($transcript->provider_job_id)->toBeNull()
        ->and(ProviderDeletion::query()->count())->toBe(1);
})->with(ENGINES_THAT_ANSWER_LATER)->with([[401, 11], [500, 361]]);

it('counts an Urdu recording\'s wait from when its engine took it, so the next engine is not six more hours away', function () {
    $transcript = ($this->taken)('assemblyai', 361, language: 'ur');
    $this->answer = 500;

    ($this->reconcile)();
    ($this->handOver)($transcript->refresh());

    expect($transcript->provider)->toBe('groq')->and($transcript->meta['route']['backup_reason'])->toBe(EngineWait::WAITED);
});

it('keeps an Urdu recording waiting when the admin chose a longer wait', function () {
    app(SettingsRepository::class)->set('routing.urdu_wait_hours', 24);
    $transcript = ($this->taken)('assemblyai', 361, language: 'ur');
    $this->answer = 500;

    ($this->reconcile)();

    expect($transcript->refresh()->status)->toBe(TranscriptStatus::Pending)->and($transcript->provider)->toBe('assemblyai')
        ->and(ProviderDeletion::query()->pluck('provider_job_id')->all())->toBe(['job_1']);
    Queue::assertNotPushed(EngineFallbackJob::class);
});

it('writes neither the engine\'s answer nor a key into the log', function (int|string $answer, int $minutes) {
    $logged = '';
    Event::listen(MessageLogged::class, function (MessageLogged $event) use (&$logged): void {
        $logged .= $event->message.' '.json_encode($event->context).' '.(($event->context['exception'] ?? null) instanceof Throwable ? $event->context['exception']->getMessage() : '')."\n";
    });
    $transcript = ($this->taken)('assemblyai', $minutes);
    $this->answer = $answer;

    ($this->reconcile)();

    expect($logged)->toContain('A result at assemblyai could not be read')->not->toContain('fifty')->not->toContain('test_key')->not->toContain('job_1')
        ->and((string) $transcript->refresh()->error)->not->toContain('fifty');
})->with([[500, 11], [401, 11], ['silent', 361]]);

it('does not write the time of a delete on the job of the engine that took over meanwhile', function () {
    $transcript = ($this->taken)('assemblyai', 11);
    $before = Transcript::query()->findOrFail($transcript->id);
    $transcript->update(['provider' => 'soniox', 'provider_job_id' => 'job_2']);

    expect(app(ProviderCopyEraser::class)->eraseAndMark($before))->toBeTrue()
        ->and($this->deletes)->toBe(['/v2/transcript/job_1'])
        ->and($transcript->refresh()->provider_deleted_at)->toBeNull();
});
