<?php

declare(strict_types=1);

use App\Jobs\WriteSentencesJob;
use App\Services\Madad\Pack\Sentences;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;

require_once __DIR__.'/Support/meeting_saves.php';
require_once __DIR__.'/../Madad/Support/sentence_world.php';

/*
| Two devices open the page before a call at the same moment: one question for the sentences, not two, whichever job comes first
| and however far the other one is. On MariaDB the second one has a connection of its own.
*/

beforeEach(function (): void {
    nobodyIsReached();
    // A sentence is made only of what the person has looked at.
    packAllLookedAt();
    saveForEverybody($this);
});

afterEach(function (): void {
    everybodyIsReached();
    putBackWhatWasThere($this);
});

it('sends one job for two pages that are opened at the same moment', function (): void {
    $story = sentenceStory();
    sentenceWriter();
    Queue::fake();
    $met = meanwhile('/from client_sentences where/', fn () => sentencesOf($story['file']));

    expect(sentencesOf($story['file'])['state'])->toBe('writing')->and($met())->toBe(1);
    Queue::assertPushed(WriteSentencesJob::class, 1);
});

it('asks once when both jobs count at the same moment: the second one waits, and then finds the question taken', function (): void {
    $story = sentenceStory();
    $writer = sentenceWriter();
    $waited = null;
    // The first job holds the project and has looked for a question that is there already; it has not made its own yet.
    $met = meanwhile('/from client_sentences where .* for update/', function () use ($story, &$waited): void {
        $waited = hasToWait(fn () => app(Sentences::class)->write($story['file']->fresh()));
    });
    app(Sentences::class)->write($story['file']->fresh());
    expect($met())->toBe(1)->and($waited)->toBeTrue();
    app(Sentences::class)->write($story['file']->fresh());

    expect($writer->asked)->toHaveCount(1)->and(DB::table('client_sentences')->count())->toBe(1)->and(sentencesPaid($story['file']))->toBe(1);
})->skip(fn () => ! locksRows(), 'Only MariaDB and MySQL lock rows.');

it('asks once when the second job comes while the first question is on its way', function (): void {
    $story = sentenceStory();
    $writer = sentenceWriter(function () use ($story): array {
        asSomebodyElse(function () use ($story): void {
            Cache::flush();
            app(Sentences::class)->write($story['file']->fresh());
        });

        return SENTENCES;
    });
    app(Sentences::class)->write($story['file']->fresh());

    expect($writer->asked)->toHaveCount(1)->and(sentenceTexts(sentencesOf($story['file'])))->toHaveCount(3)->and(sentencesPaid($story['file']))->toBe(1);
});
