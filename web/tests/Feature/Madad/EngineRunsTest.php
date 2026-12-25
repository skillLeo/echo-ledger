<?php

declare(strict_types=1);

use App\Enums\TranscriptKind;
use App\Enums\TranscriptStatus;
use App\Filament\Admin\Pages\AccuracyLab as LabPage;
use App\Filament\Resources\CaptureSessions\Pages\ViewCaptureSession;
use App\Jobs\MakeTranscriptViewsJob;
use App\Jobs\ProcessSttWebhookJob;
use App\Jobs\TranscribeFinalJob;
use App\Models\AccountExport;
use App\Models\CaptureSession;
use App\Models\EngineRun;
use App\Models\ProviderDeletion;
use App\Models\Transcript;
use App\Models\UsageLedgerEntry;
use App\Models\User;
use App\Models\WebhookEvent;
use App\Models\Workspace;
use App\Services\Accounts\AccountEraser;
use App\Services\Accounts\AccountExporter;
use App\Services\Accuracy\AccuracyLab;
use App\Services\Accuracy\EnginePick;
use App\Services\Accuracy\EngineRuns;
use App\Services\CredentialVault;
use App\Services\EngineComparison;
use App\Services\RetentionPolicy;
use App\Services\SettingsRepository;
use App\Services\Storage\RecordingFiles;
use App\Services\TranscriptStore;
use App\Services\Views\TranscriptConverter;
use App\Services\Workspaces\WorkspaceEraser;
use App\Services\Workspaces\Workspaces;
use App\Stt\Data\NormalizedTranscript;
use App\Stt\LanguageRouter;
use App\Stt\SttManager;
use Filament\Facades\Filament;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Tests\Feature\Admin\Support\AdminTestHelpers;

uses(AdminTestHelpers::class);

/*
 * Two versions of one engine on one recording (Compare engines, Accuracy Lab): both results stand side by side, each with
 * its text, cost, minutes and score. The recording's transcripts hold one run per engine, so a finished run moves into
 * `engine_runs` before the next version starts, and a version picked while another runs waits there for its turn.
 */

const RUNS_V2 = 'azure_mai:MAI-Transcribe-2';
const RUNS_V25 = 'azure_mai:MAI-Transcribe-2.5';

beforeEach(function () {
    $this->provesOnSignIn = true;
    Filament::setCurrentPanel('app');
    $this->admin = $this->signInAsAdmin();
    app(CredentialVault::class)->put('azure', 'api_key', 'azure_test_key_1234567890');
    app(SettingsRepository::class)->set('azure.endpoint', 'https://speech.example.cognitiveservices.azure.com');
    $this->session = $this->sessionWithTranscript($this->admin, [['channel' => 1, 'speaker' => 'Me', 'start_ms' => 0, 'end_ms' => 1000, 'text' => 'first words']],
        ['status' => 'completed', 'language' => 'en', 'duration_ms' => 600_000], transcript: ['language' => 'en']);
    $this->readyRecording($this->session, str_repeat('o', 4096))->update(['channels' => 1]);
    $this->comparison = app(EngineComparison::class);
});

/** What each version of the engine answers; [$fails] names the versions that refuse. */
function runsAnswer(array $fails = []): void
{
    Http::fake(['speech.example.cognitiveservices.azure.com/*' => function (Request $request) use ($fails) {
        $newer = str_contains($request->body(), 'MAI-Transcribe-2.5');
        if (in_array($newer ? RUNS_V25 : RUNS_V2, $fails, true)) {
            return Http::response(['error' => ['message' => 'refused']], 400);
        }

        return Http::response(['phrases' => [['offsetMilliseconds' => 0, 'durationMilliseconds' => 900,
            'text' => $newer ? 'the invoice is ready today' : 'the invoice is reddy', 'words' => []]]]);
    }]);
}

/** @return list<Transcript> */
function runsStart(object $test, string ...$picks): array
{
    return $test->comparison->start($test->session, array_map(EnginePick::parse(...), $picks), 'en');
}

/** Each result as "version: status". */
function runsShown(object $test): array
{
    return array_map(fn (array $r): string => $r['model'].': '.$r['status'], $test->comparison->results($test->session->refresh()));
}

function runsFinish(Transcript $run, string $text = 'the invoice is reddy', string $job = 'job-1'): Transcript
{
    $run->forceFill(['status' => TranscriptStatus::Submitted, 'provider_job_id' => $job, 'attempts' => 1, 'submitted_at' => now()])->save();
    app(TranscriptStore::class)->complete($run, new NormalizedTranscript($text, []));

    return $run->refresh();
}

/** A finished run of [$pick] that stands beside another version, made without an engine. */
function runsKept(object $test, string $text = 'the invoice is reddy'): EngineRun
{
    Queue::fake();
    $first = runsFinish(runsStart($test, RUNS_V2)[0], $text);
    runsStart($test, RUNS_V25);

    return $test->session->engineRuns()->findOrFail($first->id);
}

function runsLedger(object $test)
{
    return UsageLedgerEntry::query()->withoutGlobalScopes()->where('capture_session_id', $test->session->id);
}

it('shows two versions of one engine side by side, each with its text, cost, minutes and score', function () {
    runsAnswer();
    app(AccuracyLab::class)->setReference($this->session, 'the invoice is ready today');

    $runs = runsStart($this, RUNS_V2, RUNS_V25);

    expect($runs)->toHaveCount(2)->and(array_column($runs, 'id'))->toBe(array_column($this->comparison->results($this->session), 'id'));
    [$old, $new] = $this->comparison->results($this->session);
    expect($old)->toMatchArray(['label' => 'Azure Speech (MAI-Transcribe)', 'model' => 'MAI-Transcribe-2', 'status' => 'completed', 'text' => 'Speaker: the invoice is reddy', 'minutes' => 10.0])
        ->and($new)->toMatchArray(['label' => 'Azure Speech (MAI-Transcribe)', 'model' => 'MAI-Transcribe-2.5', 'status' => 'completed', 'text' => 'Speaker: the invoice is ready today', 'minutes' => 10.0])
        ->and($old['cost_usd'])->toBeGreaterThan(0.0)->and($new['cost_usd'])->toBeGreaterThan(0.0)
        ->and($old['score']['wer'])->toBe(0.4)->and($new['score']['wer'])->toBe(0.0);
    // One row of the ledger for each run, as when it finished.
    expect(runsLedger($this)->pluck('transcript_id')->sort()->values()->all())->toBe(collect($runs)->pluck('id')->sort()->values()->all());

    // The Lab names both, and the page of the recording shows both.
    $english = app(AccuracyLab::class)->report($this->admin->current_workspace_id);
    expect(collect($english['languages'][0]['engines'])->pluck('wer', 'provider')->all())->toBe([RUNS_V25 => 0.0, RUNS_V2 => 0.4])
        ->and(array_keys($english['recordings'][0]['scores']))->toEqualCanonicalizing([RUNS_V2, RUNS_V25]);
    $page = $this->panelComponent(ViewCaptureSession::class, ['record' => $this->session->id])->assertActionVisible('engine_results')->mountAction('engine_results');
    expect($this->modalHtml($page))->toContain('MAI-Transcribe-2.5')->toContain('the invoice is reddy')->toContain('the invoice is ready today')
        ->toContain('Word error rate 40.0%')->toContain('Word error rate 0.0%');
    $this->get(LabPage::getUrl(panel: 'admin'))->assertOk()
        ->assertSeeInOrder(['Reference recordings', 'MAI-Transcribe-2.5:', '0.0%', 'MAI-Transcribe-2:', '40.0%']);
});

it('lets the second version wait without words, and starts it once when the first has ended', function () {
    Queue::fake();
    [$first, $second] = runsStart($this, RUNS_V2, RUNS_V25);

    expect($first)->not->toBeInstanceOf(EngineRun::class)
        ->and($second)->toBeInstanceOf(EngineRun::class)->and($second->text)->toBeNull()->and($second->status)->toBe(TranscriptStatus::Pending)
        ->and(runsShown($this))->toBe(['MAI-Transcribe-2: pending', 'MAI-Transcribe-2.5: pending'])
        ->and(array_column($this->comparison->results($this->session), 'waits'))->toBe([false, true]);
    Queue::assertPushed(TranscribeFinalJob::class, 1);

    // Asked for while the first one runs, by the clock or by its own job: it still waits.
    $first->forceFill(['status' => TranscriptStatus::Processing])->save();
    app(EngineRuns::class)->next($this->session->id);
    app(EngineRuns::class)->afterRun($first->id);
    $this->artisan('stt:reconcile')->assertSuccessful();
    Queue::assertPushed(TranscribeFinalJob::class, 1);

    runsFinish($first);
    foreach (range(1, 3) as $again) {
        app(EngineRuns::class)->afterRun($first->id);
        app(EngineRuns::class)->next($this->session->id);
    }
    Queue::assertPushed(TranscribeFinalJob::class, 2);
    Queue::assertPushed(TranscribeFinalJob::class, fn (TranscribeFinalJob $job): bool => $job->transcriptId === $second->id);
    expect($this->session->trials()->sole()->id)->toBe($second->id)
        ->and(runsShown($this))->toBe(['MAI-Transcribe-2: completed', 'MAI-Transcribe-2.5: pending'])
        ->and($this->comparison->results($this->session)[0]['text'])->toBe('the invoice is reddy');
});

it('starts the second version after a first one that failed, and shows why that one did', function () {
    runsAnswer(fails: [RUNS_V2]);

    runsStart($this, RUNS_V2, RUNS_V25);

    expect(runsShown($this))->toBe(['MAI-Transcribe-2: failed', 'MAI-Transcribe-2.5: completed'])
        ->and($this->comparison->results($this->session)[0]['error'])->not->toBeEmpty()
        ->and(runsLedger($this)->count())->toBe(1);
});

it('starts the second version when the first one ends by webhook', function () {
    Queue::fake();
    app(CredentialVault::class)->put('elevenlabs', 'api_key', 'el_test_key_1234567890');
    Http::fake(['*' => Http::response([])]);
    [$first, $second] = runsStart($this, 'elevenlabs:scribe_v2', 'elevenlabs:scribe_v3');
    $first->forceFill(['status' => TranscriptStatus::Submitted, 'provider_job_id' => 'job-1', 'attempts' => 1, 'submitted_at' => now()])->save();
    $event = WebhookEvent::query()->create(['provider' => 'elevenlabs', 'idempotency_key' => 'k1', 'transcript_id' => $first->id, 'status' => 'received',
        'payload' => ['data' => ['transcription' => ['transcription_id' => 't1', 'text' => 'the invoice', 'language_code' => 'en', 'words' => []]]]]);

    (new ProcessSttWebhookJob($event->id))->handle(app(SttManager::class), app(TranscriptStore::class));

    expect($this->session->engineRuns()->sole()->id)->toBe($first->id)
        ->and($this->session->trials()->sole()->id)->toBe($second->id);
    Queue::assertPushed(TranscribeFinalJob::class, 2);
});

it('never leaves a version waiting: the clock starts it when the run before it is gone or its job was lost', function (Closure $lost) {
    Queue::fake();
    [$first, $second] = runsStart($this, RUNS_V2, RUNS_V25);
    $lost($first);

    // Not in the moment a run ends: its own job still finishes with it.
    $this->travel(5)->minutes();
    $this->artisan('stt:reconcile')->assertSuccessful();
    $this->artisan('stt:reconcile')->assertSuccessful();

    expect($this->session->trials()->where('id', $second->id)->exists())->toBeTrue();
    Queue::assertPushed(TranscribeFinalJob::class, fn (TranscribeFinalJob $job): bool => $job->transcriptId === $second->id);
    expect(Queue::pushed(TranscribeFinalJob::class, fn (TranscribeFinalJob $job): bool => $job->transcriptId === $second->id))->toHaveCount(1);
})->with([
    'deleted' => [fn (Transcript $first) => $first->delete()],
    'failed' => [fn (Transcript $first) => $first->update(['status' => TranscriptStatus::Failed])],
]);

it('starts nothing for a recording in Trash, and goes on once it is restored', function () {
    Queue::fake();
    [$first, $second] = runsStart($this, RUNS_V2, RUNS_V25);
    $this->session->delete();
    $first->update(['status' => TranscriptStatus::Failed]);
    $this->travel(5)->minutes();
    $this->artisan('stt:reconcile')->assertSuccessful();
    Queue::assertPushed(TranscribeFinalJob::class, 1);

    app(RetentionPolicy::class)->restore($this->session->fresh() ?? CaptureSession::onlyTrashed()->findOrFail($this->session->id));
    $this->artisan('stt:reconcile')->assertSuccessful();
    expect($this->session->trials()->sole()->id)->toBe($second->id);
});

it('lets the same version again replace its own earlier run only', function () {
    $kept = runsKept($this);
    $newer = runsFinish($this->session->trials()->sole(), 'the invoice is ready today', 'job-2');
    expect(runsShown($this))->toBe(['MAI-Transcribe-2: completed', 'MAI-Transcribe-2.5: completed']);

    // The older version again: its old result goes, the newer version's stays.
    [$again] = runsStart($this, RUNS_V2);
    expect(EngineRun::query()->whereKey($kept->id)->exists())->toBeFalse()
        ->and($this->session->engineRuns()->sole()->id)->toBe($newer->id)
        ->and($this->session->trials()->sole()->id)->toBe($again->id)
        ->and(runsShown($this))->toBe(['MAI-Transcribe-2.5: completed', 'MAI-Transcribe-2: pending']);

    // Once more while it waits at its engine: still one of each.
    runsStart($this, RUNS_V2);
    runsStart($this, RUNS_V2, RUNS_V2);
    expect(runsShown($this))->toBe(['MAI-Transcribe-2.5: completed', 'MAI-Transcribe-2: pending'])
        ->and($this->session->engineRuns()->count())->toBe(1);
});

it('counts every run once, and has the copy at the engine\'s company erased', function () {
    $kept = runsKept($this);

    expect(runsLedger($this)->sole()->transcript_id)->toBe($kept->id)
        ->and($this->comparison->results($this->session)[0]['cost_usd'])->toBe(round((float) runsLedger($this)->sole()->cost_usd, 4))
        ->and(ProviderDeletion::query()->where('provider', 'azure_mai')->where('provider_job_id', 'job-1')->count())->toBe(1);

    // A copy that is gone already is not asked for again.
    $second = runsFinish($this->session->trials()->sole(), 'the invoice', 'job-2');
    $second->update(['provider_deleted_at' => now()]);
    runsStart($this, RUNS_V2);
    expect(ProviderDeletion::query()->where('provider_job_id', 'job-2')->exists())->toBeFalse()
        ->and(runsLedger($this)->count())->toBe(2);
});

it('still shows a comparison run from before, beside the new one', function () {
    Queue::fake();
    $old = $this->session->allTranscripts()->create(['kind' => TranscriptKind::Trial, 'provider' => 'azure_mai', 'status' => TranscriptStatus::Completed,
        'language' => 'en', 'text' => 'an old run', 'segments' => [], 'meta' => ['comparison' => true], 'completed_at' => now()]);
    expect($this->comparison->results($this->session)[0])->toMatchArray(['id' => $old->id, 'text' => 'an old run']);

    runsStart($this, RUNS_V25);
    expect(array_column($this->comparison->results($this->session), 'text'))->toBe(['an old run', '']);
});

it('makes a kept run the transcript or its engine the first one, as any run', function () {
    $settings = app(SettingsRepository::class);
    $settings->set('azure.model', 'MAI-Transcribe-2');
    $settings->set('routing.final', [...LanguageRouter::DEFAULT_FINAL_ROUTES, 'en' => ['groq', 'azure_mai']]);
    $kept = runsKept($this);
    $final = $this->session->finalTranscript->id;
    $page = fn () => $this->panelComponent(ViewCaptureSession::class, ['record' => $this->session->id]);

    $page()->call('pickEngine', $kept->id);
    expect($settings->get('routing.final')['en'][0])->toBe('azure_mai');

    $page()->call('useEngineRun', $kept->id)->assertNotified('That version is now the transcript');
    $this->session->refresh()->unsetRelations();
    expect($this->session->finalTranscript)->id->toBe($kept->id)->text->toBe('the invoice is reddy')->search_text->toBe('the invoice is reddy')->attempts->toBe(1)
        ->and($this->session->transcripts()->where('kind', TranscriptKind::Alternate->value)->sole()->id)->toBe($final)
        ->and($this->session->final_provider)->toBe('azure_mai')
        ->and($this->session->engineRuns()->exists())->toBeFalse()
        // The other version's run stays what it was.
        ->and(runsShown($this))->toBe(['MAI-Transcribe-2.5: pending']);
    // Used a moment ago by another click: nothing happens twice.
    expect(fn () => $this->comparison->useAsTranscript($kept))->toThrow(RuntimeException::class);
    expect($this->session->finalTranscript()->sole()->id)->toBe($kept->id);
});

it('starts the version that waits when the first one becomes the transcript', function () {
    Queue::fake();
    [$first, $second] = runsStart($this, RUNS_V2, RUNS_V25);
    $this->comparison->useAsTranscript(runsFinish($first));

    expect($this->session->finalTranscript()->sole()->id)->toBe($first->id)
        ->and($this->session->trials()->sole()->id)->toBe($second->id)
        ->and($this->session->engineRuns()->exists())->toBeFalse();
});

it('scores a kept run again for a new reference, its Roman Urdu view too, and applies its win', function () {
    $this->session->update(['language' => 'ur']);
    $kept = runsKept($this, 'میں کل invoice بھیجوں گا');
    $kept->forceFill(['language' => 'ur', 'segments' => [['channel' => 1, 'speaker' => 'Me', 'start_ms' => 0, 'end_ms' => 900, 'text' => 'میں کل invoice بھیجوں گا']]])->save();
    app(CredentialVault::class)->put('anthropic', 'api_key', 'sk-ant-test-key-1234567890');
    $lab = app(AccuracyLab::class);
    $lab->setReference($this->session, 'میں کل invoice بھیجوں گا', 'main kal invoice bhejun ga', 'en');

    $lab->scoreSession($this->session->refresh());
    expect($kept->refresh()->meta['score'])->toMatchArray(['roman_pending' => true])->and($kept->meta['score']['original']['wer'])->toEqual(0.0);

    // The view is made for a kept run as for a transcript, and is scored then.
    $converter = Mockery::mock(TranscriptConverter::class);
    $converter->shouldReceive('convert')->andReturn(['lines' => [0 => ['roman' => 'main kal invoice bhejun ga', 'english' => 'I will send the invoice tomorrow']], 'model' => 'm', 'input_tokens' => 0, 'output_tokens' => 0]);
    app()->instance(TranscriptConverter::class, $converter);
    Queue::assertPushed(MakeTranscriptViewsJob::class, fn (MakeTranscriptViewsJob $job): bool => $job->transcriptId === $kept->id);
    app()->call([new MakeTranscriptViewsJob($kept->id, $kept->meta['views']['run']), 'handle']);
    $lab->scoreSession($this->session->refresh());
    expect($kept->refresh()->meta['views']['status'])->toBe('ready')
        ->and($kept->meta['score']['roman']['wer'])->toEqual(0.0)
        ->and($kept->meta['score'])->not->toHaveKey('roman_pending');

    app(SettingsRepository::class)->set('azure.model', 'MAI-Transcribe-2');
    expect($lab->useWinners($this->admin->current_workspace_id))->toBe([['language' => 'English', 'provider' => 'Azure Speech (MAI-Transcribe) · MAI-Transcribe-2']]);
});

describe('the words of a kept run', function () {
    beforeEach(function () {
        $this->kept = runsKept($this, 'SECRET-WORDS of the caller');
    });

    it('are encrypted in the table, and readable to the server', function () {
        $row = json_encode((array) DB::table('engine_runs')->where('id', $this->kept->id)->sole());

        expect($row)->not->toContain('SECRET-WORDS')
            ->and($this->kept->text)->toBe('SECRET-WORDS of the caller')
            ->and(Schema::getColumnListing('engine_runs'))->not->toContain('search_text');
    });

    it('belong to the workspace of the recording', function () {
        expect($this->kept->workspace_id)->toBe($this->session->workspace_id)
            ->and(EngineRun::query()->whereKey($this->kept->id)->exists())->toBeTrue();
        $this->signInAsAdmin();
        expect(EngineRun::query()->whereKey($this->kept->id)->exists())->toBeFalse();
    });

    it('are gone when Trash is emptied, the ones that wait too', function () {
        runsStart($this, RUNS_V25, RUNS_V2, 'azure_mai');
        expect($this->session->engineRuns()->count())->toBeGreaterThan(0);
        $this->session->delete();
        $this->travel(CaptureSession::binHours() + 1)->hours();
        unscoped(fn (): int => app(RetentionPolicy::class)->emptyBin()); // the clock, with nobody signed in

        expect(DB::table('engine_runs')->count())->toBe(0)->and(CaptureSession::onlyTrashed()->withoutGlobalScopes()->findOrFail($this->session->id)->media_erased_at)->not->toBeNull();
    });

    it('are gone with the recording, and with what is left of one after its retention', function (Closure $gone) {
        $gone($this->session);
        expect(DB::table('engine_runs')->count())->toBe(0);
    })->with([
        'deleted for good' => [fn (CaptureSession $session) => $session->forceDelete()],
        'by somebody whose own workspace is another one' => [function (CaptureSession $session): void {
            test()->signInAsAdmin();
            $session->purgeMedia();
        }],
        'its media erased' => [fn (CaptureSession $session) => $session->eraseMedia()],
        'pruned' => [function (CaptureSession $session): void {
            DB::table('capture_sessions')->where('id', $session->id)->update(['deleted_at' => now()->subYears(2), 'media_erased_at' => now()->subYears(2)]);
            (new EngineRun)->pruneAll();
        }],
    ]);

    it('are gone with the account, and with the workspace', function (Closure $gone) {
        $gone($this->admin->fresh(), $this->session->workspace_id);
        expect(DB::table('engine_runs')->count())->toBe(0);
    })->with([
        'the account' => [fn (User $admin) => app(AccountEraser::class)->erase($admin)],
        'the workspace' => [function (User $admin, int $workspace): void {
            app(Workspaces::class)->createFor($admin, 'The one that stays');
            app(WorkspaceEraser::class)->erase(Workspace::query()->findOrFail($workspace), $admin->fresh());
        }],
    ]);

    it('are no part of the account\'s export, as no comparison run is', function () {
        Mail::fake();
        $export = AccountExport::query()->create(['user_id' => $this->admin->id, 'status' => 'pending']);
        $names = [];
        $written = [];
        // The export is a sealed ZIP: what it is made of is read before it is sealed.
        app(AccountExporter::class)->build($export);
        $plain = tempnam(sys_get_temp_dir(), 'zip');
        app(RecordingFiles::class)->decryptToFile((string) $export->refresh()->path, $plain, $export->id);
        $zip = new ZipArchive;
        expect($zip->open($plain))->toBeTrue();
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $names[] = (string) $zip->getNameIndex($i);
            $written[] = (string) $zip->getFromIndex($i);
        }
        $zip->close();
        @unlink($plain);

        expect(implode("\n", $names))->toContain('transcript.txt')
            ->and(implode("\n", $written))->toContain('first words')->not->toContain('SECRET-WORDS');
    });
});

it('only adds its own table, and takes only that away again', function () {
    $columns = fn (): array => collect(Schema::getTableListing(schemaQualified: false))->diff(['engine_runs'])
        ->mapWithKeys(fn (string $t): array => [$t => Schema::getColumnListing($t)])->all();
    $before = $columns();
    $migration = require database_path('migrations/2027_03_11_000001_create_engine_runs.php');

    $migration->down();
    expect(Schema::hasTable('engine_runs'))->toBeFalse()->and($columns())->toBe($before);
    $migration->up();
    expect(Schema::hasTable('engine_runs'))->toBeTrue()->and($columns())->toBe($before);
});
