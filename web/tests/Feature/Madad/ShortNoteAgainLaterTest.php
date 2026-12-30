<?php

declare(strict_types=1);

use App\Enums\SttProviderKey;
use App\Enums\TranscriptKind;
use App\Http\Resources\TranscriptResource;
use App\Jobs\MakeTranscriptViewsJob;
use App\Jobs\ShortNoteCheckJob;
use App\Models\AccountExport;
use App\Models\ProviderRequest;
use App\Models\Transcript;
use App\Models\UsageLedgerEntry;
use App\Models\User;
use App\Services\Accounts\AccountExporter;
use App\Services\CredentialVault;
use App\Services\InterfaceFlags;
use App\Services\Madad\Agreed\Draft\PageWriter;
use App\Services\Madad\Agreed\Draft\SecondReader;
use App\Services\Madad\Facts\Claim;
use App\Services\Madad\Facts\Gates;
use App\Services\Madad\Facts\Lines;
use App\Services\Madad\Reading\FactModel;
use App\Services\Retranscriber;
use App\Services\SettingsRepository;
use App\Services\ShortNoteCheck;
use App\Services\TranscriptEditor;
use App\Services\TranscriptExporter;
use App\Services\TranscriptStore;
use App\Services\Usage\AiOff;
use App\Services\Views\TranscriptViews;
use App\Stt\Audio\AudioPrep;
use App\Stt\Data\NormalizedTranscript;
use App\Stt\Data\Segment;
use App\Stt\Data\Word;
use App\Stt\Drivers\ElevenLabsDriver;
use App\Stt\GroqPacer;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Monolog\Handler\NullHandler;
use Tests\Feature\Api\Support\Fixtures;
use Tests\Feature\Api\Support\InteractsWithDeviceApi;

require_once __DIR__.'/Support/draft_world.php';

uses(InteractsWithDeviceApi::class);

/*
| A recording of 3 minutes or less is heard by a second engine, each side in one piece. When that engine gives no answer, a price in a
| line the first engine was not sure of counts as known nowhere; when it only has no room, it is asked again a little later. All people,
| days and prices are invented.
*/

const SHORT_KEY = 'gsk_test_key_1234567890';

const SHORT_PRICE = 'So the website is five thousand riyals.';

const SHORT_CALL = [['Me', SHORT_PRICE], ['Client', 'So I must think about it.']];

beforeEach(function () {
    config(['madad.open' => true]);
    app(InterfaceFlags::class)->set(InterfaceFlags::MD_PEOPLE, true, 0, [], [], 'everyone');
    app(CredentialVault::class)->put('anthropic', 'api_key', 'sk-ant-test-1234567890');
    app(CredentialVault::class)->put('soniox', 'api_key', 'snx_test_key_1234567890');
    app(CredentialVault::class)->put('groq', 'api_key', SHORT_KEY);
    $this->model = new ReadCallJobModel;
    app()->instance(FactModel::class, $this->model);
    $this->prep = new class(app(SettingsRepository::class)) extends AudioPrep
    {
        public bool $isThere = true;

        public ?Closure $during = null;

        public function available(): bool
        {
            return $this->isThere;
        }

        public function extractChannel(string $input, ?int $channel, string $out): string
        {
            $this->during === null ? null : ($this->during)();
            file_put_contents($out, 'side-'.($channel ?? 1).'-');

            return $out;
        }

        public function durationSeconds(string $wav): float
        {
            return 30.0;
        }
    };
    app()->instance(AudioPrep::class, $this->prep);
    $this->ears = new ArrayObject;
    $this->ran = new WeakMap;
    Queue::fake();
    $this->freezeSecond();
    $this->travelTo('2027-08-03 10:00:00');
    shortHears(fn (int $side): string => $side === 1 ? SHORT_PRICE : 'So I must think about it.');
});

/** A finished call of a person's file of one minute, written by Soniox, which was not sure of the first word of each line. */
function shortCall(array $said = SHORT_CALL, string $writer = 'soniox', array $call = [], bool $isBegun = true): array
{
    $w = readJobCall(readJobFile(), $said, ['duration_ms' => 60_000, ...$call]);
    $words = fn (string $text): array => array_map(fn (string $word, int $n): array => ['text' => $word, 'start_ms' => 0, 'end_ms' => 500, 'confidence' => $n === 0 ? 0.2 : 0.95], explode(' ', $text), array_keys(explode(' ', $text)));
    $w['transcript']->update(['provider' => $writer, 'segments' => array_map(fn (array $line): array => [...$line, 'words' => $words($line['text'])], $w['transcript']->segments)]);
    test()->makeReadyRecording($w['session'], Fixtures::audio(4000), ['channels' => 2]);
    $isBegun ? app(ShortNoteCheck::class)->begin($w['transcript']) : null; // as TranscriptStore does when it queues the job

    return $w;
}

/** Two lines of one person one after the other. The first engine was not sure of "so" alone: every word of a price is clear. */
function shortTwoLines(string $before, string $line): array
{
    $w = shortCall([['Me', $before], ['Me', $line]], isBegun: false);
    $sure = fn (array $word): array => [...$word, 'confidence' => strtolower($word['text']) === 'so' ? 0.2 : 0.95];
    $w['transcript']->update(['segments' => array_map(fn (array $one): array => [...$one, 'words' => array_map($sure, $one['words'])], $w['transcript']->segments)]);
    app(ShortNoteCheck::class)->begin($w['transcript']);

    return $w;
}

/** What each engine writes for a side; a Closure that gives an array makes Groq's whole answer: its body, its status and its headers. */
function shortHears(Closure $says): void
{
    test()->resetHttpFakes();
    $side = function (HttpRequest $request, string $engine) use ($says): string|array {
        $n = preg_match('/side-(\d)-/', $request->body(), $m) === 1 ? (int) $m[1] : -1;
        test()->ears->append([$engine, $n]);

        return $says($n, $engine);
    };
    $soniox = [];
    Http::fake([
        'api.groq.com/*' => function (HttpRequest $request) use ($side) {
            $text = $side($request, 'groq');

            return is_array($text) ? Http::response(...$text) : Http::response(['task' => 'transcribe', 'language' => 'english', 'duration' => 30.0, 'text' => $text,
                'segments' => $text === '' ? [] : [['id' => 0, 'start' => 0.0, 'end' => 30.0, 'text' => $text, 'avg_logprob' => -0.2, 'compression_ratio' => 1.2, 'no_speech_prob' => 0.01]], 'words' => []], 200);
        },
        'api*.soniox.com/*' => function (HttpRequest $request) use ($side, &$soniox) {
            $path = (string) parse_url($request->url(), PHP_URL_PATH);
            if ($path === '/v1/files' && $request->method() === 'POST') {
                $soniox[] = $side($request, 'soniox');

                return Http::response(['id' => 'file_1']);
            }

            return match (true) {
                $request->method() === 'DELETE' => Http::response([], 204),
                $path === '/v1/transcriptions' => Http::response(['id' => 'job_1']),
                $path === '/v1/transcriptions/job_1' => Http::response(['status' => 'completed']),
                default => Http::response(['tokens' => array_map(fn (string $word, int $n): array => ['text' => ($n === 0 ? '' : ' ').$word, 'start_ms' => $n * 500, 'end_ms' => $n * 500 + 400, 'confidence' => 0.9],
                    explode(' ', (string) end($soniox)), array_keys(explode(' ', (string) end($soniox))))]),
            };
        },
        '*' => Http::response(['error' => 'nobody asks this one'], 500),
    ]);
}

/** Groq itself says that it has no room for [$seconds]. */
function shortFull(int $seconds): array
{
    return [['error' => ['message' => 'Rate limit reached']], 429, ['Retry-After' => (string) $seconds]];
}

/** @return list<array{0: string, 1: int}> which engine was sent which side, in this order */
function shortSent(): array
{
    return test()->ears->getArrayCopy();
}

/** Requests that were sent with our key [$ago] seconds ago. */
function shortUsed(int $count, int $ago): void
{
    foreach (range(1, $count) as $_) {
        ProviderRequest::query()->create(['provider' => 'groq', 'key_id' => GroqPacer::keyId(SHORT_KEY), 'audio_ms' => 10_000, 'requested_at' => now()->subSeconds($ago)]);
    }
}

function shortFirst(array $w): array
{
    (new ShortNoteCheckJob($w['transcript']->id))->handle(app(ShortNoteCheck::class), app(TranscriptViews::class));

    return shortSaid($w);
}

/** What stands in the data about the check when it is over. */
function shortSaid(array $w): array
{
    return $w['transcript']->refresh()->meta['short_check'] ?? [];
}

/** The checks that wait in the queue, the oldest first. */
function shortWaiting(): array
{
    return Queue::pushed(ShortNoteCheckJob::class)->reject(fn (ShortNoteCheckJob $job): bool => isset(test()->ran[$job]))->sortBy(fn (ShortNoteCheckJob $job): int => $job->delay?->getTimestamp() ?? 0)->values()->all();
}

/** Runs what waits when it is due, as the queue's worker does. */
function shortRun(int $most = 70): int
{
    for ($done = 0; $done < $most && ($job = shortWaiting()[0] ?? null) !== null; $done++) {
        test()->ran[$job] = true;
        $job->delay !== null && $job->delay->gt(now()) ? test()->travelTo($job->delay) : null;
        unserialize(serialize($job))->handle(app(ShortNoteCheck::class), app(TranscriptViews::class));
    }

    return $done;
}

/** @return list<int> the lines that Madad must not be sure of */
function shortInDoubt(array $w): array
{
    return array_keys(array_filter(Lines::ofCall($w['transcript']->refresh()->segments), fn ($line): bool => ! $line->clear));
}

function shortBilled(array $w): int
{
    return (int) UsageLedgerEntry::query()->where('report_id', 'like', 'check/'.$w['transcript']->id.'/%')->sum('billed_ms');
}

/** @return array{0: int, 1: array<string, int>} how many facts pass, and why the others do not */
function shortGate(array $w, string $quote = 'the website is five thousand riyals', string $kind = 'price', string $line = 'L1'): array
{
    $passed = Gates::run('call', Lines::ofCall($w['transcript']->refresh()->segments), [new Claim($line, $quote, $kind, 'said')], now());

    return [count($passed->facts), $passed->dropped];
}

/** The prices that Madad saved as known, when it reads the call at once and once more after the quarter of an hour in which it waits for a second engine. */
function shortKnown(array $w): array
{
    readJobRun();
    test()->travel(16)->minutes();
    readJobRun();

    return array_column(array_column(readJobDoor($w)->facts(), 'value'), 'value');
}

/*
| No answer: the price is known nowhere.
*/

it('knows no price of a short recording that found no room at Groq, and knows it when a second engine heard it', function () {
    $heard = shortCall();
    expect(shortFirst($heard))->toMatchArray(['provider' => 'groq', 'disputed' => 0])
        ->and(shortInDoubt($heard))->toBe([])->and(shortGate($heard))->toBe([1, []])->and(shortKnown($heard))->toBe([5000]);

    shortHears(fn (): array => shortFull(7200));
    $missed = shortCall();
    expect(shortFirst($missed))->toMatchArray(['skipped' => 'no_room'])
        ->and(shortInDoubt($missed))->toBe([0, 1])->and(shortGate($missed))->toBe([0, ['unclear' => 1]])->and(shortKnown($missed))->toBe([])
        ->and(shortWaiting())->toBe([])->and(shortBilled($missed))->toBe(0);
});

it('keeps a price in doubt after every way out without an answer', function (Closure $breaks, string $why) {
    $breaks();
    $w = shortCall();
    shortFirst($w);
    shortRun();

    expect(shortGate($w))->toBe([0, ['unclear' => 1]])->and(shortInDoubt($w))->toContain(0)->and(shortKnown($w))->toBe([])
        ->and(shortSaid($w)['skipped'] ?? '')->toBe($why);
})->with([
    'the requests of the day are used, by our own count' => [fn () => shortUsed(100, 7200), 'no_room'],
    'the key is refused' => [fn () => shortHears(fn (): array => [['error' => ['message' => 'Invalid API Key']], 401]), 'failed'],
    'the engine has a fault' => [fn () => shortHears(fn (): array => [['error' => 'down'], 503]), 'failed'],
    'the engine is too slow, or there is no internet' => [fn () => shortHears(fn () => throw new ConnectionException('cURL error 28: Operation timed out')), 'failed'],
    'the answer holds nothing' => [fn () => shortHears(fn (): string => ''), ''],
    'the answer is no answer' => [fn () => shortHears(fn (): array => [[], 200]), 'failed'],
    'the answer is about something else' => [fn () => shortHears(fn (int $side): string => $side === 1 ? 'Thank you for watching this wonderful video about gardens, trees and birds.' : 'So I must think about it.'), ''],
    'there is no second engine' => [fn () => app(CredentialVault::class)->forget('groq', 'api_key'), 'no_second_engine'],
    'the server cannot cut sound' => [fn () => test()->prep->isThere = false, 'no_ffmpeg'],
    'the sound cannot be opened' => [fn () => test()->prep->during = fn () => throw new RuntimeException('no such file'), 'failed'],
    'all AI is switched off' => [fn () => app(SettingsRepository::class)->set(AiOff::SETTING, [AiOff::TRANSCRIPTION]), 'turned_off'],
    'the check was switched off after the recording was queued for it' => [fn () => app(SettingsRepository::class)->set(ShortNoteCheck::SETTING, false), 'turned_off'],
    'the money of the month is used' => [function () {
        app(SettingsRepository::class)->set('budget.monthly_minutes', 1);
        UsageLedgerEntry::query()->create(['user_id' => User::factory()->create()->id, 'source' => 'device', 'report_id' => 'seed-limit', 'use_case' => 'dictation', 'provider' => 'assemblyai',
            'duration_ms' => 120_000, 'channels' => 1, 'billed_ms' => 120_000, 'unit_price_usd' => 0.45, 'cost_usd' => 0.015, 'billable' => true, 'occurred_at' => now()]);
    }, 'limit_reached'],
]);

it('keeps the lines in doubt when the worker is stopped in the middle, and pays for nothing again', function () {
    $w = shortCall();
    // What stands in the data at the moment in which the engine is asked is all that is left when the worker is gone then.
    $seen = [];
    shortHears(function () use ($w, &$seen): string {
        $seen[] = [shortInDoubt($w), app(ShortNoteCheck::class)->wanted($w['transcript']->refresh())];
        count($seen) > 4 ?: shortFirst($w); // the queue brings the job again

        return SHORT_PRICE;
    });
    app(ShortNoteCheck::class)->run($w['transcript']);

    expect($seen)->toBe([[[0, 1], true], [[0, 1], true]])->and(shortSent())->toHaveCount(2);
});

it('keeps a price in doubt from the moment its words are stored, also when the worker comes late or never', function () {
    $w = shortCall([['Me', SHORT_PRICE]], isBegun: false);
    $words = array_map(fn (array $word): Word => new Word($word['text'], 0, 500, $word['confidence']), $w['transcript']->segments[0]['words']);
    $w['transcript']->update(['status' => 'processing', 'segments' => [], 'text' => '', 'completed_at' => null]);
    app(TranscriptStore::class)->complete($w['transcript'], new NormalizedTranscript('Me: '.SHORT_PRICE, [new Segment(1, 'Me', 0, 4500, SHORT_PRICE, $words)], 'en'));
    expect(shortWaiting())->toHaveCount(1)->and(shortInDoubt($w))->toBe([0])->and(shortKnown($w))->toBe([]);

    shortRun();
    expect(shortInDoubt($w))->toBe([])->and(shortSent())->toBe([['groq', 1]]);
});

it('keeps a number in doubt that another engine heard with its point somewhere else', function (string $first, string $second) {
    shortHears(fn (): string => "So the website is {$second} riyals.");
    $w = shortCall([['Me', "So the website is {$first} riyals."]]);
    shortFirst($w);
    expect(shortGate($w, "the website is {$first} riyals")[0])->toBe(0);

    shortHears(fn (): string => "So the website is {$first} riyals.");
    $w = shortCall([['Me', "So the website is {$first} riyals."]]);
    shortFirst($w);
    expect(shortGate($w, "the website is {$first} riyals"))->toBe([1, []])->and($w['transcript']->segments[0])->not->toHaveKeys(['second_reading']);
})->with([['1.5 thousand', '15 thousand'], ['12.50', '1250'], ['99.50', '9950'], ['500.00', '50000'], ['15 thousand', '1.5 thousand'], ['1500', '15.00'], ['5.5 thousand', '55']]);

it('keeps money in doubt that another engine heard in another currency', function (string $first, string $second) {
    shortHears(fn (): string => "So the website costs {$second} now.");
    $w = shortCall([['Me', "So the website costs {$first} now."]]);
    shortFirst($w);
    expect(shortGate($w, "the website costs {$first} now")[0])->toBe(0);

    shortHears(fn (): string => "So the website costs {$first} now.");
    $w = shortCall([['Me', "So the website costs {$first} now."]]);
    shortFirst($w);
    expect(shortGate($w, "the website costs {$first} now"))->toBe([1, []]);
})->with([['$500', '€500'], ['$ 500', '€ 500'], ['500 €', '500 $']]);

it('knows a price that both engines heard and wrote in two ways', function (string $first, string $second) {
    shortHears(fn (): string => "So the website is {$second} riyals.");
    $w = shortCall([['Me', "So the website is {$first} riyals."]]);
    shortFirst($w);
    expect(shortGate($w, "the website is {$first} riyals"))->toBe([1, []]);
})->with([['5,000', '5000'], ['12,500.50', '12500.50']]);

/*
| No room now: asked again a little later.
*/

it('asks again when there is room, and then the price is known', function (Closure $isFull, int $seconds) {
    $isFull();
    $w = shortCall();
    expect(shortFirst($w))->toBe([])->and(shortInDoubt($w))->toBe([0, 1])->and(shortGate($w)[0])->toBe(0);
    readJobRun();
    expect($this->model->asked)->toBe(0)->and(shortWaiting())->toHaveCount(1)
        ->and(shortWaiting()[0]->delay->getTimestamp() - now()->getTimestamp())->toBe($seconds);

    shortHears(fn (int $side): string => $side === 1 ? SHORT_PRICE : 'So I must think about it.');
    shortRun();
    expect(shortInDoubt($w))->toBe([])->and(shortSaid($w))->toMatchArray(['provider' => 'groq', 'disputed' => 0])->not->toHaveKey('skipped')
        ->and($w['transcript']->meta)->not->toHaveKey('short_check_left')->and(shortKnown($w))->toBe([5000])
        ->and(shortBilled($w))->toBe(60_000)->and(shortWaiting())->toBe([]);
})->with([
    'by our own count' => [fn () => shortUsed(10, 20), 40],
    'Groq says for how long' => [fn () => shortHears(fn (): array => shortFull(90)), 90],
    'Groq does not say for how long' => [fn () => shortHears(fn (): array => [['error' => 'busy'], 429]), 60],
]);

it('marks the price when the second engine hears another one a little later', function () {
    shortUsed(10, 20);
    $w = shortCall();
    shortFirst($w);
    shortHears(fn (int $side): string => $side === 1 ? 'So the website is nine thousand riyals.' : 'So I must think about it.');
    shortRun();

    $line = $w['transcript']->refresh()->segments[0];
    expect($line['uncertain'])->toBeTrue()->and($line['words'][4]['alt'])->toBe('nine')->and($line['check']['text'])->toContain('nine')
        ->and(shortSaid($w))->toMatchArray(['disputed' => 1])->and(shortGate($w)[0])->toBe(0)->and(shortKnown($w))->toBe([]);
});

it('asks for no later time than 15 minutes after the first try, however often there is no room', function () {
    shortHears(fn (): array => shortFull(100));
    $w = shortCall();
    $start = now()->getTimestamp();
    shortFirst($w);
    shortRun();

    expect(shortSent())->toHaveCount(10)->and(now()->getTimestamp() - $start)->toBeLessThanOrEqual(900)
        ->and(shortSaid($w))->toMatchArray(['skipped' => 'no_room'])->and(shortInDoubt($w))->toBe([0, 1])->and($w['transcript']->meta)->not->toHaveKey('short_check_left');
});

it('still asks when the worker comes late, and does not wait once more after that', function (?Closure $isFull, array $doubt) {
    shortUsed(10, 20);
    $w = shortCall();
    shortFirst($w);
    $this->travel(50)->minutes();
    $isFull === null ? null : $isFull();
    shortRun();

    expect(shortInDoubt($w))->toBe($doubt)->and(shortWaiting())->toBe([])->and(shortSaid($w))->not->toBe([]);
})->with(['there is room' => [null, []], 'there is none' => [fn () => shortHears(fn (): array => shortFull(30)), [0, 1]]]);

it('keeps the side that was heard, asks only for the other one, and pays for each once', function () {
    shortUsed(9, 20);
    $w = shortCall();
    expect(shortFirst($w))->toBe([])->and(shortSent())->toBe([['groq', 1]])->and(shortInDoubt($w))->toBe([1])->and(shortGate($w)[0])->toBe(1)->and(shortBilled($w))->toBe(30_000);

    shortRun();
    expect(shortSent())->toBe([['groq', 1], ['groq', 2]])->and(shortInDoubt($w))->toBe([])->and(shortBilled($w))->toBe(60_000)
        ->and(shortSaid($w))->toMatchArray(['words' => 13, 'disputed' => 0, 'unreliable' => []])->not->toHaveKey('not_heard');
});

it('keeps only the side in doubt that got no answer', function (Closure $side2, array $doubt, array $said) {
    shortHears(fn (int $side): string|array => $side === 1 ? SHORT_PRICE : $side2());
    // Of the last line the first engine was sure.
    $w = shortCall([...SHORT_CALL, ['Client', 'I will send the photos.']], isBegun: false);
    $w['transcript']->update(['segments' => array_map(fn (array $line, int $n): array => $n === 2 ? array_diff_key($line, ['words' => true]) : $line, $w['transcript']->segments, range(0, 2))]);
    shortFirst($w);

    expect(shortInDoubt($w))->toBe($doubt)->and(shortGate($w)[0])->toBe(1)->and(shortSaid($w))->toMatchArray($said);
})->with([
    'its request failed: its unsure lines' => [fn (): array => [['error' => 'down'], 503], [1], ['not_heard' => [2], 'skipped' => 'failed']],
    'nothing was heard in it: all of its lines' => [fn (): string => '', [1, 2], ['unreliable' => [2]]],
    'something else was heard in it: all of its lines' => [fn (): string => 'Thank you for watching this wonderful video about gardens, trees and birds.', [1, 2], ['unreliable' => [2]]],
]);

it('gives the sides to the next engine when the first one has no room for longer than 15 minutes', function () {
    // Two engines may be the second one here; the cheaper of them is Groq.
    app(SettingsRepository::class)->set('budget.prices', ['groq' => ['voice_note' => 0.0001]]);
    $w = shortCall(writer: 'elevenlabs');
    expect(app(ShortNoteCheck::class)->checkerFor($w['transcript']))->toBe(SttProviderKey::Groq);
    shortHears(fn (int $side, string $engine): string|array => $engine === 'groq' ? shortFull(7200) : ($side === 1 ? SHORT_PRICE : 'So I must think about it.'));
    shortFirst($w);

    expect(shortSent())->toBe([['groq', 1], ['soniox', 1], ['soniox', 2]])->and(shortInDoubt($w))->toBe([])->and(shortSaid($w))->toMatchArray(['provider' => 'soniox'])->and(shortWaiting())->toBe([]);
});

/*
| Twice, in the wrong order, too late.
*/

it('sends nothing twice when the queue brings the same job two times', function () {
    $w = shortCall();
    shortFirst($w);
    shortFirst($w);
    expect(shortSent())->toHaveCount(2)->and(shortBilled($w))->toBe(60_000);

    shortUsed(10, 20);
    $other = shortCall();
    shortFirst($other);
    $job = shortWaiting()[0];
    shortFirst($other); // a first one, once more
    expect(shortWaiting())->toHaveCount(1);
    shortRun();
    unserialize(serialize($job))->handle(app(ShortNoteCheck::class), app(TranscriptViews::class));
    expect(shortSent())->toHaveCount(4)->and(shortBilled($other))->toBe(60_000)->and(shortInDoubt($other))->toBe([]);
});

it('checks both recordings that end in the same second', function () {
    shortUsed(7, 20);
    $one = shortCall();
    $two = shortCall();
    shortFirst($one);
    shortFirst($two);
    expect(shortInDoubt($one))->toBe([])->and(shortInDoubt($two))->toBe([1]);

    shortRun();
    expect(shortInDoubt($two))->toBe([])->and(shortSent())->toHaveCount(4)->and(shortBilled($one))->toBe(60_000)->and(shortBilled($two))->toBe(60_000);
});

it('leaves a line alone that a person corrected, and still marks the others', function (bool $waits) {
    $edit = fn (array $w) => app(TranscriptEditor::class)->edit($w['transcript']->refresh(), [0 => 'So the website is four thousand riyals.']);
    $waits ? shortUsed(10, 20) : null;
    $w = shortCall([['Me', SHORT_PRICE], ['Client', 'So I must think about it.'], ['Me', 'So the app is three thousand riyals.']]);
    $says = fn (int $side): string => $side === 1 ? SHORT_PRICE.' So the app is seven thousand riyals.' : 'So I must think about it.';
    shortHears(function (int $side) use ($waits, $edit, $w, $says): string {
        $waits || $side === 2 ? null : $edit($w);

        return $says($side);
    });
    shortFirst($w);
    $waits ? $edit($w) : null;
    shortRun();

    [$corrected, , $other] = $w['transcript']->refresh()->segments;
    expect($corrected['text'])->toBe('So the website is four thousand riyals.')->and($corrected)->not->toHaveKeys(['uncertain'])->not->toHaveKeys(['check'])->not->toHaveKeys(['not_heard_again'])->not->toHaveKeys(['words'])
        ->and($other['uncertain'])->toBeTrue()->and($other['words'][4]['alt'])->toBe('seven')->and(shortInDoubt($w))->toBe([2]);
})->with(['while the engine listens' => [false], 'while it waits for room' => [true]]);

it('leaves a line alone that a person corrected before the first try', function (Closure $hears) {
    shortHears($hears);
    $w = shortCall();
    app(TranscriptEditor::class)->edit($w['transcript']->refresh(), [0 => 'So the website is four thousand riyals.']);
    $before = $w['transcript']->refresh()->segments[0];
    shortFirst($w);

    expect($w['transcript']->segments[0])->toBe($before)->and(shortInDoubt($w))->not->toContain(0)->and(shortGate($w, 'the website is four thousand riyals'))->toBe([1, []]);
})->with([
    'the second engine hears what the first one heard' => [fn (int $side): string => $side === 1 ? SHORT_PRICE : 'So I must think about it.'],
    'it hears nothing' => [fn (): string => ''],
    'it hears something else' => [fn (): string => 'Thank you for watching this wonderful video about gardens, trees and birds.'],
    'it has no room' => [fn (): array => shortFull(7200)],
]);

it('makes the views again when a late answer marks a word, and only then', function (string $hears, int $made) {
    $line = 'اچھا نئی ویب سائٹ پانچ ہزار ریال کی ہے۔';
    shortUsed(10, 20);
    $w = shortCall([['Me', $line]], isBegun: false);
    $w['transcript']->update(['language' => 'ur']);
    app(ShortNoteCheck::class)->begin($w['transcript']);
    shortHears(fn (): string => $hears);
    shortFirst($w);
    expect(Queue::pushed(MakeTranscriptViewsJob::class))->toHaveCount(1);
    $first = $w['transcript']->refresh()->meta['views']['run'];

    shortRun();
    expect(Queue::pushed(MakeTranscriptViewsJob::class))->toHaveCount($made)->and($w['transcript']->refresh()->meta['views']['run'] === $first)->toBe($made === 1);
})->with([
    'another price' => ['اچھا نئی ویب سائٹ نو ہزار ریال کی ہے۔', 2],
    'the same price' => ['اچھا نئی ویب سائٹ پانچ ہزار ریال کی ہے۔', 1],
]);

it('makes the views again that a person asked for by hand, also while they are being made, and asks for none that nobody had', function (?string $state, int $made) {
    shortUsed(10, 20);
    $w = shortCall();
    shortFirst($w);
    expect(Queue::pushed(MakeTranscriptViewsJob::class))->toHaveCount(0);
    if ($state !== null) {
        app(TranscriptViews::class)->request($w['transcript']->refresh());
        $w['transcript']->refresh()->changeMeta(fn (array $meta): array => [...$meta, 'views' => [...$meta['views'], 'status' => $state]]);
    }
    $before = $w['transcript']->refresh()->meta['views']['run'] ?? null;
    shortHears(fn (int $side): string => $side === 1 ? 'So the website is nine thousand riyals.' : 'So I must think about it.');
    shortRun();

    $after = $w['transcript']->refresh()->meta['views'] ?? null;
    expect($w['transcript']->segments[0]['uncertain'])->toBeTrue()->and(Queue::pushed(MakeTranscriptViewsJob::class))->toHaveCount($made)
        ->and($after['status'] ?? null)->toBe($state === null ? null : 'making')->and($state === null || $after['run'] !== $before)->toBeTrue();
})->with(['ready' => ['ready', 2], 'being made' => ['making', 2], 'none' => [null, 0]]);

it('makes the views again that were made before the first try marked a word', function () {
    $w = shortCall();
    app(TranscriptEditor::class)->edit($w['transcript']->refresh(), [1 => 'So I must sleep on it.']);
    app(TranscriptViews::class)->request($w['transcript']->refresh());
    $before = $w['transcript']->refresh()->meta['views']['run'];
    shortHears(fn (int $side): string => $side === 1 ? 'So the website is nine thousand riyals.' : 'So I must sleep on it.');
    shortFirst($w);

    expect($w['transcript']->segments[0]['uncertain'])->toBeTrue()->and($w['transcript']->meta['views']['status'])->toBe('making')->and($w['transcript']->meta['views']['run'])->not->toBe($before);
});

it('keeps a price in doubt when only the second engine heard words of it at the border of two lines', function (string $before, string $line, string $heard, string $quote, string $at) {
    shortHears(fn (): string => $heard);
    $w = shortTwoLines($before, $line);
    shortFirst($w);
    expect(shortGate($w, $quote, line: $at)[0])->toBe(0);

    shortHears(fn (): string => $before.' '.$line);
    $w = shortTwoLines($before, $line);
    shortFirst($w);
    expect(shortGate($w, $quote, line: $at))->toBe([1, []]);
})->with([
    'in front of it' => ['Okay, now the price.', 'Five thousand riyals is what the website costs, so think about it.', 'Okay, now the price. Twenty five thousand riyals is what the website costs, so think about it.', 'Five thousand riyals is what the website costs', 'L2'],
    'in front of it, and the line before ends with the same word' => ['Okay, the discount is twenty.', 'Five thousand riyals is what the website costs, so think about it.', 'Okay, the discount is twenty. Twenty five thousand riyals is what the website costs, so think about it.', 'Five thousand riyals is what the website costs', 'L2'],
    'in front of it, and the line before ends with the same words' => ['Okay, it is a hundred and twenty.', 'Five thousand riyals is what the website costs, so think about it.', 'Okay, it is a hundred and twenty. A hundred and twenty five thousand riyals is what the website costs, so think about it.', 'Five thousand riyals is what the website costs', 'L2'],
    'in front of a word like um' => ['Okay, now the price, um.', 'Five thousand riyals is what the website costs, so think about it.', 'Okay, now the price, twenty um five thousand riyals is what the website costs, so think about it.', 'Five thousand riyals is what the website costs', 'L2'],
    'in front of a word like um, behind another number' => ['Photos we need are 20.', 'Five thousand riyals is what the website costs, so think about it.', 'photos we need are 20 sixty um five thousand riyals is what the website costs so think about it', 'Five thousand riyals is what the website costs', 'L2'],
    'behind it and behind a word that both heard' => ['The price is twenty thousand riyals.', 'And the app is ready now, so call me.', 'The price is twenty thousand and five hundred riyals, the app is ready now, so call me.', 'The price is twenty thousand riyals', 'L1'],
    'in the place of the last word before it' => ['Okay, now the price.', 'Five thousand riyals is what the website costs, so think about it.', 'Okay, now the twenty five thousand riyals is what the website costs, so think about it.', 'Five thousand riyals is what the website costs', 'L2'],
    'in the place of the first word behind it' => ['So the website price in riyals is five hundred', 'riyals, so think about it and tell me.', 'So the website price in riyals is five hundred thousand, so think about it and tell me.', 'the website price in riyals is five hundred', 'L1'],
]);

it('knows a price beside a border where nothing else was heard', function () {
    shortHears(fn (): string => 'So the first part is ready um and the website is five thousand riyals.');
    $w = shortCall([['Me', 'So the first part is ready.'], ['Me', 'And the website is five thousand riyals.']]);
    shortFirst($w);
    expect(shortGate($w, 'the website is five thousand riyals', line: 'L2'))->toBe([1, []]);
});

it('knows a price beside a number that both engines heard and wrote in two ways', function (string $before, string $line, string $heard, string $quote, string $at) {
    shortHears(fn (): string => $heard);
    $w = shortTwoLines($before, $line);
    shortFirst($w);
    expect(shortGate($w, $quote, line: $at))->toBe([1, []]);
})->with([
    'behind it, 20' => ['The website is 5000 dollars.', 'Twenty people work on it, so call me.', 'The website is 5000 dollars. 20 people work on it, so call me.', 'The website is 5000 dollars', 'L1'],
    'behind it, 300' => ['The website is 5000 dollars.', 'Three hundred is too much, so call me.', 'The website is 5000 dollars. 300 is too much, so call me.', 'The website is 5000 dollars', 'L1'],
    'behind it, 1' => ['The website is 5000 dollars.', 'One moment please, so call me.', 'The website is 5000 dollars. 1 moment please, so call me.', 'The website is 5000 dollars', 'L1'],
    'before it, 500' => ['The logo costs 500.', 'The website is 5000 dollars, so call me.', 'The logo costs five hundred. The website is 5000 dollars, so call me.', 'The website is 5000 dollars', 'L2'],
    'before it, a no that only answers, said twice' => ['So is it late? No.', 'The website is 5000 dollars.', 'So is it late? No, no. The website is 5000 dollars.', 'The website is 5000 dollars', 'L2'],
    'before it, a not of its own' => ['So we don\'t know.', 'The website is 5000 dollars.', 'So we do not know. The website is 5000 dollars.', 'The website is 5000 dollars', 'L2'],
    'before it, in another language' => ['کمرے بیس ہیں۔', 'Five thousand riyals is what the website costs, so call me.', 'کمرے 20 ہیں۔ Five thousand riyals is what the website costs, so call me.', 'Five thousand riyals is what the website costs', 'L2'],
    'before it, 25' => ['There are twenty five.', 'The website is 5000 dollars, so call me.', 'There are 25. The website is 5000 dollars, so call me.', 'The website is 5000 dollars', 'L2'],
]);

it('keeps a line in doubt that a not at the border of two lines turns round', function (string $before, string $line, string $heard, string $quote) {
    shortHears(fn (): string => $heard);
    $w = shortTwoLines($before, $line);
    shortFirst($w);
    expect(shortGate($w, $quote, line: 'L2')[0])->toBe(0);

    shortHears(fn (): string => $before.' '.$line);
    $w = shortTwoLines($before, $line);
    shortFirst($w);
    expect(shortGate($w, $quote, line: 'L2'))->toBe([1, []]);
})->with([
    'English, no' => ['So is it late? No.', 'Hosting is included in the price of 5000 dollars.', 'So is it late? No. No hosting is included in the price of 5000 dollars.', 'Hosting is included in the price of 5000 dollars'],
    'English, don\'t' => ['So no, please don\'t.', 'Send the money, 5000 dollars, today.', 'So no, please don\'t. Don\'t send the money, 5000 dollars, today.', 'Send the money, 5000 dollars'],
    'Arabic' => ['طيب متأخر؟ لا.', 'نرسل المبلغ 5000 ريال يوم الاثنين', 'طيب متأخر؟ لا. لا نرسل المبلغ 5000 ريال يوم الاثنين', 'نرسل المبلغ 5000 ريال'],
    'Urdu' => ['نہیں۔', 'ہوسٹنگ 5000 روپے میں شامل ہے', 'نہیں۔ نہیں ہوسٹنگ 5000 روپے میں شامل ہے', 'ہوسٹنگ 5000 روپے میں شامل ہے'],
    'only the first engine heard it' => ['So is it late? No.', 'No hosting is included in the price of 5000 dollars.', 'So is it late? No. Hosting is included in the price of 5000 dollars.', 'No hosting is included in the price of 5000 dollars'],
]);

it('keeps a price in doubt that the first engine cut in two between its lines', function () {
    shortHears(fn (): string => 'So the website will cost you twenty five thousand riyals is what I said.');
    $w = shortTwoLines('So the website will cost you twenty', 'five thousand riyals is what I said.');
    shortFirst($w);
    expect(shortGate($w, 'five thousand riyals is what I said', line: 'L2')[0])->toBe(0);
});

it('breaks no tie at all while Madad is shut when the third engine fails for one side', function (int $fails, array $asked) {
    shortHears(fn (int $side, string $engine): string => match (true) {
        $engine === 'soniox' && $side === $fails => throw new RuntimeException('down'),
        $engine === 'soniox' => $side === 1 ? SHORT_PRICE : 'So I must think about it.',
        default => $side === 1 ? 'So the website is nine thousand riyals.' : 'So I must talk about it.',
    });
    app(SettingsRepository::class)->set('budget.prices', ['groq' => ['voice_note' => 0.0001]]);
    $w = shortCall(writer: 'elevenlabs', isBegun: false);
    config(['madad.open' => false]);
    $said = shortFirst($w);

    expect($said['tie_breaker'])->toBeNull()->and($said['disputed'])->toBe(2)->and($said['kept'])->toBe(0)
        ->and(array_values(array_filter(shortSent(), fn (array $one): bool => $one[0] === 'soniox')))->toBe($asked)
        ->and($w['transcript']->segments[0]['words'][4]['alt'])->toBe('nine')->and($w['transcript']->segments[1]['words'][3]['alt'])->toBe('talk');
})->with(['the second side' => [2, [['soniox', 1], ['soniox', 2]]], 'the first side' => [1, [['soniox', 1]]]]);

it('sends nothing of a recording that was deleted, or transcribed anew, while it waited', function (Closure $change) {
    shortUsed(10, 20);
    $w = shortCall();
    shortFirst($w);
    $change($w);
    shortRun();

    expect(shortSent())->toBe([])->and(shortWaiting())->toBe([])->and(Transcript::query()->find($w['transcript']->id)?->meta['short_check'] ?? null)->toBeNull();
})->with([
    'in the bin' => [fn (array $w) => $w['session']->delete()],
    'deleted for good' => [fn (array $w) => $w['session']->forceDelete()],
    'no longer the version that counts' => [fn (array $w) => $w['transcript']->refresh()->update(['kind' => TranscriptKind::Alternate])],
    'transcribed anew' => [fn (array $w) => $w['transcript']->refresh()->update(['provider' => 'assemblyai', 'completed_at' => now()->addSecond()])],
]);

it('begins no check of a recording that is in the bin', function () {
    $w = shortCall();
    $w['session']->delete();
    expect(shortFirst($w))->toBe([])->and(shortSent())->toBe([]);
});

it('goes on with a job that was queued before it knew of a second try', function () {
    $w = shortCall(isBegun: false);
    $old = serialize(new ShortNoteCheckJob($w['transcript']->id));
    expect($old)->not->toContain('token');
    unserialize($old)->handle(app(ShortNoteCheck::class), app(TranscriptViews::class));
    expect(shortInDoubt($w))->toBe([])->and(shortSent())->toHaveCount(2);
});

/*
| Short, and two prices in one line.
*/

it('keeps both prices of one line in doubt when the second engine heard one of them otherwise, or nothing', function (string|array $hears) {
    $line = 'So the website is five thousand riyals and the app is three thousand riyals.';
    shortHears(fn (): string|array => $hears);
    $w = shortCall([['Me', $line]], call: ['duration_ms' => 5000]);
    shortFirst($w);

    expect(shortGate($w)[0])->toBe(0)->and(shortGate($w, 'the app is three thousand riyals')[0])->toBe(0)->and(shortKnown($w))->toBe([]);
})->with([
    'the second price is another one' => 'So the website is five thousand riyals and the app is nine thousand riyals.',
    'the second price is missing' => 'So the website is five thousand riyals and the app is.',
    'the answer stops in the middle' => 'So the website is',
    'nothing' => '',
    'no room' => [shortFull(7200)],
]);

it('also keeps a very short unsure line in doubt', function () {
    shortHears(fn (): array => shortFull(7200));
    $w = shortCall();
    $w['transcript']->update(['segments' => array_map(fn (array $line): array => [...$line, 'end_ms' => $line['start_ms'] + 300], $w['transcript']->segments)]);
    shortFirst($w);
    expect(shortInDoubt($w))->toBe([0, 1]);
});

it('uses what another engine heard first without asking anybody, also when Groq is full', function () {
    shortUsed(100, 7200);
    $w = shortCall();
    $w['transcript']->update(['meta' => ['first_run' => ['provider' => 'groq', 'channels' => ['1' => SHORT_PRICE, '2' => 'So I must think about it.']]]]);
    expect(shortFirst($w))->toMatchArray(['provider' => 'groq', 'reused_first_run' => true, 'disputed' => 0, 'cost_usd' => 0.0])->and(shortSent())->toBe([])->and(shortInDoubt($w))->toBe([]);
});

it('takes no doubt away for a line that the second engine wrote in Hindi letters, and knows the line beside it', function (string $heard, array $doubt, bool $isFirstRun) {
    $second = fn (int $side): string => $side === 1 ? $heard : 'So I must think about it.';
    shortHears($second);
    $w = shortCall([['Me', 'اچھا نئی ویب سائٹ سات ہزار ریال کی ہے۔'], ['Me', 'اچھا نئی کتاب نو سو ریال کی ہے۔'], ['Client', 'So I must think about it.']]);
    $isFirstRun ? $w['transcript']->update(['meta' => [...$w['transcript']->refresh()->meta, 'first_run' => ['provider' => 'groq', 'channels' => ['1' => $second(1), '2' => $second(2)]]]]) : null;

    expect(shortFirst($w))->toMatchArray(['provider' => 'groq', 'reused_first_run' => $isFirstRun, 'disputed' => 0, 'unreliable' => []])->not->toHaveKey('second_version')
        ->and(shortInDoubt($w))->toBe($doubt)
        ->and(shortGate($w, 'نئی ویب سائٹ سات ہزار ریال کی ہے'))->toBe(in_array(0, $doubt, true) ? [0, ['unclear' => 1]] : [1, []])
        ->and(shortGate($w, 'نئی کتاب نو سو ریال کی ہے', line: 'L2'))->toBe(in_array(1, $doubt, true) ? [0, ['unclear' => 1]] : [1, []])
        // Nobody else sees anything of it: the words are the same.
        ->and(array_filter($w['transcript']->segments, fn (array $line): bool => isset($line['check']) || isset($line['uncertain'])))->toBe([]);
})->with([
    'both lines' => ['अच्छा नई वेब साइट सात हज़ार रियाल की है। अच्छा नई किताब नौ सौ रियाल की है।', [0, 1]],
    'the first line' => ['अच्छा नई वेब साइट सात हज़ार रियाल की है। اچھا نئی کتاب نو سو ریال کی ہے۔', [0]],
    'one word of the second line' => ['اچھا نئی ویب سائٹ سات ہزار ریال کی ہے۔ اچھا نئی کتاب नौ سو ریال کی ہے۔', [1]],
    'a sign that is no word, so that nobody knows its line' => ['اچھا نئی ویب سائٹ سات ہزار ریال کی ہے۔ ् اچھا نئی کتاب نو سو ریال کی ہے۔', [0, 1]],
    'only a full stop' => ['اچھا نئی ویب سائٹ سات ہزار ریال کی ہے। اچھا نئی کتاب نو سو ریال کی ہے।', []],
])->with(['it is asked now' => [false], 'it wrote the recording first' => [true]]);

/*
| What Madad and what everybody else sees.
*/

it('saves nothing that only one engine heard as known, in any language, and saves it when both heard the same', function (string $line, string $quote, string $kind) {
    shortHears(fn (): string => $line);
    $heard = shortCall([['Me', $line]]);
    shortFirst($heard);
    expect(shortGate($heard, $quote, $kind))->toBe([1, []]);

    shortHears(fn (): array => shortFull(7200));
    $missed = shortCall([['Me', $line]]);
    shortFirst($missed);
    expect(shortGate($missed, $quote, $kind))->toBe([0, ['unclear' => 1]]);
})->with([
    'en: a day' => ['Well, I will send all the new photos to you by 21 August.', 'I will send all the new photos to you by 21 August', 'promise'],
    'en: a not' => ['Well, if it rains we cannot do the roof before the summer.', 'if it rains we cannot do the roof before the summer', 'condition'],
    'ar: a price' => ['طيب سعر الموقع الجديد خمسة آلاف ريال.', 'سعر الموقع الجديد خمسة آلاف ريال', 'price'],
    'ur: a price' => ['اچھا نئی ویب سائٹ پانچ ہزار ریال کی ہے۔', 'نئی ویب سائٹ پانچ ہزار ریال کی ہے', 'price'],
]);

it('puts no price on the page of a short recording that nobody heard a second time', function () {
    app(InterfaceFlags::class)->set(InterfaceFlags::MD_PAGE, true, 0, [], [], 'everyone');
    app()->instance(PageWriter::class, new PretendPageWriter);
    app()->instance(SecondReader::class, new PretendSecondReader);
    $said = [SHORT_PRICE, 'Okay, agreed.', 'I will send the photos.', 'Thank you.'];
    $page = function () use ($said): array {
        $w = shortCall([['Me', $said[0]], ['Client', $said[1]], ['Me', $said[2]], ['Client', $said[3]]], isBegun: false);
        // Only of the line with the price the engine was not sure.
        $w['transcript']->update(['segments' => array_map(fn (array $line, int $n): array => $n === 0 ? $line : array_diff_key($line, ['words' => true]), $w['transcript']->segments, range(0, 3))]);
        shortFirst($w);
        test()->travel(16)->minutes(); // so long a call is not read, for a second engine may still hear it
        draftWanted($w);
        draftRun();
        $seen = draftSeen($w);
        expect($seen['state'])->toBe('ready');

        return array_column(array_column($seen['page']['lines'], 'value'), 'money');
    };
    shortHears(fn (int $side): string => $side === 1 ? $said[0].' '.$said[2] : $said[1].' '.$said[3]);
    expect($page())->toBe([500000]);

    shortHears(fn (): array => shortFull(7200));
    expect($page())->toBe([]);
});

it('changes no line while Madad is shut', function (Closure $hears, array $said) {
    shortHears($hears);
    $w = shortCall(isBegun: false);
    config(['madad.open' => false]);
    app(ShortNoteCheck::class)->begin($w['transcript']);
    $before = DB::table('transcripts')->where('id', $w['transcript']->id)->value('segments');
    shortFirst($w);
    shortRun();

    expect(DB::table('transcripts')->where('id', $w['transcript']->id)->value('segments'))->toBe($before)
        ->and(array_keys($w['transcript']->refresh()->meta))->toBe(['short_check'])->and(shortSaid($w))->toMatchArray($said)
        ->and(shortWaiting())->toBe([])->and(shortBilled($w))->toBe(isset($said['skipped']) ? 0 : 60_000);
})->with([
    'both heard the same' => [fn (int $side): string => $side === 1 ? SHORT_PRICE : 'So I must think about it.', ['provider' => 'groq', 'words' => 13, 'disputed' => 0]],
    'no room' => [fn (): array => shortFull(7200), ['skipped' => 'failed', 'provider' => 'groq']],
    'no room for a moment' => [fn (): array => shortFull(40), ['skipped' => 'failed', 'provider' => 'groq']],
    'another price on one side, no answer for the other' => [fn (int $side): string|array => $side === 1 ? 'So the website is nine thousand riyals.' : [['error' => 'down'], 503], ['skipped' => 'failed']],
    'another price on one side, no room for the other' => [fn (int $side): string|array => $side === 1 ? 'So the website is nine thousand riyals.' : shortFull(40), ['skipped' => 'failed']],
    'a number that only Madad compares' => [fn (int $side): string => $side === 1 ? 'So the website is five thousand riyals' : 'So I must think about it', ['disputed' => 0]],
    'no answer' => [fn (): array => [['error' => 'down'], 503], ['skipped' => 'failed']],
    'nothing heard' => [fn (): string => '', ['unreliable' => [1, 2]]],
]);

it('leaves no trace while Madad is shut when the check was switched off after the recording was queued', function () {
    $w = shortCall(isBegun: false);
    config(['madad.open' => false]);
    $row = fn (): array => (array) DB::table('transcripts')->where('id', $w['transcript']->id)->first();
    $before = $row();
    app(SettingsRepository::class)->set(ShortNoteCheck::SETTING, false);
    shortFirst($w);

    expect($row())->toBe($before)->and(shortSent())->toBe([])->and(shortWaiting())->toBe([])->and(shortBilled($w))->toBe(0);
});

it('marks another price as always while Madad is shut, and writes nothing for Madad', function () {
    shortHears(fn (int $side): string => $side === 1 ? 'So the website is nine thousand riyals.' : '');
    $w = shortCall(isBegun: false);
    config(['madad.open' => false]);
    shortFirst($w);
    [$price, $other] = $w['transcript']->refresh()->segments;
    expect($price['uncertain'])->toBeTrue()->and($price['words'][4]['alt'])->toBe('nine')->and($price)->not->toHaveKeys(['not_heard_again'])->not->toHaveKeys(['second_reading'])
        ->and($other)->not->toHaveKeys(['not_heard_again'])->not->toHaveKeys(['uncertain']);
});

it('shows the mark and what waits to nobody', function () {
    shortHears(fn (): array => shortFull(90));
    $w = shortCall();
    shortFirst($w);
    [, $token] = $this->enroll($w['user']);
    $files = array_map(fn (string $format): string => app(TranscriptExporter::class)->export($w['transcript']->refresh(), $format)['body'] ?? '', ['txt', 'md', 'srt', 'vtt', 'json', 'html']);
    $shown = json_encode([(new TranscriptResource($w['transcript']))->resolve(request()), $files], JSON_THROW_ON_ERROR).$this->asToken($token)->getJson('/api/transcripts/'.$w['transcript']->id)->assertOk()->getContent();
    expect($w['transcript']->segments[0])->toHaveKey('not_heard_again')->and($w['transcript']->meta)->toHaveKey('short_check_left')
        ->and($shown)->not->toContain('not_heard_again')->not->toContain('short_check_left')
        // Nothing that was said stands beside the sides that wait.
        ->and(json_encode($w['transcript']->meta['short_check_left']))->not->toContain('thousand');

    app(TranscriptEditor::class)->edit($w['transcript'], [1 => 'I will think about it.']); // an older version of the words is kept
    $export = AccountExport::query()->create(['user_id' => $w['user']->id, 'status' => 'making']);
    app(AccountExporter::class)->build($export);
    $path = tempnam(sys_get_temp_dir(), 'zip');
    file_put_contents($path, $this->get((string) $export->fresh()->downloadUrl())->assertOk()->streamedContent());
    $zip = new ZipArchive;
    $zip->open($path);
    $all = implode("\n", array_map(fn (int $i): string => (string) $zip->getFromIndex($i), range(0, $zip->numFiles - 1)));
    $zip->close();
    unlink($path);
    expect($all)->toContain('five thousand')->not->toContain('not_heard_again')->not->toContain('short_check_left');
});

/** What a mistake can hold: the words of the customer, and where their sound lies. */
const SHORT_SPILL = 'Cannot read https://cdn.example.com/upload/0a1b2c3d for "'.SHORT_PRICE.'"';

it('writes only a short reason into the log when a step of the check fails, and nothing of the customer', function (string $writer, Closure $breaks, string $message, string $reason) {
    $breaks();
    $w = shortCall(writer: $writer);
    // Every line is seen here, whatever LOG_LEVEL this machine has: a line below that level makes no event.
    config(['logging.default' => 'every_line', 'logging.channels.every_line' => ['driver' => 'monolog', 'handler' => NullHandler::class, 'handler_with' => ['level' => 'debug']]]);
    $log = new ArrayObject;
    Event::listen(MessageLogged::class, fn (MessageLogged $event) => $log->append([$event->message, $event->context['error'] ?? null, json_encode($event->context, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR), $event->level]));
    shortFirst($w);
    $lines = array_values(array_filter($log->getArrayCopy(), fn (array $line): bool => $line[0] === $message));

    // A server keeps warnings and worse (LOG_LEVEL in .env.example): a step that failed is never less than that.
    expect($lines)->toHaveCount(1)->and($lines[0][1])->toStartWith($reason)->and($lines[0][3])->toBe('warning')
        ->and(implode("\n", array_column($log->getArrayCopy(), 2)))->not->toContain('thousand')->not->toContain('cdn.example.com')->not->toContain('0a1b2c3d');
})->with([
    'the second engine refuses the sound' => ['soniox', fn () => shortHears(fn (): array => [['error' => ['message' => SHORT_SPILL]], 400]), 'Short-note check failed', 'HTTP 400'],
    'the comparison breaks' => ['soniox', function () {
        // The engine that would break the tie is there until the second engine has answered.
        elevenLabsHearsCustomers(lists: false);
        app(CredentialVault::class)->put('elevenlabs', 'api_key', 'xi_test_key_1234567890');
        shortHears(function (): string {
            app()->bind(ElevenLabsDriver::class, fn () => throw new RuntimeException(SHORT_SPILL));

            return 'So the website is nine thousand riyals.';
        });
    }, 'Short-note check failed', 'RuntimeException at '],
    'the third engine refuses the sound' => ['elevenlabs', function () {
        app(SettingsRepository::class)->set('budget.prices', ['groq' => ['voice_note' => 0.0001]]);
        shortHears(fn (int $side, string $engine): string => $engine === 'soniox' ? throw new RuntimeException(SHORT_SPILL) : ($side === 1 ? 'So the website is nine thousand riyals.' : 'So I must think about it.'));
    }, 'Short-note tie-breaker failed', 'RuntimeException at '],
    'the second version cannot begin' => ['soniox', function () {
        shortHears(fn (): string => 'Thank you for watching this wonderful video about gardens, trees and birds.');
        app()->bind(Retranscriber::class, fn () => throw new RuntimeException(SHORT_SPILL));
    }, 'Short-note check: no second version', 'RuntimeException at '],
]);
