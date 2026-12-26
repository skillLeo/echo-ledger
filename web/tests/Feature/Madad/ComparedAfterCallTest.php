<?php

declare(strict_types=1);

use App\Enums\TranscriptErrorCode;
use App\Enums\TranscriptKind;
use App\Enums\TranscriptStatus;
use App\Http\Controllers\Api\SessionController;
use App\Jobs\CompareAfterCallJob;
use App\Models\CaptureSession;
use App\Models\Device;
use App\Models\MadadNumber;
use App\Models\MadadScreenNumber;
use App\Models\Transcript;
use App\Services\Madad\CallLines;
use App\Services\Madad\ComparedAfterCall;
use App\Services\Retranscriber;
use App\Services\TranscriptEditor;
use App\Services\TranscriptStore;
use App\Stt\Data\NormalizedTranscript;
use App\Stt\Data\Segment;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Queue\TimeoutExceededException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;
use Tests\TestCase;

/*
| What a call leaves for its person to check (docs/MADAD_API.md, MA-12): the best transcript beside what stood on the screen,
| on its real way: the app sends the captions and their lines, the engine's result is stored, and the person asks for the list.
| How the two are laid beside each other is ToConfirmTest's.
*/

require_once __DIR__.'/Support/madad_routes.php';

beforeEach(function (): void {
    Fx::fakeRecordingsDisk();
    madadOpen(base_path('routes/madad'));
    madadFlag('md_window', true);
    $this->device = Fx::device();
});

afterEach(fn () => Fx::cleanupDisks());

/**
 * Lines as an engine gives them: every word lasts half a second.
 *
 * @param  list<array{int, int, string}>  $lines  channel, start, words
 * @return list<array<string, mixed>>
 */
function heardLines(array $lines, string $language = 'en'): array
{
    return array_map(static function (array $line) use ($language): array {
        [$channel, $start, $text] = $line;
        $words = [];
        foreach (explode(' ', $text) as $n => $word) {
            $words[] = ['text' => $word, 'start_ms' => $start + 500 * $n, 'end_ms' => $start + 500 * ($n + 1), 'confidence' => 0.9];
        }

        return ['channel' => $channel, 'start_ms' => $start, 'end_ms' => $start + 500 * count($words), 'text' => $text, 'words' => $words, 'language' => $language];
    }, $lines);
}

/** A call of 20 minutes, so no second engine listens to it for its length. */
function calledFor(object $test, array $attributes = []): CaptureSession
{
    return Fx::session($test->device->user, $test->device, ['workspace_id' => $test->device->workspace_id, 'duration_ms' => 1_200_000, 'transcribe' => true, ...$attributes]);
}

/** The person's app asks, as itself. */
function appOf(Device $device): TestCase
{
    app('auth')->forgetGuards();

    return test()->withToken(Fx::token($device));
}

/** The app sends its live captions, as they stood on the screen. */
function sendCaptions(object $test, CaptureSession $call, array $lines, string $language = 'en', string $provider = 'soniox'): void
{
    appOf($test->device)->postJson("/api/sessions/{$call->id}/transcripts", ['kind' => 'live', 'provider' => $provider, 'language' => $language, 'segments' => heardLines($lines, $language)])->assertCreated();
}

/**
 * The app sends the last record of every line: what the first ear heard, what stood there in the end, and that it was clear.
 *
 * @param  list<array{int, int, string}>  $shown
 * @param  list<array{int, int, string}>|null  $heard  the same as shown, unless the checks put something right
 */
function sendRecords(object $test, CaptureSession $call, array $shown, string $language = 'en', ?array $heard = null, bool $translated = true): void
{
    $lines = [];
    foreach ($shown as $n => [$channel, $start, $text]) {
        $side = $channel === 2 ? 'them' : 'me';
        $lines[] = ['id' => "{$side}-".($n + 1), 'side' => $side, 'n' => $n + 1, 'rev' => 3, 'state' => 'clear', 'start_ms' => $start, 'end_ms' => $start + 500 * count(explode(' ', $text)),
            'lang' => $language, 'ears' => 2, 'heard' => ['text' => ($heard ?? $shown)[$n][2]], 'shown' => ['text' => $text, 'from' => 'ear1'], ...($translated ? ['translation' => ['lang' => 'ur', 'text' => '…', 'state' => 'settled']] : []),
            'facts' => [['id' => "{$side}-".($n + 1).'/f1', 'kind' => 'number', 'state' => 'clear', 'in_shown' => [0, mb_strlen($text)]]]];
    }
    appOf($test->device)->putJson("/api/madad/calls/{$call->id}/lines", ['contract' => '1.3.0', 'lines' => $lines])->assertCreated();
}

/** The engine's result for the whole recording is stored, as the server does it for every recording. */
function bestTranscript(CaptureSession $call, array $lines, string $language = 'en', TranscriptKind $kind = TranscriptKind::Final): Transcript
{
    $transcript = $call->transcripts()->firstOrCreate(['kind' => $kind], ['provider' => 'assemblyai', 'status' => TranscriptStatus::Processing, 'language' => $language]);
    $segments = array_map(Segment::fromArray(...), array_map(static fn (array $row): array => ['speaker' => $row['channel'] === 2 ? 'Client' : 'Me'] + $row, heardLines($lines, $language)));

    return app(TranscriptStore::class)->complete($transcript, new NormalizedTranscript('', $segments, $language, []));
}

/** @return array<string, mixed> what the person's app gets; it asks again while it is told to wait, as the first look may start the work */
function toConfirm(object $test, CaptureSession $call): array
{
    $list = firstLook($test, $call);

    return $list['state'] === 'waiting' ? firstLook($test, $call) : $list;
}

/** @return array<string, mixed> */
function firstLook(object $test, CaptureSession $call): array
{
    return appOf($test->device)->getJson("/api/madad/calls/{$call->id}/to-confirm")->assertOk()->assertHeader('Cache-Control', 'no-store, private')->json();
}

/** @return array<string, mixed> the same, after one was answered */
function answerPoint(object $test, CaptureSession $call, string $point, ?string $right): array
{
    return appOf($test->device)->putJson("/api/madad/calls/{$call->id}/to-confirm/{$point}", ['right' => $right])->assertOk()->assertHeader('Cache-Control', 'no-store, private')->json();
}

/** @return list<array{string, string|null, string|null}> kind, screen, transcript */
function shortPoints(array $list): array
{
    return array_map(static fn (array $point): array => [$point['kind'], $point['screen'], $point['transcript']], $list['points']);
}

const PRICE_ON_SCREEN = [[2, 0, 'The website costs 50,000 riyals.'], [1, 6000, 'We start on 13 March.']];

const PRICE_AND_DATE = [[2, 0, 'The website costs 15,000 riyals.'], [1, 6000, 'We start on 30 March.']];

const SMALL_TALK = [[2, 0, 'Good morning.'], [2, 5000, 'How are you?'], [2, 10_000, 'Fine.'], [2, 15_000, 'Good.'], [2, 20_000, 'So.'], [2, 25_000, 'Well.'], [2, 30_000, 'The website.']];

const PRICE_POINTS = [['amount', '50,000 riyals', '15,000 riyals'], ['date', '13 March', '30 March']];

describe('the points of a call', function (): void {
    it('are exactly the three planted mistakes, each with the second to play from', function (string $language, bool $withRecords): void {
        $story = json_decode((string) file_get_contents(base_path('tests/Unit/Madad/to-confirm-calls.json')), true, flags: JSON_THROW_ON_ERROR)['calls'][$language];
        $screen = $story['screen'];
        foreach ($story['mistakes'] as $line => $words) {
            $screen[(int) $line][2] = $words;
        }
        $call = calledFor($this);

        expect(toConfirm($this, $call))->toBe(['state' => 'none', 'points' => [], 'answered' => 0]);
        sendCaptions($this, $call, $screen, $language);
        if ($withRecords) {
            sendRecords($this, $call, $screen, $language);
        }
        expect(toConfirm($this, $call))->toBe(['state' => 'waiting', 'points' => [], 'answered' => 0]);
        bestTranscript($call, $story['best']['in words'], $language);

        $list = toConfirm($this, $call);
        expect($list['state'])->toBe('done')->and($list['answered'])->toBe(0)
            ->and(array_map(static fn (array $point): array => array_values(array_diff_key($point, ['id' => true])), $list['points']))
            ->toBe(array_map(static fn (array $p): array => [$p[0], $p[1], $p[2], $p[3], $p[4], str_replace(' ', '_', $p[5])], $story['points']))
            ->and(array_unique(array_column($list['points'], 'id')))->toHaveCount(3)
            ->and(array_keys($list['points'][0]))->toBe(['id', 'side', 'at_ms', 'kind', 'screen', 'transcript', 'why']);
    })->with(['en', 'ar', 'ur'])->with(['with its captions alone' => false, 'with the records of its lines' => true]);

    it('are none when the screen was right', function (): void {
        $call = calledFor($this);
        sendCaptions($this, $call, PRICE_AND_DATE);
        sendRecords($this, $call, PRICE_AND_DATE);
        bestTranscript($call, PRICE_AND_DATE);

        expect(toConfirm($this, $call))->toBe(['state' => 'done', 'points' => [], 'answered' => 0]);
    });

    it('are five at most', function (): void {
        $call = calledFor($this);
        $price = static fn (int $riyals): array => array_map(static fn (int $n): array => [2, $n * 10_000, 'Part '.chr(65 + $n).' costs '.($riyals + $n * 100).' riyals.'], range(0, 7));
        sendCaptions($this, $call, $price(1000));
        bestTranscript($call, $price(5000));

        expect(toConfirm($this, $call)['points'])->toHaveCount(5);
    });

    it('are what stood on the screen in the end, when the records of the lines come later', function (): void {
        $call = calledFor($this);
        sendCaptions($this, $call, PRICE_ON_SCREEN);
        bestTranscript($call, PRICE_AND_DATE);
        expect(shortPoints(toConfirm($this, $call)))->toBe(PRICE_POINTS);

        // The checks had put the price right on the screen; the plain captions do not know that.
        sendRecords($this, $call, [PRICE_AND_DATE[0], PRICE_ON_SCREEN[1]], heard: PRICE_ON_SCREEN);

        expect(shortPoints(toConfirm($this, $call)))->toBe([PRICE_POINTS[1]]);
    });

    it('are those of the records, also when these come while the captions alone are compared', function (): void {
        $call = calledFor($this);
        sendCaptions($this, $call, PRICE_ON_SCREEN);
        bestTranscript($call, PRICE_AND_DATE);
        $runs = 0;
        DB::listen(function (QueryExecuted $query) use ($call, &$runs): void {
            if (str_contains($query->sql, 'transcript_line_records') && $runs++ === 0) {
                sendRecords($this, $call, [PRICE_AND_DATE[0], PRICE_ON_SCREEN[1]], heard: PRICE_ON_SCREEN);
            }
        });

        app(ComparedAfterCall::class)->compare($call->refresh());

        expect($runs)->toBeGreaterThan(1)->and(shortPoints(firstLook($this, $call)))->toBe([PRICE_POINTS[1]]);
    });

    it('wait for a transcript that is still to come, and are none where there is nothing to compare', function (): void {
        $call = calledFor($this);
        bestTranscript($call, PRICE_AND_DATE);
        expect(toConfirm($this, $call)['state'])->toBe('none'); // nothing stood on a screen

        $call = calledFor($this);
        sendCaptions($this, $call, PRICE_ON_SCREEN);
        $final = $call->transcripts()->create(['kind' => TranscriptKind::Final, 'provider' => 'assemblyai', 'status' => TranscriptStatus::Processing]);
        expect(toConfirm($this, $call)['state'])->toBe('waiting');
        app(TranscriptStore::class)->fail($final, 'No.', TranscriptErrorCode::ProviderRejected);
        expect(toConfirm($this, $call)['state'])->toBe('none');

        $call = calledFor($this, ['transcribe' => false]);
        Fx::transcript($call, 'It costs 50,000 riyals.', TranscriptKind::Live);
        expect(toConfirm($this, $call)['state'])->toBe('none');
    });

    it('stand in no other answer about the recording', function (): void {
        $call = calledFor($this);
        sendCaptions($this, $call, PRICE_ON_SCREEN);
        bestTranscript($call, PRICE_AND_DATE);
        expect(toConfirm($this, $call)['points'])->toHaveCount(2);

        foreach (["/api/sessions/{$call->id}", '/api/library', "/api/library/{$call->id}"] as $address) {
            expect((string) appOf($this->device)->getJson($address)->getContent())->not->toContain('to_confirm')->not->toContain('to-confirm');
        }
    });
});

describe('a second engine', function (): void {
    beforeEach(function (): void {
        Queue::fake([CompareAfterCallJob::class]);
        $this->call = calledFor($this, ['duration_ms' => 60_000]); // so short that it is heard twice
        sendCaptions($this, $this->call, PRICE_ON_SCREEN);
        $this->best = $this->call->transcripts()->create(['kind' => TranscriptKind::Final, 'provider' => 'assemblyai', 'status' => TranscriptStatus::Completed, 'language' => 'en',
            'text' => 'Its words.', 'segments' => heardLines(PRICE_AND_DATE), 'completed_at' => now()]);
        $this->run = function (): CompareAfterCallJob {
            $job = (new CompareAfterCallJob($this->call->id))->withFakeQueueInteractions();
            $job->handle(app(ComparedAfterCall::class));

            return $job;
        };
    });

    it('is waited for, and the points come without a mark of its own', function (string $check): void {
        ($this->run)()->assertReleased(60);
        expect(toConfirm($this, $this->call)['state'])->toBe('waiting');
        Queue::assertNothingPushed();

        $this->best->forceFill(['meta' => [$check => ['skipped' => 'no_second_engine']]])->save();
        ($this->run)()->assertNotReleased();
        expect(shortPoints(toConfirm($this, $this->call)))->toBe(PRICE_POINTS);
    })->with(['short_check', 'double_check']);

    it('is not waited for longer than ten minutes', function (): void {
        $this->travel(9)->minutes();
        ($this->run)()->assertReleased(60);
        $this->travel(2)->minutes();
        ($this->run)()->assertNotReleased();
        expect(shortPoints(toConfirm($this, $this->call)))->toBe(PRICE_POINTS);
    });
});

describe('the job', function (): void {
    it('starts with the lines of a call and waits for the best transcript: every minute, then every ten, for a day', function (): void {
        Queue::fake([CompareAfterCallJob::class]);
        $call = calledFor($this);
        sendCaptions($this, $call, PRICE_ON_SCREEN);
        Queue::assertNothingPushed();
        sendRecords($this, $call, PRICE_ON_SCREEN);
        Queue::assertPushed(CompareAfterCallJob::class, fn (CompareAfterCallJob $job): bool => $job->recordingId === $call->id && $job->afterCommit === true);
        $visit = function (int $n) use ($call): CompareAfterCallJob {
            $job = (new CompareAfterCallJob($call->id))->withFakeQueueInteractions();
            $job->job->attempts = $n;
            $job->handle(app(ComparedAfterCall::class));

            return $job;
        };
        $visit(1)->assertReleased(60);
        $visit(14)->assertReleased(60);
        $visit(15)->assertReleased(600);
        $visit(159)->assertReleased(600);
        $visit(160)->assertNotReleased()->assertNotFailed();

        bestTranscript($call, PRICE_AND_DATE);
        $visit(2)->assertNotReleased();
        expect(shortPoints(firstLook($this, $call)))->toBe(PRICE_POINTS);
    });

    it('stops where nothing will come', function (Closure $change): void {
        $call = calledFor($this);
        sendCaptions($this, $call, PRICE_ON_SCREEN);
        $change($call);
        $job = (new CompareAfterCallJob($call->id))->withFakeQueueInteractions();
        $job->handle(app(ComparedAfterCall::class));
        $job->assertNotReleased()->assertNotFailed();
    })->with([
        'its transcript failed' => [fn (CaptureSession $call) => $call->transcripts()->create(['kind' => TranscriptKind::Final, 'provider' => 'assemblyai', 'status' => TranscriptStatus::Failed])],
        'its captions are gone' => [fn (CaptureSession $call) => $call->transcripts()->delete()],
        'it is kept as audio only' => [fn (CaptureSession $call) => $call->update(['transcribe' => false])],
        'it is in Trash' => [fn (CaptureSession $call) => $call->delete()],
        'its person has the window no more' => [fn (CaptureSession $call) => madadFlag('md_window', false)],
    ]);

    it('is started by a look when nobody else did, once', function (): void {
        Queue::fake([CompareAfterCallJob::class]);
        $call = calledFor($this);
        sendCaptions($this, $call, PRICE_ON_SCREEN);
        expect(firstLook($this, $call)['state'])->toBe('waiting');
        Queue::assertNothingPushed(); // the transcript is not here yet
        bestTranscript($call, PRICE_AND_DATE);

        foreach (range(1, 3) as $ignored) {
            expect(firstLook($this, $call)['state'])->toBe('waiting');
        }
        Queue::assertPushed(CompareAfterCallJob::class, 1);
    });
});

describe('an answer', function (): void {
    beforeEach(function (): void {
        $this->call = calledFor($this);
        sendCaptions($this, $this->call, PRICE_ON_SCREEN);
        bestTranscript($this->call, PRICE_AND_DATE);
        [$this->price, $this->date] = array_column(toConfirm($this, $this->call)['points'], 'id');
    });

    it('takes its point away, and nothing else changes', function (string $right): void {
        $live = fn (): Transcript => Transcript::query()->where('kind', TranscriptKind::Live)->sole();
        $live()->forceFill(['meta' => ['script_warning' => 'latin'] + $live()->meta])->save();
        $before = [$this->call->refresh()->getAttributes(), DB::table('transcripts')->orderBy('id')->get(['segments', 'text', 'edited_at'])->all()];
        $this->travel(3)->minutes();

        $list = answerPoint($this, $this->call, $this->price, $right);

        expect(shortPoints($list))->toBe([PRICE_POINTS[1]])->and($list['answered'])->toBe(1)->and(toConfirm($this, $this->call))->toBe($list)
            ->and([$this->call->refresh()->getAttributes(), DB::table('transcripts')->orderBy('id')->get(['segments', 'text', 'edited_at'])->all()])->toEqual($before);
        expect(answerPoint($this, $this->call, $this->date, $right))->toBe(['state' => 'done', 'points' => [], 'answered' => 2])
            ->and($live()->meta['script_warning'])->toBe('latin');
    })->with(ComparedAfterCall::RIGHT);

    it('can be taken back and changed, and the last one counts', function (): void {
        $all = toConfirm($this, $this->call);
        answerPoint($this, $this->call, $this->price, 'screen');
        answerPoint($this, $this->call, $this->price, 'neither');
        expect(Transcript::query()->where('kind', TranscriptKind::Live)->sole()->meta['to_confirm']['answers'])->toHaveCount(1)
            ->and(Transcript::query()->where('kind', TranscriptKind::Live)->sole()->meta['to_confirm']['answers'][0]['right'])->toBe('neither');

        expect(answerPoint($this, $this->call, $this->price, null))->toBe($all)->and(toConfirm($this, $this->call))->toBe($all);
    });

    it('is one of the three words, about a point that is there', function (): void {
        $put = fn (string $point, array $body) => appOf($this->device)->putJson("/api/madad/calls/{$this->call->id}/to-confirm/{$point}", $body);

        foreach ([[], ['right' => 'maybe'], ['right' => ['screen']], ['right' => '']] as $n => $body) {
            $answer = $put($this->price, $body);
            // An empty text is null for Laravel: the answer is taken back.
            $n === 3 ? $answer->assertOk() : $answer->assertUnprocessable()->assertJsonPath('code', 'validation_failed');
        }
        $put('0123456789abcdef', ['right' => 'screen'])->assertNotFound()->assertJsonPath('code', 'point_not_found');
        expect(toConfirm($this, $this->call)['points'])->toHaveCount(2);
    });

    it('stays when another engine says the same place in other words', function (): void {
        answerPoint($this, $this->call, $this->price, 'transcript');

        $this->travel(1)->minutes();
        bestTranscript($this->call, [[2, 200, 'The website is fifteen thousand riyals.'], [1, 6000, 'We start on 30 March.']]);

        $list = toConfirm($this, $this->call);
        expect(shortPoints($list))->toBe([PRICE_POINTS[1]])->and($list['answered'])->toBe(1)
            ->and(Transcript::query()->where('kind', TranscriptKind::Live)->sole()->meta['to_confirm']['points'][0]['id'])->not->toBe($this->price);
    });
});

it('an answer is about its own point alone, not about another one of the same moment', function (array $screen, array $best): void {
    $call = calledFor($this);
    sendCaptions($this, $call, $screen);
    bestTranscript($call, $best);
    [$first, $second] = toConfirm($this, $call)['points'];
    expect(abs($first['at_ms'] - $second['at_ms']))->toBeLessThanOrEqual(1000);

    expect(answerPoint($this, $call, $first['id'], 'screen'))->toBe(['state' => 'done', 'points' => [$second], 'answered' => 1])
        ->and(answerPoint($this, $call, $second['id'], 'transcript'))->toBe(['state' => 'done', 'points' => [], 'answered' => 2])
        ->and(answerPoint($this, $call, $first['id'], null))->toBe(['state' => 'done', 'points' => [$first], 'answered' => 1]);
})->with([
    'both speak at once' => [[[1, 0, 'I can pay 50,000 riyals.'], [2, 0, 'The website costs 50,000 riyals.']], [[1, 0, 'I can pay 15,000 riyals.'], [2, 0, 'The website costs 15,000 riyals.']]],
    'a price and a day in one breath' => [[[2, 0, 'Pay 50,000 riyals 13 March.']], [[2, 0, 'Pay 15,000 riyals 30 March.']]],
]);

describe('two wrong prices in one line', function (): void {
    beforeEach(function (): void {
        $this->call = calledFor($this);
        sendCaptions($this, $this->call, [[2, 0, 'The website costs 50,000 riyals and the app 20,000 riyals.']]);
        // An engine that gives no time for each word: then everything of the line sits at its start.
        $this->hear = function (string $text): array {
            $transcript = $this->call->transcripts()->firstOrCreate(['kind' => TranscriptKind::Final], ['provider' => 'gemini', 'status' => TranscriptStatus::Processing, 'language' => 'en']);
            app(TranscriptStore::class)->complete($transcript, new NormalizedTranscript('', [Segment::fromArray(['channel' => 2, 'start_ms' => 0, 'end_ms' => 5000, 'text' => $text, 'speaker' => 'Client', 'language' => 'en'])], 'en', []));

            return toConfirm($this, $this->call);
        };
        $this->points = ($this->hear)('The website costs 15,000 riyals and the app 30,000 riyals.')['points'];
        expect(array_column($this->points, 'transcript'))->toBe(['15,000 riyals', '30,000 riyals'])->and(array_unique(array_column($this->points, 'at_ms')))->toHaveCount(1);
    });

    it('are answered one by one, and taken back one by one', function (int $one): void {
        [$mine, $other] = [$this->points[$one], $this->points[1 - $one]];

        expect(answerPoint($this, $this->call, $mine['id'], 'screen'))->toBe(['state' => 'done', 'points' => [$other], 'answered' => 1])
            ->and(answerPoint($this, $this->call, $other['id'], 'transcript'))->toBe(['state' => 'done', 'points' => [], 'answered' => 2])
            ->and(answerPoint($this, $this->call, $mine['id'], null))->toBe(['state' => 'done', 'points' => [$mine], 'answered' => 1])
            ->and(answerPoint($this, $this->call, $other['id'], null))->toBe(['state' => 'done', 'points' => $this->points, 'answered' => 0]);
    })->with([0, 1]);

    it('stay two when another engine writes the call: an answer goes to the one it was about', function (int $one, string $heard, array $left): void {
        answerPoint($this, $this->call, $this->points[$one]['id'], 'screen');

        $this->travel(1)->minutes();
        $list = ($this->hear)($heard);

        expect(array_column($list['points'], 'transcript'))->toBe($left);
    })->with([
        'the first, both in other words' => [0, 'The website costs fifteen thousand riyals and the app thirty thousand riyals.', ['thirty thousand riyals']],
        'the second, both in other words' => [1, 'The website costs fifteen thousand riyals and the app thirty thousand riyals.', ['fifteen thousand riyals']],
        'the first, and now it is as on the screen' => [0, 'The website costs 50,000 riyals and the app 30,000 riyals.', ['30,000 riyals']],
        'the second, and now it is as on the screen' => [1, 'The website costs 15,000 riyals and the app 20,000 riyals.', ['15,000 riyals']],
        'the first, and now it has a third price' => [0, 'The website costs 16,000 riyals and the app 30,000 riyals.', ['16,000 riyals', '30,000 riyals']],
    ]);
});

it('an answer goes to the nearest of two places where both say the same', function (int $one): void {
    $call = calledFor($this);
    sendCaptions($this, $call, [[2, 0, 'Pay 50,000 riyals, 50,000 riyals.']]);
    bestTranscript($call, [[2, 0, 'Pay 15,000 riyals, 15,000 riyals.']]);
    $points = toConfirm($this, $call)['points'];
    expect(array_column($points, 'at_ms'))->toBe([500, 1500])->and(array_unique(array_column($points, 'screen')))->toBe(['50,000 riyals']);
    answerPoint($this, $call, $points[$one]['id'], 'screen');

    $this->travel(1)->minutes();
    bestTranscript($call, [[2, 100, 'Pay 15,000 riyals, 15,000 riyals.']]);
    expect(array_column(toConfirm($this, $call)['points'], 'at_ms'))->toBe([[1600, 600][$one]]);

    // Both are answered: nobody is asked again, whatever a third engine hears.
    answerPoint($this, $call, toConfirm($this, $call)['points'][0]['id'], 'screen');
    $this->travel(1)->minutes();
    bestTranscript($call, [[2, 500, 'Pay 15,000 riyals, 15,000 riyals.']]);
    expect(toConfirm($this, $call))->toMatchArray(['points' => [], 'answered' => 2]);
})->with([0, 1]);

it('an answer about words the screen did not have never hides others', function (): void {
    $call = calledFor($this);
    sendCaptions($this, $call, [[2, 0, 'The website is ready now.']]);
    bestTranscript($call, [[2, 0, 'The website is 15,000 riyals now.']]);
    answerPoint($this, $call, toConfirm($this, $call)['points'][0]['id'], 'screen');

    $this->travel(1)->minutes();
    bestTranscript($call, [[2, 200, 'The website is 15,000 riyals now.']]);
    expect(toConfirm($this, $call))->toMatchArray(['points' => [], 'answered' => 1]);

    $this->travel(1)->minutes();
    bestTranscript($call, [[2, 0, 'The website is 90,000 riyals now.']]);
    expect(shortPoints(toConfirm($this, $call)))->toBe([['amount', null, '90,000 riyals']]);
});

it('an answer is about the two texts its person saw: a third price is asked about', function (string $right): void {
    $call = calledFor($this);
    sendCaptions($this, $call, PRICE_ON_SCREEN);
    bestTranscript($call, PRICE_AND_DATE);
    answerPoint($this, $call, toConfirm($this, $call)['points'][0]['id'], $right);

    $this->travel(1)->minutes();
    bestTranscript($call, [[2, 0, 'The website costs 60,000 riyals.'], PRICE_AND_DATE[1]]);
    expect(toConfirm($this, $call))->toMatchArray(['answered' => 0])->and(shortPoints(toConfirm($this, $call))[0])->toBe(['amount', '50,000 riyals', '60,000 riyals']);

    // The first engine again: the answer is still there.
    $this->travel(1)->minutes();
    bestTranscript($call, PRICE_AND_DATE);
    expect(toConfirm($this, $call))->toMatchArray(['answered' => 1])->and(shortPoints(toConfirm($this, $call)))->toBe([PRICE_POINTS[1]]);
})->with(ComparedAfterCall::RIGHT);

describe('a value that runs over the end of a line of the transcript', function (): void {
    beforeEach(function (): void {
        $this->list = function (string $language, array $screen, array $best, bool $hasWordTimes = true): array {
            $this->call = calledFor($this);
            sendCaptions($this, $this->call, $screen, $language);
            $rows = array_map(static fn (array $row): array => ['speaker' => 'Client'] + ($hasWordTimes ? $row : array_diff_key($row, ['words' => true])), heardLines($best, $language));
            $transcript = $this->call->transcripts()->create(['kind' => TranscriptKind::Final, 'provider' => 'assemblyai', 'status' => TranscriptStatus::Processing, 'language' => $language]);
            $this->best = app(TranscriptStore::class)->complete($transcript, new NormalizedTranscript('', array_map(Segment::fromArray(...), $rows), $language, []));

            return toConfirm($this, $this->call);
        };
    });

    it('is shown', function (string $language, array $screen, array $best, bool $hasWordTimes = true): void {
        expect(($this->list)($language, $screen, $best, $hasWordTimes))->toMatchArray(['state' => 'done', 'answered' => 0])
            ->and(toConfirm($this, $this->call)['points'])->toHaveCount(1);
    })->with([
        'after one word' => ['en', [[2, 0, 'It costs fifty thousand riyals.']], [[2, 0, 'It costs fifteen'], [2, 1500, 'thousand riyals.']]],
        'a long price' => ['en', [[2, 0, 'It costs two hundred and fifty five thousand riyals.']], [[2, 0, 'It costs two hundred and sixty five'], [2, 3500, 'thousand riyals.']]],
        'before the coin' => ['en', [[2, 0, 'It costs two hundred and fifty five thousand riyals.']], [[2, 0, 'It costs two hundred and sixty five thousand'], [2, 4000, 'riyals.']]],
        'over three lines' => ['en', [[2, 0, 'It costs two hundred and fifty five thousand riyals.']], [[2, 0, 'It costs two hundred'], [2, 2000, 'and sixty five'], [2, 3500, 'thousand riyals.']]],
        'a phone number' => ['en', [[2, 0, 'My number is zero five five one two three four five six seven.']], [[2, 0, 'My number is zero five five one two three four'], [2, 5000, 'five six eight.']]],
        'Arabic' => ['ar', [[2, 0, 'السعر مية وخمسة وعشرين ألف وخمسمية ريال.']], [[2, 0, 'السعر مية وخمسة وثلاثين ألف وخمسمية'], [2, 3000, 'ريال.']]],
        'Urdu' => ['ur', [[2, 0, 'قیمت دو لاکھ پچاس ہزار پانچ سو روپے ہے۔']], [[2, 0, 'قیمت دو لاکھ ساٹھ ہزار پانچ سو'], [2, 3500, 'روپے ہے۔']]],
        'a long line without word times' => ['en', [[2, 0, 'We talked about it with the owner yesterday and the website costs fifty thousand riyals.']],
            [[2, 0, 'We talked about it with the owner yesterday and the website costs fifteen'], [2, 6500, 'thousand riyals.']], false],
        'late in a call' => ['en', [...SMALL_TALK, [2, 60_000, 'It costs two hundred and fifty five thousand riyals.']],
            [...SMALL_TALK, [2, 60_000, 'It costs two hundred and sixty five'], [2, 63_500, 'thousand riyals.']]],
        'over more lines than anybody looks at' => ['en', [[2, 0, 'My number is zero five five one two three four five six seven.']],
            [[2, 0, 'My number is'], ...array_map(static fn (string $word, int $n): array => [2, 1500 + 1000 * $n, $word], explode(' ', 'zero five five one two three four five six eight'), range(0, 9))]],
        'with a sound in it' => ['en', [[2, 0, 'It costs two hundred and fifty five thousand riyals.']], [[2, 0, 'It costs two hundred and sixty um five'], [2, 4000, 'thousand riyals.']]],
    ]);

    it('goes when the second line of it is written anew, and stays when another word is', function (): void {
        $list = ($this->list)('en', [...SMALL_TALK, [2, 60_000, 'It costs two hundred and fifty five thousand riyals.']],
            [...SMALL_TALK, [2, 60_000, 'It costs two hundred and sixty five'], [2, 63_500, 'thousand riyals.'], [2, 69_000, 'Okay then.']]);
        expect($list['points'])->toHaveCount(1);
        $edit = function (int $line, string $text): array {
            app(TranscriptEditor::class)->edit($this->best->refresh(), [$line => $text], 'Me');

            return toConfirm($this, $this->call)['points'];
        };

        expect($edit(7, 'It will cost two hundred and sixty five'))->toBe($list['points'])
            ->and($edit(9, 'Okay.'))->toBe($list['points'])
            ->and($edit(8, 'million riyals.'))->toBe([]);
    });
});

describe('captions that are sent a second time', function (): void {
    it('are compared again', function (): void {
        $call = calledFor($this);
        sendCaptions($this, $call, [PRICE_AND_DATE[0]]);
        bestTranscript($call, PRICE_AND_DATE);
        toConfirm($this, $call);

        $this->travel(1)->minutes();
        sendCaptions($this, $call, PRICE_ON_SCREEN);

        expect(shortPoints(toConfirm($this, $call)))->toBe(PRICE_POINTS);
    });

    it('win when they come while the first ones are compared', function (): void {
        $call = calledFor($this);
        sendCaptions($this, $call, PRICE_ON_SCREEN);
        bestTranscript($call, PRICE_AND_DATE);
        DB::table('transcripts')->where('kind', 'live')->update(['meta' => '{}']);
        $runs = 0;
        DB::listen(function (QueryExecuted $query) use (&$runs): void {
            if (str_contains($query->sql, 'transcript_line_records') && $runs++ === 0) {
                DB::table('transcripts')->where('kind', 'live')->update(['completed_at' => now()->addMinute()]);
            }
        });

        app(ComparedAfterCall::class)->compare($call->refresh());

        expect($runs)->toBeGreaterThan(0)->and(Transcript::query()->where('kind', TranscriptKind::Live)->sole()->meta)->not->toHaveKey('to_confirm.points');
    });

    it('with another price than the answer was about are a new question', function (): void {
        $call = calledFor($this);
        sendCaptions($this, $call, PRICE_ON_SCREEN);
        bestTranscript($call, PRICE_AND_DATE);
        answerPoint($this, $call, toConfirm($this, $call)['points'][0]['id'], 'transcript');

        $this->travel(1)->minutes();
        sendCaptions($this, $call, [[2, 0, 'The website costs 90,000 riyals.'], PRICE_ON_SCREEN[1]]);

        expect(toConfirm($this, $call))->toMatchArray(['answered' => 0])->and(shortPoints(toConfirm($this, $call))[0])->toBe(['amount', '90,000 riyals', '15,000 riyals']);
    });
});

it('never says that nothing differs where nothing could be compared', function (string $language, string $screen, string $best): void {
    $call = calledFor($this);
    sendCaptions($this, $call, [[2, 0, $screen]], $language);
    bestTranscript($call, [[2, 0, $best]], $language);

    expect(toConfirm($this, $call))->toBe(['state' => 'none', 'points' => [], 'answered' => 0])
        // It is settled: the next look starts no work.
        ->and(firstLook($this, $call)['state'])->toBe('none');
})->with([
    'the transcript in Hindi letters' => ['ur', 'قیمت 35000 روپے ہے۔', 'कीमत 25000 रुपये है।'],
    'the screen in Hindi letters' => ['ur', 'कीमत 25000 रुपये है।', 'قیمت 35000 روپے ہے۔'],
    'French' => ['fr', 'Le site coûte 50000 euros.', 'Le site coûte 15000 euros.'],
]);

it('the same mistake twice at one moment is one point with one name', function (): void {
    $call = calledFor($this);
    sendCaptions($this, $call, [[2, 0, 'It costs 50,000 riyals yes 50,000 riyals.']]);
    $transcript = $call->transcripts()->create(['kind' => TranscriptKind::Final, 'provider' => 'gemini', 'status' => TranscriptStatus::Processing, 'language' => 'en']);
    app(TranscriptStore::class)->complete($transcript, new NormalizedTranscript('', [Segment::fromArray(['channel' => 2, 'start_ms' => 0, 'end_ms' => 4000, 'text' => 'It costs 15,000 riyals yes 15,000 riyals.', 'speaker' => 'Client', 'language' => 'en'])], 'en', []));

    $ids = array_column(toConfirm($this, $call)['points'], 'id');

    expect($ids)->toBe(array_values(array_unique($ids)))->not->toBe([]);
    foreach ($ids as $id) {
        $list = answerPoint($this, $call, $id, 'transcript');
    }
    expect($list['points'])->toBe([]);
});

it('the name of a point tells nobody its words: it stands in addresses, and those in logs', function (): void {
    $names = [];
    foreach (['base64:'.base64_encode(str_repeat('a', 32)), 'base64:'.base64_encode(str_repeat('b', 32))] as $key) {
        config(['app.key' => $key]);
        $call = calledFor($this);
        sendCaptions($this, $call, PRICE_ON_SCREEN);
        bestTranscript($call, PRICE_AND_DATE);
        app(ComparedAfterCall::class)->compare($call->refresh());
        $names[] = Transcript::query()->where('kind', TranscriptKind::Live)->latest('id')->first()->meta['to_confirm']['points'][0]['id'];
    }

    expect($names[0])->toMatch('/^[0-9a-f]{16}$/')->not->toBe($names[1]);
});

describe('when somebody writes in the transcript', function (): void {
    beforeEach(function (): void {
        $this->call = calledFor($this);
        sendCaptions($this, $this->call, [...PRICE_ON_SCREEN, [2, 12_000, 'The deposit is 40% now.']]);
        $this->best = bestTranscript($this->call, [...PRICE_AND_DATE, [2, 12_000, 'The deposit is paid now.']]);
        $this->edit = function (int $line, string $text): array {
            app(TranscriptEditor::class)->edit($this->best->refresh(), [$line => $text], 'Me');

            return shortPoints(toConfirm($this, $this->call));
        };
        expect(shortPoints(toConfirm($this, $this->call)))->toBe([PRICE_POINTS[0], ['percent', '40%', null], PRICE_POINTS[1]]);
    });

    it('a point goes with its words, and comes back with them', function (): void {
        expect(($this->edit)(0, 'The website costs 16,000 riyals.'))->toBe([['percent', '40%', null], PRICE_POINTS[1]])
            ->and(($this->edit)(2, 'The deposit is 40% now.'))->toBe([PRICE_POINTS[1]]);

        app(TranscriptEditor::class)->restoreOriginal($this->best->refresh());
        expect(toConfirm($this, $this->call)['points'])->toHaveCount(3);
    });

    it('it stays when another word of its line is put right', function (): void {
        expect(($this->edit)(0, 'The new website costs  15,000 riyals.'))->toHaveCount(3);
    });
});

describe('another best transcript', function (): void {
    it('is compared again', function (): void {
        $call = calledFor($this);
        sendCaptions($this, $call, PRICE_ON_SCREEN);
        bestTranscript($call, PRICE_AND_DATE);
        expect(toConfirm($this, $call)['points'])->toHaveCount(2);

        $this->travel(1)->minutes();
        bestTranscript($call, [PRICE_ON_SCREEN[0], PRICE_AND_DATE[1]]); // the same row, written by another run

        expect(shortPoints(toConfirm($this, $call)))->toBe([PRICE_POINTS[1]]);
    });

    it('that was chosen from the versions is compared when the person looks', function (): void {
        $call = calledFor($this);
        sendCaptions($this, $call, PRICE_ON_SCREEN);
        bestTranscript($call, PRICE_AND_DATE);
        $other = bestTranscript($call, [PRICE_ON_SCREEN[0], PRICE_AND_DATE[1]], kind: TranscriptKind::Alternate);
        expect(shortPoints(toConfirm($this, $call)))->toBe(PRICE_POINTS);

        app(Retranscriber::class)->choose($other);

        // Never the points of the version before.
        expect(firstLook($this, $call))->toBe(['state' => 'waiting', 'points' => [], 'answered' => 0])
            ->and(shortPoints(firstLook($this, $call)))->toBe([PRICE_POINTS[1]]);
    });

    it('that came while the two were compared wins', function (): void {
        $call = calledFor($this);
        sendCaptions($this, $call, PRICE_ON_SCREEN);
        $best = bestTranscript($call, PRICE_AND_DATE);
        DB::table('transcripts')->where('kind', 'live')->update(['meta' => '{}']);
        // Another run ends between the reading and the keeping.
        $runs = 0;
        DB::listen(function (QueryExecuted $query) use ($best, &$runs): void {
            if (str_contains($query->sql, 'transcript_line_records') && $runs++ === 0) {
                DB::table('transcripts')->where('id', $best->id)->update(['completed_at' => now()->addMinute()]);
            }
        });

        app(ComparedAfterCall::class)->compare($call->refresh());

        expect($runs)->toBeGreaterThan(0)->and(Transcript::query()->where('kind', TranscriptKind::Live)->sole()->meta['to_confirm']['points'] ?? [])->toBe([]);
    });
});

describe('the weekly numbers', function (): void {
    it('are counted once for a call, in the week it was, as numbers alone', function (): void {
        $call = calledFor($this, ['started_at' => '2026-12-09 10:00:00']);
        sendCaptions($this, $call, PRICE_ON_SCREEN);
        bestTranscript($call, PRICE_AND_DATE);
        expect(toConfirm($this, $call)['points'])->toHaveCount(2)->and(MadadScreenNumber::query()->count() + MadadNumber::query()->count())->toBe(0); // plain captions never said "clear"

        // The first ear heard both wrong, and the checks put the price right.
        sendRecords($this, $call, [PRICE_AND_DATE[0], PRICE_ON_SCREEN[1]], heard: PRICE_ON_SCREEN);
        $this->travel(1)->minutes();
        bestTranscript($call, PRICE_AND_DATE);
        expect(firstLook($this, $call)['state'])->toBe('waiting')->and(firstLook($this, $call)['state'])->toBe('done'); // compared again, not counted again

        $row = MadadScreenNumber::query()->sole();
        expect([$row->week->toDateString(), $row->language, $row->clear_checked, $row->clear_wrong])->toBe(['2026-12-07', 'en', 2, 1]);
        $row = MadadNumber::query()->sole();
        expect([$row->week->toDateString(), $row->language, $row->engine, $row->job, $row->final_checked, $row->final_same, $row->asked])->toBe(['2026-12-07', 'en', 'soniox-rt-v6', 'ear1', 2, 0, 0]);
    });

    it('name no engine that is not known for certain', function (string $provider, bool $translated): void {
        $call = calledFor($this);
        sendCaptions($this, $call, PRICE_AND_DATE, provider: $provider);
        sendRecords($this, $call, PRICE_AND_DATE, translated: $translated);
        bestTranscript($call, PRICE_AND_DATE);
        toConfirm($this, $call);

        expect(MadadScreenNumber::query()->sole()->only(['clear_checked', 'clear_wrong']))->toBe(['clear_checked' => 2, 'clear_wrong' => 0])->and(MadadNumber::query()->count())->toBe(0);
    })->with(['another engine' => ['assemblyai', true], 'lines nobody translated' => ['soniox', false]]);
});

describe('it costs nobody anything', function (): void {
    it('starts nothing when a transcript is finished or written in, whoever it is', function (): void {
        $call = calledFor($this);
        sendCaptions($this, $call, PRICE_ON_SCREEN);
        Queue::fake([CompareAfterCallJob::class]);

        $best = bestTranscript($call, PRICE_AND_DATE);
        app(TranscriptEditor::class)->edit($best->refresh(), [0 => 'The website costs 16,000 riyals.'], 'Me');

        Queue::assertNotPushed(CompareAfterCallJob::class);
    });

    it('keeps nothing for a person whose window went off meanwhile, or for a recording in Trash', function (): void {
        Queue::fake([CompareAfterCallJob::class]);
        $kept = fn (): array => array_filter(Transcript::query()->get()->map(fn (Transcript $t): mixed => $t->meta['to_confirm'] ?? null)->all());
        $call = calledFor($this);
        sendCaptions($this, $call, PRICE_ON_SCREEN);
        bestTranscript($call, PRICE_AND_DATE);

        madadFlag('md_window', false);
        (new CompareAfterCallJob($call->id))->handle(app(ComparedAfterCall::class));
        madadFlag('md_window', true);
        $call->delete();
        (new CompareAfterCallJob($call->id))->handle(app(ComparedAfterCall::class));
        expect($kept())->toBe([]);

        $call->restore();
        (new CompareAfterCallJob($call->id))->handle(app(ComparedAfterCall::class));
        expect($kept())->toHaveCount(1);
    });

    it('lays an hour of talk beside its captions in seconds, and in little memory', function (): void {
        $call = calledFor($this, ['duration_ms' => 3_605_000]);
        [$screen, $best] = [[], []];
        foreach (range(0, 1199) as $n) { // a line every three seconds, a fact in every other
            $text = $n % 2 === 0 ? 'Part '.$n.' of the work costs '.(1000 + $n).' riyals and not more.' : 'We talk about it again with the others later today.';
            $best[] = [1 + $n % 2, $n * 3000, $text];
            $screen[] = [1 + $n % 2, $n * 3000, $n % 240 === 0 ? str_replace((string) (1000 + $n), (string) (7000 + $n), $text) : $text];
        }
        sendCaptions($this, $call, $screen);
        Queue::fake([CompareAfterCallJob::class]);
        bestTranscript($call, $best);
        sendRecords($this, $call, $screen);
        $spent = static fn (): float => array_sum(array_map(static fn (string $of): float => getrusage()["ru_{$of}.tv_sec"] + getrusage()["ru_{$of}.tv_usec"] / 1e6, ['utime', 'stime']));
        gc_collect_cycles();
        memory_reset_peak_usage();
        [$before, $memory] = [$spent(), memory_get_usage()];

        app(ComparedAfterCall::class)->compare($call->refresh());

        [$seconds, $bytes] = [$spent() - $before, memory_get_peak_usage() - $memory];
        expect(toConfirm($this, $call)['points'])->toHaveCount(5)->and($seconds)->toBeLessThan(20)->and($bytes)->toBeLessThan(200 * 1024 * 1024);
    });

    it('lays the largest call there can be beside its captions, long before its job is ended', function (string $what): void {
        // As many captions as the server takes of one call, and as many lines (CallLines::MAX_LINES): a fact in every other.
        $count = $what === 'captions' ? SessionController::MAX_SEGMENTS : CallLines::MAX_LINES;
        $call = calledFor($this, ['duration_ms' => $count * 1500 + 5000]);
        $row = static fn (int $n, int $price): array => [1 + $n % 2, $n * 1500, $n % 2 === 0 ? "It costs {$price} riyals." : 'We talk again today.'];
        $best = array_map(static fn (int $n): array => $row($n, 1000 + $n), range(0, $count - 1));
        $screen = array_map(static fn (int $n): array => $row($n, $n % 2000 === 0 ? 70_000 + $n : 1000 + $n), range(0, $count - 1));
        Queue::fake([CompareAfterCallJob::class]);
        sendCaptions($this, $call, $what === 'captions' ? $screen : array_slice($screen, 0, 10));
        bestTranscript($call, $best);
        if ($what === 'lines') {
            sendRecords($this, $call, $screen);
        }
        $spent = static fn (): float => array_sum(array_map(static fn (string $of): float => getrusage()["ru_{$of}.tv_sec"] + getrusage()["ru_{$of}.tv_usec"] / 1e6, ['utime', 'stime']));
        $before = $spent();

        $job = new CompareAfterCallJob($call->id);
        $job->handle(app(ComparedAfterCall::class));

        $seconds = $spent() - $before;
        expect(toConfirm($this, $call)['points'])->toHaveCount(5)->and($seconds)->toBeLessThan($job->timeout / 6);
    })->with(['captions', 'lines']);

    it('is not tried again when it was ended for its length: it stands in one line with everybody\'s transcripts', function (): void {
        config(['queue.default' => 'database']);
        CompareAfterCallJob::dispatch(calledFor($this)->id);

        expect(json_decode((string) DB::table('jobs')->sole()->payload, true))->toMatchArray(['failOnTimeout' => true, 'timeout' => 120]);
    });

    describe('that was ended for its length', function (): void {
        beforeEach(function (): void {
            Queue::fake([CompareAfterCallJob::class]);
            $this->call = calledFor($this);
            sendCaptions($this, $this->call, PRICE_ON_SCREEN);
            bestTranscript($this->call, PRICE_AND_DATE);
            $this->ended = fn (Throwable $why = new TimeoutExceededException('CompareAfterCallJob has timed out.')) => (new CompareAfterCallJob($this->call->id))->failed($why);
        });

        it('says that there is nothing to check, and no look starts it again', function (): void {
            expect(firstLook($this, $this->call)['state'])->toBe('waiting');
            Queue::assertPushed(CompareAfterCallJob::class, 1);
            $this->travel(2)->minutes();
            ($this->ended)();

            expect(firstLook($this, $this->call))->toMatchArray(['state' => 'none', 'points' => [], 'answered' => 0]);
            firstLook($this, $this->call);
            Queue::assertPushed(CompareAfterCallJob::class, 1);
        });

        it('is made for another best transcript, also for one that came while it ran', function (bool $came): void {
            $this->travel(2)->minutes();
            $came ? bestTranscript($this->call, PRICE_AND_DATE) : ($this->ended)();
            $came ? ($this->ended)() : $this->travel(1)->minutes();
            $came ?: bestTranscript($this->call, PRICE_AND_DATE);

            expect(firstLook($this, $this->call)['state'])->toBe('waiting');
            (new CompareAfterCallJob($this->call->id))->handle(app(ComparedAfterCall::class));
            expect(shortPoints(firstLook($this, $this->call)))->toBe(PRICE_POINTS);
        })->with(['came while it ran' => true, 'came later' => false]);

        it('leaves the points that were found before it', function (): void {
            (new CompareAfterCallJob($this->call->id))->handle(app(ComparedAfterCall::class));
            $this->travel(2)->minutes();
            ($this->ended)();
            expect(shortPoints(firstLook($this, $this->call)))->toBe(PRICE_POINTS);
        });

        it('is started again when it failed for another reason: that may pass', function (): void {
            $this->travel(2)->minutes();
            ($this->ended)(new RuntimeException('The database went away.'));
            expect(firstLook($this, $this->call)['state'])->toBe('waiting');
        });
    });
});

it('writes no word of the call into a log, also when the points cannot be kept', function (): void {
    $logged = [];
    Event::listen(MessageLogged::class, function (MessageLogged $message) use (&$logged): void {
        $logged[] = $message->message.' '.json_encode(array_map(fn ($c) => $c instanceof Throwable ? (string) $c : $c, $message->context), JSON_PARTIAL_OUTPUT_ON_ERROR);
    });
    Queue::fake([CompareAfterCallJob::class]);
    $call = calledFor($this);
    sendCaptions($this, $call, PRICE_ON_SCREEN);
    sendRecords($this, $call, PRICE_ON_SCREEN);
    bestTranscript($call, PRICE_AND_DATE);
    $before = count($logged);
    DB::table('transcript_line_records')->update(['records' => 'broken']); // cannot be opened: the captions themselves are compared
    app(ComparedAfterCall::class)->compare($call->refresh());
    expect(shortPoints(toConfirm($this, $call)))->toBe(PRICE_POINTS)->and(count($logged))->toBe($before + 1);

    DB::table('transcripts')->where('kind', 'live')->update(['meta' => null]);
    DB::connection()->beforeExecuting(function (string $query, array $bindings): void {
        if (preg_match('/^update .?transcripts/', $query) === 1) {
            throw new QueryException('mariadb', $query, $bindings, new PDOException('Lost connection'));
        }
    });
    $thrown = null;
    try {
        app(ComparedAfterCall::class)->compare($call->refresh());
    } catch (Throwable $e) {
        $thrown = $e;
    }

    expect($thrown)->toBeInstanceOf(RuntimeException::class)->and((string) $thrown)->toContain('could not be kept')
        ->and(implode("\n", [...$logged, (string) $thrown]))->not->toContain('50,000')->not->toContain('15,000')->not->toContain('13 March');
});
