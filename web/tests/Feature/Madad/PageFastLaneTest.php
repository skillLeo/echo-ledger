<?php

declare(strict_types=1);

use App\Enums\TranscriptErrorCode;
use App\Enums\TranscriptKind;
use App\Enums\TranscriptStatus;
use App\Jobs\EngineFallbackJob;
use App\Jobs\TranscribeFinalJob;
use App\Models\Transcript;
use App\Services\CredentialVault;
use App\Services\EngineWait;
use App\Services\InterfaceFlags;
use App\Services\Madad\Agreed\Draft\PageWriter;
use App\Services\Madad\Agreed\Draft\SecondReader;
use App\Services\Madad\Reading\FactModel;
use App\Services\Retranscriber;
use App\Services\SettingsRepository;
use App\Services\TranscriptStore;
use App\Stt\LanguageRouter;
use Illuminate\Support\Facades\Queue;

require_once __DIR__.'/Support/draft_world.php';

/*
| Somebody waits for the page of their call while its best engine is away (EngineWait::hurry): after three minutes a backup engine
| writes the call. When better words come later, code compares them with the page and only its owner hears of it. No engine and no
| model is asked here. A call that nobody waits for keeps the hours it always had.
*/

beforeEach(function () {
    config(['madad.open' => true]);
    foreach ([InterfaceFlags::MD_PEOPLE, InterfaceFlags::MD_PAGE] as $flag) {
        app(InterfaceFlags::class)->set($flag, true, 0, [], [], 'everyone');
    }
    foreach (['anthropic' => 'sk-ant-test-1234567890', 'groq' => 'gsk_test_key_1234567890', 'assemblyai' => 'aai_test_key_1234567890'] as $company => $key) {
        app(CredentialVault::class)->put($company, 'api_key', $key);
    }
    app(SettingsRepository::class)->set('routing.final', ['ur' => ['groq', 'assemblyai'], 'auto' => ['groq', 'assemblyai'], 'en' => ['groq', 'assemblyai']]);
    app()->instance(FactModel::class, $this->model = new ReadCallJobModel);
    app()->instance(PageWriter::class, $this->writer = new PretendPageWriter);
    app()->instance(SecondReader::class, $this->second = new PretendSecondReader);
    Queue::fake();
    $this->travelTo('2027-01-05 10:00:00');
});

/** A call whose best engine did not answer just now, so it waits for it. */
function laneWaits(array $w, string $language = 'auto'): Transcript
{
    $w['transcript']->forceFill(['status' => TranscriptStatus::Processing, 'language' => $language, 'segments' => [], 'meta' => ['route' => ['used' => 'groq', 'wanted' => 'groq', 'language' => $language, 'fallback' => false]]])->saveQuietly();
    expect(app(EngineWait::class)->hold($w['transcript']->refresh(), EngineWait::UNAVAILABLE))->toBeTrue();

    return $w['transcript']->refresh();
}

/** The last run of the call's engine that was queued, and whether it may start now. */
function laneNextRun(Transcript $transcript): bool
{
    $job = Queue::pushed(TranscribeFinalJob::class)->last();

    return $job instanceof TranscribeFinalJob && EngineWait::mayRun($transcript->refresh(), $job->retryToken);
}

it('gives the call to the backup engine after three minutes, when its owner waits for the page', function () {
    $w = draftCall();
    $transcript = laneWaits($w);
    draftWanted($w);
    $asked = Queue::pushed(TranscribeFinalJob::class)->count();

    while (now()->lt('2027-01-05 10:02:50')) {
        draftRun(1);
    }
    expect(Queue::pushed(TranscribeFinalJob::class)->count())->toBe($asked)->and($transcript->refresh()->meta['route'])->not->toHaveKey('most_minutes');
    draftRun(2);

    // The best engine is tried one last time, now, and by one run: the one that was due later finds that its time is over.
    expect(laneNextRun($transcript))->toBeTrue()->and(Queue::pushed(TranscribeFinalJob::class)->count())->toBe($asked + 1)
        ->and(EngineWait::mayRun($transcript, Queue::pushed(TranscribeFinalJob::class)->first()->retryToken))->toBeFalse();
    draftRun(3);
    expect(Queue::pushed(TranscribeFinalJob::class)->count())->toBe($asked + 1);

    // It still does not answer: the next engine takes the call, and says that it is a backup.
    expect(app(EngineWait::class)->hold($transcript->refresh(), EngineWait::UNAVAILABLE))->toBeFalse();
    app(TranscriptStore::class)->fail($transcript->refresh(), 'HTTP 503', TranscriptErrorCode::ProviderUnreachable);
    (new EngineFallbackJob($transcript->id))->handle(app(LanguageRouter::class));
    expect($transcript->refresh()->provider)->toBe('assemblyai')->and(EngineWait::fields($transcript))->toMatchArray(['backup_engine' => true, 'backup_reason' => 'waited', 'retry_at' => null]);

    // The backup's words are there, and so is the page.
    $transcript->update(['status' => TranscriptStatus::Completed, 'segments' => readJobLines(DRAFT_CALL)]);
    draftRun();
    expect(draftSeen($w)['state'])->toBe('ready')->and(draftLinesOf(draftSeen($w)))->toHaveCount(2);
});

it('leaves a call as it is that nobody waits for, that is being written, or in a language without a wait', function (Closure $so) {
    $w = draftCall();
    $transcript = laneWaits($w);
    $so($w, $transcript);
    $before = $transcript->refresh()->getAttributes();
    $this->travel(4)->minutes();

    expect(app(EngineWait::class)->hurry($transcript, 3))->toBeFalse()->and($transcript->refresh()->getAttributes())->toBe($before);
})->with([
    'it is being written' => [fn (array $w, Transcript $t) => $t->forceFill(['status' => TranscriptStatus::Submitted])->saveQuietly()],
    'it is done' => [fn (array $w, Transcript $t) => $t->forceFill(['status' => TranscriptStatus::Completed])->saveQuietly()],
    'English has no wait' => [fn (array $w, Transcript $t) => $t->forceFill(['language' => 'en'])->saveQuietly()],
    'it is in the bin' => [fn (array $w) => $w['session']->delete()],
    'it is a second version' => [fn (array $w, Transcript $t) => $t->forceFill(['kind' => TranscriptKind::Alternate])->saveQuietly()],
]);

it('keeps the hours of a call without a page', function () {
    $w = draftCall();
    $transcript = laneWaits($w);
    $this->travel(5)->hours();
    draftRun();
    expect($transcript->refresh()->meta['route'])->not->toHaveKey('most_minutes')->and(app(EngineWait::class)->hold($transcript, EngineWait::UNAVAILABLE))->toBeTrue();
});

it('hears of better words that take the place of the old ones, and changes no line', function () {
    $w = draftCall();
    draftWanted($w);
    draftRun();
    $before = draftSeen($w)['page'];
    $said = DRAFT_CALL;
    $said[0][1] = 'The website is nine thousand riyals.';
    $better = $w['session']->transcripts()->create(['kind' => TranscriptKind::Alternate, 'provider' => 'groq', 'status' => TranscriptStatus::Completed, 'language' => 'en', 'text' => 'x', 'segments' => readJobLines($said)]);

    app(Retranscriber::class)->choose($better->refresh());
    draftRun();

    expect(draftSeen($w)['page'])->toMatchArray(['changed' => [$before['lines'][0]['id']], 'lines' => $before['lines']])
        ->and([$this->writer->asked, $this->second->asked])->toBe([1, 1]);
});
