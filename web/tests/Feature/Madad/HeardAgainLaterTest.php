<?php

declare(strict_types=1);

use App\Http\Resources\TranscriptResource;
use App\Jobs\DoubleCheckJob;
use App\Models\AccountExport;
use App\Models\CaptureSession;
use App\Models\ProviderDeletion;
use App\Models\ProviderRequest;
use App\Models\Transcript;
use App\Models\UsageLedgerEntry;
use App\Services\Accounts\AccountExporter;
use App\Services\ActivityFeed;
use App\Services\CredentialVault;
use App\Services\DoubleCheck;
use App\Services\InterfaceFlags;
use App\Services\Madad\Agreed\Draft\PageWriter;
use App\Services\Madad\Agreed\Draft\SecondReader;
use App\Services\Madad\Facts\Claim;
use App\Services\Madad\Facts\Gates;
use App\Services\Madad\Facts\Lines;
use App\Services\Madad\Reading\FactModel;
use App\Services\ProviderCopyEraser;
use App\Services\SettingsRepository;
use App\Services\TranscriptEditor;
use App\Services\TranscriptExporter;
use App\Services\Usage\AiOff;
use App\Stt\Audio\AudioPrep;
use App\Stt\Data\FinalJobRequest;
use App\Stt\Drivers\AssemblyAiDriver;
use App\Stt\Drivers\GroqWhisperDriver;
use App\Stt\EngineLimits;
use App\Stt\GroqPacer;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Sleep;
use Tests\Feature\Api\Support\Fixtures;
use Tests\Feature\Api\Support\InteractsWithDeviceApi;

require_once __DIR__.'/Support/draft_world.php';

uses(InteractsWithDeviceApi::class);

/*
| A second engine hears the unsure lines of a call again. When it has no room for all of them, the rest is heard a little later, by the
| next engine, or not at all: then nobody says that it was, and for Madad the line stays in doubt. All people, days and prices are invented.
*/

const LATER_KEY = 'gsk_test_key_1234567890';

const LATER_DAY = ['Well, I will send all the new photos to you by 21 August.', 'Well, I will send all the new photos to you by 25 August.'];

const LATER_PRICE = 'So the website is five thousand riyals.';

beforeEach(function () {
    config(['madad.open' => true]);
    app(InterfaceFlags::class)->set(InterfaceFlags::MD_PEOPLE, true, 0, [], [], 'everyone');
    app(CredentialVault::class)->put('anthropic', 'api_key', 'sk-ant-test-1234567890');
    app(CredentialVault::class)->put('soniox', 'api_key', 'snx_test_key_1234567890');
    app(CredentialVault::class)->put('groq', 'api_key', LATER_KEY);
    app(SettingsRepository::class)->set('accuracy.double_check', true);
    $this->model = new ReadCallJobModel;
    app()->instance(FactModel::class, $this->model);
    $this->prep = new class(app(SettingsRepository::class)) extends AudioPrep
    {
        /** How often the sound of a call was opened. */
        public int $opened = 0;

        public ?Closure $during = null;

        public function available(): bool
        {
            return true;
        }

        public function extractChannel(string $input, ?int $channel, string $out): string
        {
            $this->opened++;
            $this->during === null ? null : ($this->during)();
            file_put_contents($out, 'side');

            return $out;
        }

        public function cut(string $wav, float $startS, float $endS, string $out): string
        {
            // Each line of a test's call begins ten seconds after the one before it.
            file_put_contents($out, 'line-'.(int) round($startS / 10).'-');

            return $out;
        }
    };
    app()->instance(AudioPrep::class, $this->prep);
    $this->ears = new ArrayObject;
    $this->ran = new WeakMap;
    Queue::fake();
    $this->freezeSecond();
    $this->travelTo('2027-08-03 10:00:00');
    laterHears(fn (): string => LATER_DAY[1]);
});

/** A finished call of a person's file, written by Soniox, which was not sure of the first word of each line. */
function laterCall(array $said, string $writer = 'soniox'): array
{
    $w = readJobCall(readJobFile(), $said);
    $words = fn (string $text): array => array_map(fn (string $word, int $n): array => ['text' => $word, 'start_ms' => 0, 'end_ms' => 500, 'confidence' => $n === 0 ? 0.2 : 0.95], explode(' ', $text), array_keys(explode(' ', $text)));
    $w['transcript']->update(['provider' => $writer, 'segments' => array_map(fn (array $line): array => [...$line, 'words' => $words($line['text'])], $w['transcript']->segments)]);
    test()->makeReadyRecording($w['session'], Fixtures::audio(4000));

    return $w;
}

function laterLines(int $count): array
{
    return array_fill(0, $count, ['Me', LATER_DAY[0]]);
}

/** What each engine writes for a line; a Closure that gives an array makes the whole answer: its body, its status and its headers. */
function laterHears(Closure $says): void
{
    test()->resetHttpFakes();
    $line = function (HttpRequest $request, string $engine) use ($says): string|array {
        $n = preg_match('/line-(\d+)-/', $request->body(), $m) === 1 ? (int) $m[1] : -1;
        test()->ears->append([$engine, $n]);

        return $says($n, $engine);
    };
    Http::fake([
        'api.groq.com/*' => function (HttpRequest $request) use ($line) {
            $text = $line($request, 'groq');

            return is_array($text) ? Http::response(...$text) : Http::response(['task' => 'transcribe', 'language' => 'english', 'duration' => 2.6, 'text' => $text,
                'segments' => [['id' => 0, 'start' => 0.0, 'end' => 2.6, 'text' => $text, 'avg_logprob' => -0.2, 'compression_ratio' => 1.2, 'no_speech_prob' => 0.01]], 'words' => []], 200);
        },
        'api.elevenlabs.io/v1/speech-to-text' => fn (HttpRequest $request) => Http::response(['transcription_id' => 'tr_clip', 'text' => $line($request, 'elevenlabs')], 200),
        'api.elevenlabs.io/*' => Http::response([], 200),
        '*' => Http::response(['error' => 'nobody asks this one'], 500),
    ]);
}

/** @return list<array{0: string, 1: int}> which engine was sent which line, in this order */
function laterSent(): array
{
    return test()->ears->getArrayCopy();
}

/** Requests that were sent with our key, or with [$key], [$ago] seconds ago. */
function laterUsed(int $count, int $ago, string $key = LATER_KEY): void
{
    foreach (range(1, $count) as $_) {
        ProviderRequest::query()->create(['provider' => 'groq', 'key_id' => GroqPacer::keyId($key), 'audio_ms' => 10_000, 'requested_at' => now()->subSeconds($ago)]);
    }
}

function laterFirst(array $w): array
{
    (new DoubleCheckJob($w['transcript']->id))->handle(app(DoubleCheck::class));

    return laterSaid($w);
}

/** What stands in the data about the check when it is over. */
function laterSaid(array $w): array
{
    return $w['transcript']->refresh()->meta['double_check'] ?? [];
}

/** The checks that wait in the queue, the oldest first. */
function laterWaiting(): array
{
    return Queue::pushed(DoubleCheckJob::class)->reject(fn (DoubleCheckJob $job): bool => isset(test()->ran[$job]))->sortBy(fn (DoubleCheckJob $job): int => $job->delay?->getTimestamp() ?? 0)->values()->all();
}

/** Runs what waits when it is due, as the queue's worker does. */
function laterRun(int $most = 60): int
{
    for ($done = 0; $done < $most && ($job = laterWaiting()[0] ?? null) !== null; $done++) {
        test()->ran[$job] = true;
        $job->delay !== null && $job->delay->gt(now()) ? test()->travelTo($job->delay) : null;
        unserialize(serialize($job))->handle(app(DoubleCheck::class));
    }

    return $done;
}

/** @return list<int> the lines that have what a second engine heard */
function laterHeard(array $w): array
{
    return array_keys(array_filter($w['transcript']->refresh()->segments, fn (array $line): bool => isset($line['second_reading']) || isset($line['check'])));
}

/** @return list<int> the lines that Madad must not be sure of, because only one engine heard them */
function laterInDoubt(array $w): array
{
    return array_keys(array_filter(Lines::ofCall($w['transcript']->refresh()->segments), fn ($line): bool => ! $line->clear));
}

/** @return list<int> the lines in doubt for which there is no answer; a line that another day was heard for is in doubt too, but has one */
function laterUnheard(array $w): array
{
    return array_values(array_diff(laterInDoubt($w), laterHeard($w)));
}

/** @return list<int> the milliseconds in each row of what the check of a call has cost so far, the oldest first */
function laterCosts(array $w): array
{
    return UsageLedgerEntry::query()->where('report_id', 'like', 'check/'.$w['transcript']->id.'/%')->orderBy('id')->pluck('billed_ms')->all();
}

function laterBilled(array $w): int
{
    return (int) UsageLedgerEntry::query()->where('report_id', 'like', 'check/'.$w['transcript']->id.'/%')->sum('billed_ms');
}

/** @return array{0: int, 1: array<string, int>} how many facts pass, and why the others do not */
function laterGate(array $w, string $quote, string $kind): array
{
    $passed = Gates::run('call', Lines::ofCall($w['transcript']->refresh()->segments), [new Claim('L1', $quote, $kind, 'said')], now());

    return [count($passed->facts), $passed->dropped];
}

/*
| The three cases that were measured: 12 unsure lines, the free plan of Groq, 10 requests a minute and 100 a day.
*/

it('hears the two lines that found no room in the first minute a minute later, and no line twice', function () {
    $w = laterCall(laterLines(12));
    expect(laterFirst($w))->toBe([])->and(laterSent())->toHaveCount(10)->and(laterHeard($w))->toBe(range(0, 9))->and(laterUnheard($w))->toBe([10, 11]);
    $job = laterWaiting()[0];
    expect(laterWaiting())->toHaveCount(1)->and($job->delay->getTimestamp() - now()->getTimestamp())->toBe(60);

    laterRun();

    expect(laterSent())->toBe(array_map(fn (int $n): array => ['groq', $n], range(0, 11)))
        ->and(laterHeard($w))->toBe(range(0, 11))->and(laterUnheard($w))->toBe([])->and(laterInDoubt($w))->toBe(range(0, 11))->and(laterWaiting())->toBe([])
        ->and(laterSaid($w))->toBe(['provider' => 'groq', 'checked' => 12, 'disagreements' => 0, 'failed' => 0, 'at' => now()->toAtomString()])
        ->and(laterBilled($w))->toBe(120_000)
        ->and($w['transcript']->meta)->not->toHaveKey('double_check_left');
});

it('hears all lines when others have used nine of the ten requests of this minute', function () {
    $w = laterCall(laterLines(12));
    laterUsed(9, 10);
    laterFirst($w);
    expect(laterSent())->toHaveCount(1)->and(laterUnheard($w))->toBe(range(1, 11));

    laterRun();

    expect(array_column(laterSent(), 1))->toBe(range(0, 11))->and(laterHeard($w))->toBe(range(0, 11))->and(laterUnheard($w))->toBe([])
        ->and(laterSaid($w))->toMatchArray(['checked' => 12, 'failed' => 0])
        ->and(now()->diffInMinutes('2027-08-03 10:00:00', true))->toBeLessThanOrEqual(15);
});

it('says the true number and keeps every line in doubt when the requests of the day are used', function () {
    $w = laterCall(laterLines(12));
    laterUsed(100, 7200);

    // No other engine may hear it: Soniox has a key, but it wrote the text itself. Nobody was asked, so nobody is named.
    expect(laterFirst($w))->toBe(['provider' => null, 'checked' => 0, 'of' => 12, 'disagreements' => 0, 'failed' => 0, 'at' => now()->toAtomString()])
        ->and(laterSent())->toBe([])->and(laterWaiting())->toBe([])->and(laterBilled($w))->toBe(0)
        ->and(laterInDoubt($w))->toBe(range(0, 11))
        ->and($this->prep->opened)->toBe(0); // three hours of sound are not opened for nothing
});

/*
| Where the lines go.
*/

it('gives the lines to the next engine that may hear customers when the first one has no room for longer than 15 minutes', function () {
    elevenLabsHearsCustomers(lists: false);
    app(CredentialVault::class)->put('elevenlabs', 'api_key', 'xi_test_key_1234567890');
    $w = laterCall(laterLines(12));
    laterUsed(95, 7200);

    expect(laterFirst($w))->toMatchArray(['checked' => 12, 'failed' => 0])
        ->and(array_count_values(array_column(laterSent(), 0)))->toBe(['groq' => 5, 'elevenlabs' => 7])
        ->and(array_column(laterSent(), 1))->toBe(range(0, 11))
        ->and(laterUnheard($w))->toBe([])->and(laterWaiting())->toBe([])
        ->and($w['transcript']->segments[4]['second_reading']['provider'])->toBe('groq')->and($w['transcript']->segments[5]['second_reading']['provider'])->toBe('elevenlabs')
        ->and(UsageLedgerEntry::query()->where('report_id', 'like', 'check/%')->orderBy('provider')->pluck('provider')->all())->toBe(['elevenlabs', 'groq']);
});

it('waits for the first engine when it has room again soon, though another one is ready', function () {
    elevenLabsHearsCustomers(lists: false);
    app(CredentialVault::class)->put('elevenlabs', 'api_key', 'xi_test_key_1234567890');
    $w = laterCall(laterLines(12));
    laterFirst($w);
    laterRun();

    expect(array_count_values(array_column(laterSent(), 0)))->toBe(['groq' => 12]);
});

it('takes a refusal of the engine itself for "no room", and asks for that line again', function () {
    $refused = 0;
    laterHears(function (int $n) use (&$refused): string|array {
        return $n === 1 && $refused++ === 0 ? [['error' => ['message' => 'rate limit']], 429, ['Retry-After' => '50']] : LATER_DAY[1];
    });
    $w = laterCall(laterLines(3));
    laterFirst($w);
    expect(laterWaiting()[0]->delay->getTimestamp() - now()->getTimestamp())->toBe(50);
    laterRun();

    expect(array_column(laterSent(), 1))->toBe([0, 1, 1, 2])->and(laterHeard($w))->toBe([0, 1, 2])->and(laterSaid($w))->toMatchArray(['checked' => 3, 'failed' => 0]);
});

it('does not hold a person\'s own key to our limits, and does not count it as ours', function () {
    $own = 'gsk_a_persons_own_key_123';
    laterUsed(100, 7200);
    $clip = tempnam(sys_get_temp_dir(), 'clip');
    file_put_contents($clip, 'line-0-');
    expect(app(GroqWhisperDriver::class)->withKey($own)->transcribeClip($clip, 2.0, 'en')['text'])->toBe(LATER_DAY[1]);
    unlink($clip);

    ProviderRequest::query()->delete();
    laterUsed(250, 30, $own);
    $w = laterCall(laterLines(5));
    expect(laterFirst($w))->toMatchArray(['checked' => 5, 'failed' => 0]);
});

/*
| Too late, twice, in the wrong order, never.
*/

it('names no time later than 15 minutes after the first try, however often there is no room', function () {
    $w = laterCall(laterLines(12));
    laterHears(fn (): array => [['error' => ['message' => 'rate limit']], 429, ['Retry-After' => '120']]);
    laterFirst($w);
    $runs = laterRun();

    expect($runs)->toBe(7)->and(now()->toDateTimeString())->toBe('2027-08-03 10:14:00')
        ->and(laterSaid($w))->toMatchArray(['checked' => 0, 'of' => 12, 'failed' => 0])->and(laterInDoubt($w))->toBe(range(0, 11))->and(laterWaiting())->toBe([]);
});

it('still hears the lines when the worker comes late, and does not wait once more after that', function () {
    $w = laterCall(laterLines(12));
    laterFirst($w);
    $this->travel(40)->minutes();
    laterUsed(9, 5);
    laterRun();

    expect(laterSent())->toHaveCount(11)->and(laterSaid($w))->toMatchArray(['checked' => 11, 'of' => 12])->and(laterUnheard($w))->toBe([11])->and(laterWaiting())->toBe([]);
});

it('sends nothing twice when the queue brings the same job two times', function () {
    $w = laterCall(laterLines(12));
    laterFirst($w);
    laterFirst($w); // the first one once more, while the rest waits
    $job = laterWaiting()[0];
    expect(laterSent())->toHaveCount(10)->and(laterWaiting())->toHaveCount(1);
    $this->travel(61)->seconds();
    foreach ([1, 2] as $_) {
        $job->handle(app(DoubleCheck::class));
    }

    expect(array_column(laterSent(), 1))->toBe(range(0, 11))->and(laterBilled($w))->toBe(120_000)->and(laterSaid($w))->toMatchArray(['checked' => 12]);
});

it('hears both calls whole that end in the same minute', function () {
    $one = laterCall(laterLines(8));
    $other = laterCall(laterLines(8));
    laterFirst($one);
    laterFirst($other);
    expect(laterSent())->toHaveCount(10);
    laterRun();

    expect(laterSent())->toHaveCount(16)->and(laterHeard($one))->toBe(range(0, 7))->and(laterHeard($other))->toBe(range(0, 7))
        ->and([laterSaid($one)['checked'], laterSaid($other)['checked']])->toBe([8, 8]);
});

it('leaves a line alone that a person corrected while it waited, and takes no thirteenth line in its place', function () {
    $w = laterCall(laterLines(16));
    laterFirst($w);
    app(TranscriptEditor::class)->edit($w['transcript']->refresh(), [10 => 'I will send all the new photos to you by 22 August.']);
    laterRun();

    expect(array_column(laterSent(), 1))->toBe([...range(0, 9), 11])->and(laterSaid($w))->toMatchArray(['checked' => 11, 'failed' => 0])->not->toHaveKey('of');
    $line = $w['transcript']->refresh()->segments[10];
    expect($line)->not->toHaveKey('second_reading')->not->toHaveKey('check')->not->toHaveKey('not_heard_again')->and(laterUnheard($w))->toBe([12, 13, 14, 15]); // nobody hears those behind the twelfth
});

it('keeps an unsure line behind the twelfth in doubt, and says how many there are', function () {
    app(SettingsRepository::class)->set('groq.plan', 'developer'); // room for all
    laterHears(fn (int $n): string => $n < 12 ? 'Well, let us see.' : 'So the website is nine thousand riyals.');
    $w = laterCall([...array_fill(0, 12, ['Me', 'Well, let us see.']), ['Me', LATER_PRICE]]);

    expect(laterFirst($w))->toMatchArray(['checked' => 12, 'beyond' => 1])->and(laterSent())->toHaveCount(12)->and(laterInDoubt($w))->toBe([12]);
    readJobRun();
    expect(readJobDoor($w)->facts())->toBe([]);
});

it('sends nothing of a call that was deleted while its lines waited', function (Closure $delete) {
    $w = laterCall(laterLines(12));
    laterFirst($w);
    $delete($w);
    laterRun();

    expect(laterSent())->toHaveCount(10)->and(laterWaiting())->toBe([]);
})->with([
    'in the bin' => [fn (array $w) => $w['session']->delete()],
    'gone for good' => [fn (array $w) => $w['session']->forceDelete()],
]);

it('begins no check of a call that is in the bin', function () {
    $w = laterCall(laterLines(3));
    $w['session']->delete();
    laterFirst($w);

    expect(laterSent())->toBe([]);
});

it('lets the old lines go when the call is transcribed anew while they wait', function () {
    $w = laterCall(laterLines(12));
    laterFirst($w);
    $this->travel(30)->seconds();
    $w['transcript']->refresh()->update(['provider' => 'assemblyai', 'completed_at' => now(), 'segments' => array_map(fn (array $line): array => array_diff_key($line, ['words' => 1, 'second_reading' => 1, 'not_heard_again' => 1]), $w['transcript']->segments)]);
    laterRun();

    expect(laterSent())->toHaveCount(10)->and(laterHeard($w))->toBe([])->and(laterInDoubt($w))->toBe([])->and($w['transcript']->meta)->not->toHaveKey('double_check_left');
});

it('stops when the check is switched off or the money is used up while lines wait, and keeps them in doubt', function (Closure $stop, string $why) {
    $w = laterCall(laterLines(12));
    laterFirst($w);
    $stop();
    laterRun();

    expect(laterSent())->toHaveCount(10)->and(laterSaid($w))->toMatchArray(['checked' => 10, 'of' => 12, 'skipped' => $why])->and(laterUnheard($w))->toBe([10, 11])->and(laterWaiting())->toBe([]);
})->with([
    'switched off' => [function () {
        app(SettingsRepository::class)->set('accuracy.double_check', false);
        app(SettingsRepository::class)->set('accuracy.double_check_clients', false);
    }, 'turned_off'],
    'the limit' => [function () {
        app(SettingsRepository::class)->set('budget.monthly_minutes', 1);
        UsageLedgerEntry::query()->create(['user_id' => Transcript::query()->firstOrFail()->captureSession->user_id, 'source' => 'device', 'report_id' => 'seed-limit', 'use_case' => 'dictation', 'provider' => 'assemblyai',
            'duration_ms' => 120_000, 'channels' => 1, 'billed_ms' => 120_000, 'unit_price_usd' => 0.45, 'cost_usd' => 0.015, 'billable' => true, 'occurred_at' => now()]);
    }, 'limit_reached'],
]);

it('keeps the lines in doubt when the job dies, and pays for none of them again', function () {
    $w = laterCall(laterLines(3));
    $this->prep->during = fn () => throw new Error('the worker is gone');
    expect(fn () => laterFirst($w))->toThrow(Error::class);
    $this->prep->during = null;

    expect(laterInDoubt($w))->toBe([0, 1, 2])->and(laterSaid($w))->toBe([]);
    laterFirst($w);
    expect(laterSent())->toBe([]);
});

it('keeps a line in doubt whose clip got lost, does not send it again, and stops after two', function () {
    $w = laterCall(laterLines(3));
    laterHears(fn (int $n): string|array => $n === 1 ? [['error' => ['message' => 'gone']], 400] : LATER_DAY[1]);
    expect(laterFirst($w))->toMatchArray(['checked' => 2, 'of' => 3, 'failed' => 1])->and(laterUnheard($w))->toBe([1])->and(laterWaiting())->toBe([]);

    $w = laterCall(laterLines(5));
    laterHears(fn (): array => [['error' => ['message' => 'gone']], 400]);
    $this->ears = new ArrayObject;
    expect(laterFirst($w))->toMatchArray(['checked' => 0, 'of' => 5, 'failed' => 2])->and(laterSent())->toHaveCount(2)->and(laterInDoubt($w))->toBe(range(0, 4));
});

it('keeps a line in doubt in which the second engine heard nothing', function () {
    $w = laterCall(laterLines(2));
    laterHears(fn (int $n): string => $n === 0 ? '' : LATER_DAY[0]);

    expect(laterFirst($w))->toMatchArray(['checked' => 2, 'disagreements' => 0])->and(laterInDoubt($w))->toBe([0]);
});

it('keeps the lines in doubt when there is nobody to hear them', function () {
    app(CredentialVault::class)->forget('groq', 'api_key');
    $w = laterCall(laterLines(2));

    expect(laterFirst($w))->toBe(['skipped' => 'no_second_engine', 'at' => now()->toAtomString()])->and(laterInDoubt($w))->toBe([0, 1]);
});

it('goes on with a job that was queued before it knew of a second try', function () {
    $old = (new ReflectionClass(DoubleCheckJob::class))->newInstanceWithoutConstructor();
    $w = laterCall(laterLines(2));
    (new ReflectionProperty(DoubleCheckJob::class, 'transcriptId'))->setValue($old, $w['transcript']->id);
    $old->handle(app(DoubleCheck::class));

    expect(laterSent())->toHaveCount(2);
});

/*
| What Madad and what everybody else sees.
*/

it('saves nothing of a line that only one engine heard as known, and saves it when both heard the same', function (string $line, string $quote, string $kind) {
    laterHears(fn (): string => $line);
    $heard = laterCall([['Me', $line]]);
    laterFirst($heard);
    expect(laterGate($heard, $quote, $kind))->toBe([1, []]);

    laterUsed(100, 7200);
    $missed = laterCall([['Me', $line]]);
    laterFirst($missed);
    expect(laterGate($missed, $quote, $kind))->toBe([0, ['unclear' => 1]]);
})->with([
    'en: a price' => [LATER_PRICE, 'the website is five thousand riyals', 'price'],
    'en: a day' => [LATER_DAY[0], 'I will send all the new photos to you by 21 August', 'promise'],
    'en: a not' => ['Well, if it rains we cannot do the roof before the summer.', 'if it rains we cannot do the roof before the summer', 'condition'],
    'ar: a price' => ['طيب سعر الموقع الجديد خمسة آلاف ريال.', 'سعر الموقع الجديد خمسة آلاف ريال', 'price'],
    'ar: a day' => ['طيب سأرسل كل الصور الجديدة إلى المكتب يوم 21 أغسطس.', 'سأرسل كل الصور الجديدة إلى المكتب يوم 21 أغسطس', 'promise'],
    'ur: a price' => ['اچھا نئی ویب سائٹ پانچ ہزار ریال کی ہے۔', 'نئی ویب سائٹ پانچ ہزار ریال کی ہے', 'price'],
    'ur: a day' => ['اچھا میں 21 اگست تک نئی تصویریں بھیج دوں گا۔', 'میں 21 اگست تک نئی تصویریں بھیج دوں گا', 'promise'],
]);

/** What the second engine writes for each line of a call that the first one wrote in [$language]: line => answer, one after the other. */
function laterAnswers(string $language, array $said): array
{
    app(SettingsRepository::class)->set('groq.plan', 'developer'); // room for all
    laterHears(fn (int $n): string => $said[$n][1]);
    $w = laterCall(array_map(fn (array $pair): array => ['Me', $pair[0]], $said));
    $w['transcript']->update(['segments' => array_map(fn (array $line): array => [...$line, 'language' => $language], $w['transcript']->segments)]);
    laterFirst($w);

    return $w;
}

// This table is the rule (App\Stt\SameLine): the same words in the same order, or the doubt stays. One line too many in doubt is better than one that is falsely sure.
it('takes the doubt from a line only when both engines wrote the same words in the same order', function (string $language, bool $counts, array $said) {
    $w = laterAnswers($language, $said);

    expect(laterSaid($w))->toMatchArray(['checked' => count($said), 'failed' => 0])
        ->and(array_map(fn (int $i): array => $said[$i], laterInDoubt($w)))->toBe($counts ? [] : $said);
})->with([
    'en: the same words' => ['en', true, [
        ['We will do the roof tomorrow.', 'we will do the roof tomorrow'],
        ['We will do the roof tomorrow.', ' "We will do the roof, tomorrow!" '],
        ['Send the photos to Ahmed.', 'send the photos to ahmed'],
        ["It's the same roof.", 'it’s the same roof'],
        ['Nine thousand.', '9000'],
        ['The price is nine thousand riyals.', 'The price is 9,000 riyals.'],
        ['They pay $9,000 at five.', 'They pay $9000 at 5'],
        ['They pay ₨9,000 for the roof.', 'they pay ₨9000 for the roof'],
        ['It is –9 on the roof.', 'it is –9 on the roof'],
        ['The price – nine thousand.', 'The price, 9,000.'],
    ]],
    'en: the same line, written another way' => ['en', false, [
        ['We will do the roof tomorrow.', "We'll do the roof tomorrow."],
        ['The price is nine thousand riyals.', 'The price is 9,000 SAR.'],
        ['The colour is grey.', 'The color is gray.'],
        ['Okay, sure.', 'OK, sure.'],
        ['Yeah.', 'Yes.'],
        ['No, no, no.', 'No.'],
    ]],
    'en: something else' => ['en', false, [
        ['We will do the roof tomorrow.', 'Thank you for watching.'],
        ['We will do the roof tomorrow.', 'Subtitles by the Amara.org community'],
        ['We will do the roof tomorrow.', 'We will call the office later.'],
        ['We will do the roof tomorrow.', 'Tomorrow.'],
        ['We will do the roof tomorrow.', ''],
        ['We will do the roof tomorrow.', '...'],
        ['The price is nine thousand riyals.', '9,000 riyals.'],
        ['Thank you.', 'Thank you for watching.'],
        ['Good.', 'Good. Thank you for watching.'],
        ['Nine thousand.', '5000'],
        ['Yes.', 'No.'],
    ]],
    'en: other letters, and a "not" that nobody sees who reads English' => ['en', false, [
        ['We will do the roof tomorrow.', 'ہم کل چھت کا کام کریں گے'],
        ['We will do the roof tomorrow.', 'Спасибо за просмотр'],
        ['We will do the roof tomorrow.', 'हम कल छत का काम करेंगे'],
        ['OK, I agree.', 'OK, 不 agree.'],
        ['OK sir theek hai done', 'OK sir theek nahi hai done'],
    ]],
    'ur: the same words' => ['ur', true, [
        ['قیمت نو ہزار ریال ہے', 'قیمت 9,000 ریال ہے'],
        ['ہم چھت کا کام کریں گے۔', 'هم چھت كا كام كريں گے'],
        ['اُس نے چھت کا کام کیا', 'اس نے چھت کا کام کیا'],
        ['اس نے چھت کا کام کیا', 'اُس نے چھت کا کام کیا'],
    ]],
    'ur: the same line, written another way' => ['ur', false, [
        ['پیر کو آئیں گے', 'پیر کو آئینگے'],
        ['یہ کام کردیں', 'یہ کام کر دیں'],
        ['ہاں', 'haan'],
        ['نہیں', 'nahi'],
    ]],
    'ur: something else' => ['ur', false, [
        ['ہم کل چھت کا کام کریں گے', 'شکریہ دیکھنے کے لیے'],
        ['ہم کل چھت کا کام کریں گے', 'ہم کل دفتر میں بات کریں گے'],
        ['ہم کل چھت کا کام کریں گے', 'ہاں'],
        ['ہم کل چھت کا کام کریں گے', 'We will do the roof work'],
        ['قیمت نو ہزار ریال ہے', '9000'],
        ['ہاں', 'nahi'],
        ['نہیں', 'haan'],
    ]],
    'ur: a word in Roman letters that nobody sees who reads Urdu' => ['ur', false, [
        ['ہم چھت کا کام کریں گے', 'hum chhat ka kaam nahi karenge'],
        ['ہم چھت کا کام کریں گے', 'ہم چھت کا کام nahi کریں گے'],
        ['ہم چھت کا کام کریں گے', 'ہم چھت کا کام not کریں گے'],
        ['ہم چھت کا کام nahi کریں گے', 'ہم چھت کا کام کریں گے'],
        ['قیمت نو ہزار ریال ہے', 'qeemat paanch hazar riyal hai'],
        ['مجھے ستر چاہیے', 'mujhe satrah chahiye'],
        ['مجھے saat چاہیے', 'مجھے saath چاہیے'],
    ]],
    'ar: the same words' => ['ar', true, [
        ['السعر تسعة آلاف ريال', 'السعر 9000 ريال'],
        ['السعر تسعة آلاف ريال', 'السعر ٩٠٠٠ ريال'],
        ['سنرسل الصور الجديدة غدا.', 'سَنُرسل الصّور الجديـدة غدًا'],
        ['سنرسل الصور في المكتب', 'سنرسل الصور فی المکتب'],
        ['سيُدفع السعر غدا', 'سيدفع السعر غدا'],
        ['سيُدفع السعر غدا', 'سيُـدفع السعر غدا.'],
        ['السعر تِسعة آلاف ريال', 'السعر 9000 ريال'],
    ]],
    'ar: the same line, written another way' => ['ar', false, [
        ['نبدأ يوم الاثنين', 'نبدأ يوم الإثنين'],
        ['سنرسل الصور الجديدة غدا', 'سنرسل الصور الجديده غداً'],
        ['نعم', 'نعم، نعم'],
    ]],
    'ar: something else' => ['ar', false, [
        ['السعر تسعة آلاف ريال', 'شكرا على المشاهدة'],
        ['السعر تسعة آلاف ريال', 'ترجمة نانسي قنقر'],
        ['السعر تسعة آلاف ريال', 'اشترك في القناة'],
        ['السعر تسعة آلاف ريال', 'تسعة آلاف'],
        ['نبدأ يوم الاثنين', 'We start on Monday'],
        ['نعم', 'لا'],
        ['لا', 'na'],
    ]],
    'en: one other word, that no number and no "not" tells' => ['en', false, [
        ['Please send the invoice to Ahmed before the meeting on the roof.', 'Please send the invoice to Hamad before the meeting on the roof.'],
        ['Please send the invoice to Jamal before the meeting on the roof.', 'Please send the invoice to Kamal before the meeting on the roof.'],
        ['The boxes for the roof go from here to Dubai on the ship.', 'The boxes for the roof go from here to Doha on the ship.'],
        ['Pay a quarter when the roof is done.', 'Pay a third when the roof is done.'],
        ['Double the price when the roof is done.', 'Triple the price when the roof is done.'],
        ['They paid for the new roof twice.', 'They paid for the new roof once.'],
        ['We refuse the new price for the roof.', 'We accept the new price for the roof.'],
        ['We will do the roof before Sunday.', 'We will do the roof after Sunday.'],
        ['It is more than nine thousand riyals for the roof.', 'It is less than nine thousand riyals for the roof.'],
        ['Bring the keys of the flat 12B with you.', 'Bring the keys of the flat 12C with you.'],
        ['The photos of the roof are with him now.', 'The photos of the roof are with you now.'],
    ]],
    'en: a word that only one of the two heard' => ['en', false, [
        ['Please send the photos of the roof to Ahmed.', 'Please send the photos of the roof to.'],
        ['Send the photos of the roof to the office.', 'Send the photos of the old roof to the office.'],
        ['We only do the roof and the walls.', 'We do the roof and the walls.'],
        ['We will do the roof if they pay.', 'We will do the roof, they pay.'],
        ['The whole roof costs nine thousand.', 'The whole roof costs nine thousand dollars.'],
    ]],
    'ur: one other word, also in other letters' => ['ur', false, [
        ['یہ بل احمد کو چھت کے کام سے پہلے دینا ہے', 'یہ بل حامد کو چھت کے کام سے پہلے دینا ہے'],
        ['یہ بل جمال کو چھت کے کام سے پہلے دینا ہے', 'یہ بل کمال کو چھت کے کام سے پہلے دینا ہے'],
        ['چھت کے کام کی قیمت دگنی ہے', 'چھت کے کام کی قیمت تگنی ہے'],
        ['انہوں نے چھت کے کام سے انکار کیا ہے', 'انہوں نے چھت کے کام سے اقرار کیا ہے'],
        ['ہم چھت کا کام عید سے پہلے کریں گے', 'ہم چھت کا کام عید کے بعد کریں گے'],
        ['یہ بل احمد کو چھت کے کام سے پہلے دینا ہے', 'یہ بل Hamad کو چھت کے کام سے پہلے دینا ہے'],
        ['یہ بل جمال کو چھت کے کام سے پہلے دینا ہے', 'یہ بل Kamal کو چھت کے کام سے پہلے دینا ہے'],
        ['چھت کے کام کی قیمت دگنی ہے', 'چھت کے کام کی قیمت tigni ہے'],
    ]],
    'ar: one other word' => ['ar', false, [
        ['أرسل الفاتورة إلى أحمد قبل الاجتماع في المكتب', 'أرسل الفاتورة إلى حامد قبل الاجتماع في المكتب'],
        ['أرسل الفاتورة إلى جمال قبل الاجتماع في المكتب', 'أرسل الفاتورة إلى كمال قبل الاجتماع في المكتب'],
        ['نبدأ العمل في السقف قبل العيد', 'نبدأ العمل في السقف بعد العيد'],
    ]],
    'en: the same words, short or long, British or American' => ['en', false, [
        ["It's the same roof, and they're at the office.", 'It is the same roof, and they are at the office.'],
        ["We don't do the walls.", 'We do not do the walls.'],
        ['The theatre is in the centre.', 'The theater is in the center.'],
    ]],
    'en: a sound of somebody who thinks' => ['en', false, [
        ['Uhm, we will do the roof tomorrow.', 'We will do the roof tomorrow.'],
        ['We will do the roof tomorrow.', 'Hmm, we will do the roof tomorrow.'],
        ['We will do the roof tomorrow.', 'We will do roof tomorrow.'],
    ]],
    'ur: a sound of somebody who thinks' => ['ur', false, [['ہمم ہم چھت کا کام کریں گے', 'ہم چھت کا کام کریں گے']]],
    'ar: a sound of somebody who thinks' => ['ar', false, [['آه سنرسل الصور الجديدة غدا', 'سنرسل الصور الجديدة غدا']]],
    'en: a small word may say who, or that something follows from it' => ['en', false, [
        ['We will do the roof tomorrow.', 'will do the roof tomorrow'],
        ['So, nine thousand.', 'Nine thousand.'],
        ['Um, we will do the roof tomorrow.', 'We will do the roof tomorrow.'],
    ]],
    'ur: "is" is no filler, and a word in other letters may be another one' => ['ur', false, [
        ['ٹھیک ہے', 'ٹھیک'],
        ['ہم چھت کا کام کریں گے', 'hum chhat ka kaam karenge'],
        ['ہم چھت کا کام نہیں کریں گے', 'hum chhat ka kaam nahi karen ge'],
        ['کل meeting ہے', 'کل میٹنگ ہے'],
        ['کل میٹنگ ہے', 'کل meeting ہے'],
        ['یہ بل احمد کو دینا ہے', 'یہ بل Ahmed کو دینا ہے'],
        ['یہ بل جمال کو دینا ہے', 'یہ بل Jamal کو دینا ہے'],
    ]],
    'en: a number that is not plainly the same one' => ['en', false, [
        ['They want nine fifty for the roof.', 'They want 950 for the roof.'],
        ['The roof is nine thousand and the wall.', 'The roof is 9,000 the wall.'],
        ['Bring the keys of the flat 12B.', 'Bring the keys of the flat 12.'],
        ['The code of the door is 0900.', 'The code of the door is 900.'],
        ['The photos are for Sara & Ali.', 'The photos are for Sara Ali.'],
    ]],
    'en: another day, price or "not"' => ['en', false, [
        LATER_DAY,
        [LATER_PRICE, 'So the website is nine thousand riyals.'],
        ['We can do the roof before the summer.', 'We cannot do the roof before the summer.'],
    ]],
    'ur: another day, price or "not"' => ['ur', false, [
        ['میں 21 اگست تک نئی تصویریں بھیج دوں گا', 'میں 25 اگست تک نئی تصویریں بھیج دوں گا'],
        ['نئی ویب سائٹ پانچ ہزار ریال کی ہے', 'نئی ویب سائٹ نو ہزار ریال کی ہے'],
        ['ہم چھت کا کام کریں گے', 'ہم چھت کا کام نہیں کریں گے'],
    ]],
    'ar: another day, price or "not"' => ['ar', false, [
        ['سأرسل كل الصور الجديدة يوم 21 أغسطس', 'سأرسل كل الصور الجديدة يوم 25 أغسطس'],
        ['سعر الموقع الجديد خمسة آلاف ريال', 'سعر الموقع الجديد تسعة آلاف ريال'],
        ['سنرسل الصور الجديدة غدا', 'لن نرسل الصور الجديدة غدا'],
    ]],
    'ar: one letter, or an "and" before a number' => ['ar', false, [
        ['سنرسل الصور إلى ابنه', 'سنرسل الصور إلى ابنة'],
        ['ادفع السعر غدا', 'أدفع السعر غدا'],
        ['السعر على المكتب', 'السعر علي المكتب'],
        ['السعر وتسعة آلاف ريال', 'السعر 9000 ريال'],
    ]],
    'ur: one letter' => ['ur', false, [
        ['احمد نے پیسے دی', 'احمد نے پیسے دے'],
        ['احمد نے کہا', 'احمد نے کھا'],
    ]],
]);

it('keeps what the second engine heard with a line that stays in doubt for one other word', function (string $language, string $line, string $heard) {
    $w = laterAnswers($language, [[$line, $heard]]);
    $kept = $w['transcript']->segments[0];

    expect(laterInDoubt($w))->toBe([0])->and($kept)->not->toHaveKey('check')
        ->and($kept['second_reading'])->toBe(['provider' => 'groq', 'text' => $heard])
        ->and(laterSaid($w))->toMatchArray(['checked' => 1, 'disagreements' => 0]);

    // The same words: nothing is left to say about the line.
    $w = laterAnswers($language, [[$line, $line]]);
    expect(laterInDoubt($w))->toBe([])->and($w['transcript']->segments[0])->not->toHaveKey('check')->not->toHaveKey('second_reading');
})->with([
    'en' => ['en', 'Please send the invoice to Ahmed before the meeting on the roof.', 'Please send the invoice to Hamad before the meeting on the roof.'],
    'ur' => ['ur', 'یہ بل احمد کو چھت کے کام سے پہلے دینا ہے', 'یہ بل حامد کو چھت کے کام سے پہلے دینا ہے'],
    'ar' => ['ar', 'أرسل الفاتورة إلى أحمد قبل الاجتماع في المكتب', 'أرسل الفاتورة إلى حامد قبل الاجتماع في المكتب'],
]);

// Each of these small words once counted as a filler. A line that lost one says another "if", "may", "or", person, time or sum, and nobody would see it.
it('keeps the doubt, the words of the line and what was heard when only one of the two has a small word that changes what is said', function (string $language, string $line, string $heard) {
    foreach ([[$line, $heard], [$heard, $line]] as [$one, $other]) {
        $w = laterAnswers($language, [[$one, $other]]);
        $kept = $w['transcript']->segments[0];

        expect(laterInDoubt($w))->toBe([0])->and($kept['text'])->toBe($one)->and($kept['check']['text'] ?? $kept['second_reading']['text'] ?? null)->toBe($other);
    }
})->with([
    'ar: if' => ['ar', 'سأدفع تسعة آلاف ريال انتهى العمل', 'سأدفع تسعة آلاف ريال إن انتهى العمل'],
    'ar: may' => ['ar', 'ندفع تسعة آلاف ريال', 'قد ندفع تسعة آلاف ريال'],
    'ar: another person' => ['ar', 'أرسل الفاتورة إلى أحمد قبل الاجتماع', 'أرسل الفاتورة إلى أم أحمد قبل الاجتماع'],
    'ar: or' => ['ar', 'نبدأ العمل في السقف اليوم غدا', 'نبدأ العمل في السقف اليوم أم غدا'],
    'ar: good, or a name' => ['ar', 'أرسل الفاتورة إلى المكتب قبل الاجتماع', 'أرسل الفاتورة إلى طيب المكتب قبل الاجتماع'],
    'ar: that means' => ['ar', 'هذا العمل الجديد في السقف', 'هذا يعني العمل الجديد في السقف'],
    'ur: another person' => ['ur', 'یہ بل حبیبہ کو چھت کے کام سے پہلے دینا', 'یہ بل ام حبیبہ کو چھت کے کام سے پہلے دینا'],
    'ur: good' => ['ur', 'انہوں نے چھت کا کام کیا', 'انہوں نے چھت کا اچھا کام کیا'],
    'ur: he pays, he would pay' => ['ur', 'وہ چھت کے کام کے پیسے دیتا', 'وہ چھت کے کام کے پیسے دیتا ہے'],
    'ur: they pay, they would pay' => ['ur', 'وہ چھت کے کام کے پیسے دیتے', 'وہ چھت کے کام کے پیسے دیتے ہیں'],
    'ur: or' => ['ur', 'چھت کا کام احمد کرے کمال', 'چھت کا کام احمد کرے کہ کمال'],
    'ur: if' => ['ur', 'وہ پیسے دیں ہم چھت کا کام کریں', 'وہ پیسے دیں تو ہم چھت کا کام کریں'],
    'ur: he will, he may' => ['ur', 'احمد چھت کے کام کے پیسے دے', 'احمد چھت کے کام کے پیسے دے گا'],
    'ur: they will, they may' => ['ur', 'وہ چھت کے کام کے پیسے دیں', 'وہ چھت کے کام کے پیسے دیں گے'],
    'ur: she will, she may' => ['ur', 'سارہ چھت کے کام کے پیسے دے', 'سارہ چھت کے کام کے پیسے دے گی'],
    'ur: who' => ['ur', 'چھت کے کام کے پیسے دیں', 'ہم چھت کے کام کے پیسے دیں'],
    'Roman Urdu: another person' => ['ur', 'yeh bill Habiba ko chhat ke kaam se pehle dena', 'yeh bill um Habiba ko chhat ke kaam se pehle dena'],
    'Roman Urdu: good' => ['ur', 'unhon ne chhat ka kaam kiya', 'unhon ne chhat ka acha kaam kiya'],
    'Roman Urdu: he pays, he would pay' => ['ur', 'woh chhat ke kaam ke paise deta', 'woh chhat ke kaam ke paise deta hai'],
    'Roman Urdu: they pay, they would pay' => ['ur', 'woh chhat ke kaam ke paise dete', 'woh chhat ke kaam ke paise dete hain'],
    'Roman Urdu: whose' => ['ur', 'paise Ahmed bhai ko chhat par dena', 'paise Ahmed ke bhai ko chhat par dena'],
    'Roman Urdu: or' => ['ur', 'chhat ka kaam Ahmed kare Kamal', 'chhat ka kaam Ahmed kare keh Kamal'],
    'Roman Urdu: if' => ['ur', 'woh paise dein hum chhat ka kaam karein', 'woh paise dein to hum chhat ka kaam karein'],
    'Roman Urdu: he will, he may' => ['ur', 'Ahmed chhat ke kaam ke paise de', 'Ahmed chhat ke kaam ke paise de ga'],
    'Roman Urdu: they will, they may' => ['ur', 'woh chhat ke kaam ke paise dein', 'woh chhat ke kaam ke paise dein ge'],
    'Roman Urdu: she will, she may' => ['ur', 'Sara chhat ke kaam ke paise de', 'Sara chhat ke kaam ke paise de gi'],
    'Roman Urdu: who' => ['ur', 'chhat ke kaam ke paise dein', 'hum chhat ke kaam ke paise dein'],
    'Roman Urdu: no' => ['ur', 'chhat ka kaam Ahmed kare', 'uh uh chhat ka kaam Ahmed kare'],
    'en: a name' => ['en', 'Send the photos of the roof to.', 'Send the photos of the roof to Will.'],
    'en: well' => ['en', 'They did the roof of the office.', 'They did the roof of the office well.'],
    'en: who pays whom' => ['en', 'Ahmed paid for the roof of the office.', 'Ahmed is paid for the roof of the office.'],
    'en: who pays whom, of many' => ['en', 'The men paid for the roof of the office.', 'The men are paid for the roof of the office.'],
    'en: who pays whom, of me' => ['en', 'I paid for the roof of the office.', 'I am paid for the roof of the office.'],
    'en: we' => ['en', 'Pay for the roof of the office.', 'We pay for the roof of the office.'],
    'en: I' => ['en', 'Pay for the roof of the office.', 'I pay for the roof of the office.'],
    'en: it' => ['en', 'They send to the office before the meeting.', 'They send it to the office before the meeting.'],
    'en: that' => ['en', 'Pay for the roof of office.', 'Pay for the roof of that office.'],
    'en: so' => ['en', 'Do the roof, they pay the office.', 'Do the roof so they pay the office.'],
    'en: two people or one' => ['en', 'Send the photos of the roof to Sara Ali.', 'Send the photos of the roof to Sara and Ali.'],
    'en: one of many' => ['en', 'They ask for the price of old roof.', 'They ask for the price of an old roof.'],
    'en: another person' => ['en', 'Send the photos of the roof to Ahmed.', 'Send the photos of the roof to Um Ahmed.'],
    'en: another person, written another way' => ['en', 'Send the photos of the roof to Ahmed.', 'Send the photos of the roof to Umm Ahmed.'],
    'en: no' => ['en', 'Pay for the roof of the office.', 'Uh uh, pay for the roof of the office.'],
    'en: a place' => ['en', 'Send the photos of the roof to the office.', 'Send the photos of the ER roof to the office.'],
    'en: a measure' => ['en', 'Leave a gap in the roof of the office.', 'Leave a mm gap in the roof of the office.'],
    'en: a measure of a battery' => ['en', 'Bring the battery to the roof of the office.', 'Bring the Ah battery to the roof of the office.'],
    'en: a zero' => ['en', 'The code of the office door on the roof.', 'The code of the office door on the roof oh.'],
]);

// Lists of words that count as the same let each of these through once, so there is no list any more.
it('has no two words that count as the same: it keeps the doubt, the words of the line and what was heard', function (string $language, string $line, string $heard) {
    foreach ([[$line, $heard], [$heard, $line]] as [$one, $other]) {
        $w = laterAnswers($language, [[$one, $other]]);
        $kept = $w['transcript']->segments[0];

        expect(laterInDoubt($w))->toBe([0])->and($kept['text'])->toBe($one)->and($kept['check']['text'] ?? $kept['second_reading']['text'] ?? null)->toBe($other);
    }
})->with([
    'en: done, good' => ['en', 'The roof of the office is done.', 'The roof of the office is good.'],
    'en: agreed, great' => ['en', 'The new price for the roof is agreed.', 'The new price for the roof is great.'],
    'en: maybe, inshallah' => ['en', 'We will do the roof tomorrow maybe.', 'We will do the roof tomorrow inshallah.'],
    'en: he has paid, he is paid' => ['en', "He's paid for the roof of the office.", 'He is paid for the roof of the office.'],
    'en: not able, notable' => ['en', 'The work on the roof is not able.', 'The work on the roof is notable.'],
    'en: now here, nowhere' => ['en', 'The photos of the roof are now here.', 'The photos of the roof are nowhere.'],
    'ar: a name, good' => ['ar', 'أرسل الفاتورة إلى زين', 'أرسل الفاتورة إلى طيب'],
    'ur: now and then, ever' => ['ur', 'وہ کبھی کبھی چھت کا کام کرتے ہیں', 'وہ کبھی چھت کا کام کرتے ہیں'],
    'ur: done, good' => ['ur', 'چھت کا کام done ہے', 'چھت کا کام theek ہے'],
]);

it('keeps the doubt when only a sign, a dash before a number or a vowel mark tells the two apart', function (string $language, string $line, string $heard) {
    foreach ([[$line, $heard], [$heard, $line]] as [$one, $other]) {
        $w = laterAnswers($language, [[$one, $other]]);
        $kept = $w['transcript']->segments[0];

        expect(laterInDoubt($w))->toBe([0])->and($kept['text'])->toBe($one)->and($kept['check']['text'] ?? $kept['second_reading']['text'] ?? null)->toBe($other);
    }
})->with([
    'en: two currencies' => ['en', 'So we pay ₨9,000 for the roof tomorrow', 'So we pay ﷼9,000 for the roof tomorrow'],
    'en: a currency, none' => ['en', 'So we pay ¥9,000 for the roof tomorrow', 'So we pay 9,000 for the roof tomorrow'],
    'ur: two currencies' => ['ur', 'ہم چھت کے لیے 9000₨ دیں گے', 'ہم چھت کے لیے 9000﷼ دیں گے'],
    'ar: two currencies' => ['ar', 'سندفع 9000﷼ غدا', 'سندفع ₪9000 غدا'],
    'more than nine' => ['en', 'So we need 9+ people for the roof', 'So we need 9 people for the roof'],
    'about nine' => ['en', 'So we need ~9 people for the roof', 'So we need 9 people for the roof'],
    'of a thousand' => ['en', 'So we pay 9‰ for the roof', 'So we pay 9 for the roof'],
    'a number sign' => ['en', 'So we take #9 for the roof', 'So we take 9 for the roof'],
    'an at sign' => ['en', 'So we take @9 for the roof', 'So we take 9 for the roof'],
    'an "and" sign' => ['en', 'So we take &9 for the roof', 'So we take 9 for the roof'],
    'a star' => ['en', 'So we take 9* for the roof', 'So we take 9 for the roof'],
    'a slash' => ['en', 'So we take 9/ for the roof', 'So we take 9 for the roof'],
    'a slash the other way' => ['en', 'So we take 9\\ for the roof', 'So we take 9 for the roof'],
    'a sign of no kind that is named' => ['en', 'So we take §9 for the roof', 'So we take 9 for the roof'],
    'a hyphen' => ['en', 'So it is -9 on the roof', 'So it is 9 on the roof'],
    'a hyphen that does not break' => ['en', 'So it is ‑9 on the roof', 'So it is 9 on the roof'],
    'a dash' => ['en', 'So it is –9 on the roof', 'So it is 9 on the roof'],
    'a long dash' => ['en', 'So it is —9 on the roof', 'So it is 9 on the roof'],
    'a minus' => ['en', 'So it is −9 on the roof', 'So it is 9 on the roof'],
    'a dash before a currency' => ['en', 'So it is -$9,000 for the roof', 'So it is $9,000 for the roof'],
    'a dash before a number in words' => ['en', 'So it is –nine on the roof', 'So it is nine on the roof'],
    'ur: a dash' => ['ur', 'چھت پر –۹ ہے', 'چھت پر ۹ ہے'],
    'ar: a dash' => ['ar', 'السعر –٩ اليوم', 'السعر ٩ اليوم'],
    'ar: it will be paid, he will pay' => ['ar', 'سيُدفع السعر غدا', 'سيَدفع السعر غدا'],
    'ar: I paid, you paid' => ['ar', 'دفعتُ السعر اليوم', 'دفعتَ السعر اليوم'],
    'ar: a seventh, seven' => ['ar', 'سندفع سُبع السعر', 'سندفع سَبع السعر'],
    'ur: that one, this one' => ['ur', 'اُس نے چھت کا کام کیا', 'اِس نے چھت کا کام کیا'],
]);

it('lets no price pass whose currency the second engine heard as another one', function () {
    $quote = 'we pay ₨9,000 for the roof tomorrow';
    expect(laterGate(laterAnswers('en', [['So '.$quote, 'So '.$quote]]), $quote, 'price'))->toBe([1, []])
        ->and(laterGate(laterAnswers('en', [['So '.$quote, 'So we pay ﷼9,000 for the roof tomorrow']]), $quote, 'price'))->toBe([0, ['unclear' => 1]]);
});

it('never takes a word in other letters for the same word: it may be another name', function (string $line, string $heard) {
    $w = laterAnswers('ur', [[$line, $heard]]);
    $kept = $w['transcript']->segments[0];

    expect(laterInDoubt($w))->toBe([0])->and($kept['text'])->toBe($line)->and($kept['check']['text'] ?? $kept['second_reading']['text'] ?? null)->toBe($heard);
})->with([
    'Hasan, Hussain' => ['یہ بل حسن کو چھت کے کام سے پہلے دینا ہے', 'یہ بل Hussain کو چھت کے کام سے پہلے دینا ہے'],
    'Kamal, Kamil' => ['یہ بل کمال کو چھت کے کام سے پہلے دینا ہے', 'یہ بل Kamil کو چھت کے کام سے پہلے دینا ہے'],
    'Salim, Salma' => ['یہ بل سلیم کو چھت کے کام سے پہلے دینا ہے', 'یہ بل Salma کو چھت کے کام سے پہلے دینا ہے'],
]);

it('holds back a quarter that the second engine heard as a third, as any other number, and lets it pass when both heard it', function (string $language, string $line, string $heard, string $quote) {
    $w = laterAnswers($language, [[$line, $heard]]);
    expect($w['transcript']->segments[0]['second_reading'])->toBe(['provider' => 'groq', 'text' => $heard])->and(laterGate($w, $quote, 'payment'))->toBe([0, ['unclear' => 1]]);

    expect(laterGate(laterAnswers($language, [[$line, $line]]), $quote, 'payment'))->toBe([1, []]);
})->with([
    'en' => ['en', 'So pay a quarter of the price when the roof is done.', 'So pay a third of the price when the roof is done.', 'pay a quarter of the price when the roof is done'],
    'ar' => ['ar', 'طيب ندفع ربع السعر بعد العمل في السقف', 'طيب ندفع ثلث السعر بعد العمل في السقف', 'ندفع ربع السعر بعد العمل في السقف'],
]);

// The first word is the one the engine was not sure of, so it stands in front of what is quoted.
it('saves a fact of a line only when the second engine wrote the same words, and shows what it heard as before', function (string $language, string $first, string $quote, string $kind, string $same, string $near, string $other, ?string $shown) {
    expect(laterGate(laterAnswers($language, [[$first.$quote, $first.$same]]), $quote, $kind))->toBe([1, []])
        ->and(laterGate(laterAnswers($language, [[$first.$quote, $first.$near]]), $quote, $kind))->toBe([0, ['unclear' => 1]]);

    $w = laterAnswers($language, [[$first.$quote, $other]]);
    expect(laterGate($w, $quote, $kind))->toBe([0, ['unclear' => 1]])->and($w['transcript']->segments[0]['check']['text'] ?? null)->toBe($shown);
})->with([
    'en: words of nobody' => ['en', 'Well, ', 'I will send the photos to you', 'promise', 'i will send the photos to you.', "I'll send the photos to you.", 'Thank you for watching.', 'Thank you for watching.'],
    'ur: a "not" in Roman letters' => ['ur', 'اچھا ', 'اگر بل ادا ہوا تو ہم چھت کا کام کریں گے', 'condition', 'اگر بل ادا ہوا تو ہم چھت کا کام کریں گے۔', 'اگر بل ادا ہوا تو ہم چھت کا کام کرینگے', 'اچھا اگر بل ادا ہوا تو ہم چھت کا کام nahi کریں گے', null],
    'ar: words of nobody' => ['ar', 'طيب ', 'سأرسل لك الصور', 'promise', 'سأرسل لك الصور.', 'سأرسل لكم الصور.', 'شكرا على المشاهدة', 'شكرا على المشاهدة'],
]);

it('reads a call for facts only when its last line was heard, and then finds all of them', function () {
    $w = laterCall([...array_fill(0, 11, ['Me', 'Well, let us see.']), ['Me', LATER_PRICE]]);
    laterHears(fn (int $n): string => $n === 11 ? LATER_PRICE : 'Well, let us see.');
    laterFirst($w);
    readJobRun();
    expect($this->model->asked)->toBe(0);

    laterRun();
    readJobRun();
    expect(array_column(array_column(readJobDoor($w)->facts(), 'value'), 'value'))->toBe([5000])->and($this->model->asked)->toBe(1);
});

it('knows nothing of a price in the next call that nobody heard a second time, but keeps what the person said yes to', function () {
    $w = laterCall([['Me', LATER_PRICE], ['Client', 'So I must think about it.']]);
    $w['transcript']->update(['meta' => ['double_check' => ['skipped' => 'limit_reached']]]);
    readJobRun();
    $facts = readJobDoor($w)->facts();
    expect($facts)->toHaveCount(1);
    laterUsed(100, 7200);

    $yes = laterCall([['Me', LATER_PRICE], ['Client', 'So I must think about it.']]);
    $yes['transcript']->update(['meta' => ['double_check' => ['skipped' => 'limit_reached']]]);
    readJobRun();
    expect(readJobDoor($yes)->confirm(readJobDoor($yes)->facts()[0]['id']))->toBeTrue();

    laterFirst($w);
    laterFirst($yes);
    readJobRun();
    expect(readJobDoor($w)->facts())->toBe([])->and(readJobDoor($yes)->facts())->toHaveCount(1);
});

it('puts no price on the page of a call that nobody heard a second time', function () {
    app(InterfaceFlags::class)->set(InterfaceFlags::MD_PAGE, true, 0, [], [], 'everyone');
    app()->instance(PageWriter::class, new PretendPageWriter);
    app()->instance(SecondReader::class, new PretendSecondReader);
    $said = [LATER_PRICE, 'Okay, agreed.', 'I will send the photos.', 'Thank you.'];
    laterHears(fn (int $n): string => $said[$n]);
    $page = function () use ($said): array {
        $w = laterCall([['Me', $said[0]], ['Client', $said[1]], ['Me', $said[2]], ['Client', $said[3]]]);
        // Only of the line with the price the engine was not sure.
        $w['transcript']->update(['segments' => array_map(fn (array $line, int $n): array => $n === 0 ? $line : array_diff_key($line, ['words' => true]), $w['transcript']->segments, range(0, 3))]);
        laterFirst($w);
        draftWanted($w);
        draftRun();
        $seen = draftSeen($w);
        expect($seen['state'])->toBe('ready');

        return array_column(array_column($seen['page']['lines'], 'value'), 'money');
    };
    expect($page())->toBe([500000]);

    laterUsed(100, 7200);
    expect($page())->toBe([]);
});

it('changes no line while Madad is shut', function () {
    $w = laterCall(laterLines(12));
    config(['madad.open' => false]);
    $before = DB::table('transcripts')->where('id', $w['transcript']->id)->value('segments');
    laterFirst($w);
    laterRun();
    expect(DB::table('transcripts')->where('id', $w['transcript']->id)->value('segments'))->toBe($before)
        ->and(array_keys($w['transcript']->refresh()->meta))->toBe(['double_check'])->and(laterSaid($w))->toMatchArray(['checked' => 12]);

    laterUsed(100, 7200);
    $w = laterCall(laterLines(12));
    config(['madad.open' => false]);
    $before = DB::table('transcripts')->where('id', $w['transcript']->id)->value('segments');
    expect(laterFirst($w))->toMatchArray(['checked' => 0, 'of' => 12])->and(DB::table('transcripts')->where('id', $w['transcript']->id)->value('segments'))->toBe($before);
});

it('shows the mark and what waits to nobody', function () {
    $w = laterCall(laterLines(12));
    laterFirst($w);
    [, $token] = $this->enroll($w['user']);
    $shown = function () use ($w, $token): string {
        $files = array_map(fn (string $format): string => app(TranscriptExporter::class)->export($w['transcript']->refresh(), $format)['body'] ?? '', ['txt', 'md', 'srt', 'vtt', 'json', 'html']);

        return json_encode([(new TranscriptResource($w['transcript']))->resolve(request()), $files], JSON_THROW_ON_ERROR).$this->asToken($token)->getJson('/api/transcripts/'.$w['transcript']->id)->assertOk()->getContent();
    };
    $with = $shown();
    expect($w['transcript']->segments[11])->toHaveKey('not_heard_again')->and($w['transcript']->meta)->toHaveKey('double_check_left')
        ->and($with)->not->toContain('not_heard_again')->not->toContain('double_check_left');
    // Nothing that was said stands beside the numbers of the lines that wait.
    expect(json_encode($w['transcript']->meta['double_check_left']))->not->toContain('August');

    app(TranscriptEditor::class)->edit($w['transcript'], [0 => 'I will send them.']); // an older version of the words is kept
    $export = AccountExport::query()->create(['user_id' => $w['user']->id, 'status' => 'making']);
    app(AccountExporter::class)->build($export);
    $path = tempnam(sys_get_temp_dir(), 'zip');
    file_put_contents($path, $this->get((string) $export->fresh()->downloadUrl())->assertOk()->streamedContent());
    $zip = new ZipArchive;
    $zip->open($path);
    $all = implode("\n", array_map(fn (int $i): string => (string) $zip->getFromIndex($i), range(0, $zip->numFiles - 1)));
    $zip->close();
    unlink($path);
    expect($all)->toContain('21 August')->not->toContain('not_heard_again')->not->toContain('double_check_left');
});

it('waits for nothing when a person has corrected all lines that were left', function () {
    $w = laterCall(laterLines(12));
    laterFirst($w);
    app(TranscriptEditor::class)->edit($w['transcript']->refresh(), [10 => 'I will send them on Friday.', 11 => 'I will send them on Monday.']);
    laterUsed(100, 5);
    laterRun();

    expect(laterWaiting())->toBe([])->and(laterSaid($w))->toMatchArray(['checked' => 10])->not->toHaveKey('of')->and($w['transcript']->meta)->not->toHaveKey('double_check_left');
});

/*
| AssemblyAI for the lines that nobody has room for: built, and off until the owner says yes.
*/

/**
 * AssemblyAI is there, in [$region]: it answers after [$asks] questions, and keeps what it got until it is told to delete it. [$instead]
 * may answer in its place: it gets the step (upload, start, ask, delete), the request and its options, and gives null for the usual answer.
 */
function laterAssembly(string $region = 'eu', int $asks = 1, int $broken = 0, ?Closure $instead = null): void
{
    app(CredentialVault::class)->put('assemblyai', 'api_key', 'aai_test_key_1234567890');
    app(SettingsRepository::class)->set('assemblyai.region', $region);
    laterUsed(100, 7200);
    test()->kept = new ArrayObject;
    test()->asked = new ArrayObject;
    test()->resetHttpFakes();
    Http::fake(['api.eu.assemblyai.com/*' => function (HttpRequest $request, array $options) use ($asks, $broken, $instead) {
        $id = basename($request->url());
        $answer = $instead === null ? null : $instead(match (true) {
            $id === 'upload' => 'upload', $request->method() === 'POST' => 'start', $request->method() === 'DELETE' => 'delete', default => 'ask',
        }, $request, $options);
        if ($answer !== null) {
            return $answer;
        }
        if ($id === 'upload') {
            preg_match('/line-(\d+)-/', $request->body(), $m);
            test()->ears->append(['assemblyai', (int) $m[1]]);

            return Http::response(['upload_url' => 'https://cdn.assemblyai.com/upload/'.$m[1]], 200);
        }
        if ($request->method() === 'POST') {
            test()->kept['job'.basename($request['audio_url'])] = true;

            return Http::response(['id' => 'job'.basename($request['audio_url']), 'status' => 'queued'], 200);
        }
        if ($request->method() === 'DELETE') {
            unset(test()->kept[$id]);

            return Http::response([], 200);
        }
        test()->asked[$id] = (test()->asked[$id] ?? 0) + 1;
        if (! isset(test()->kept[$id])) {
            return Http::response(['id' => $id, 'status' => 'completed', 'text' => 'Deleted by user.', 'words' => null, 'audio_channels' => 1], 200);
        }

        if (test()->asked[$id] <= $broken) {
            return Http::response('Service Unavailable', 503);
        }

        return test()->asked[$id] < $asks ? Http::response(['id' => $id, 'status' => 'processing'], 200)
            : Http::response(['id' => $id, 'status' => 'completed', 'text' => LATER_DAY[1], 'words' => [['text' => 'Well,', 'start' => 0, 'end' => 300, 'confidence' => 0.9]], 'audio_channels' => 1], 200);
    }, '*' => Http::response(['error' => 'nobody asks this one'], 500)]);
}

it('asks AssemblyAI for nothing while its setting is off, outside of Europe, or for words that Soniox did not write', function (bool $on, string $region, string $writer) {
    laterAssembly($region);
    config(['echoledger.double_check.assemblyai' => $on]);
    $w = laterCall(laterLines(3), $writer);
    app(CredentialVault::class)->forget('soniox', 'api_key');

    expect(laterFirst($w))->toMatchArray(['checked' => 0, 'of' => 3])->and(laterSent())->toBe([])->and(laterInDoubt($w))->toBe([0, 1, 2]);
    Http::assertNothingSent();
})->with(['off' => [false, 'eu', 'soniox'], 'in the United States' => [true, 'us', 'soniox'], 'its own words' => [true, 'eu', 'assemblyai'], 'the words of another' => [true, 'eu', 'azure_mai']]);

it('is off by itself', function () {
    expect(config('echoledger.double_check.assemblyai'))->toBeFalse();
});

it('sends the lines that nobody has room for to AssemblyAI, asks for the answers in a later job, and leaves no copy there', function () {
    laterAssembly(asks: 2);
    config(['echoledger.double_check.assemblyai' => true]);
    $w = laterCall(laterLines(12));
    laterFirst($w);
    // Nobody waited: no answer was asked for yet, and every copy is on the list of deletions.
    expect(laterSent())->toBe(array_map(fn (int $n): array => ['assemblyai', $n], range(0, 11)))->and(test()->asked)->toHaveCount(0)
        ->and(laterWaiting())->toHaveCount(1)->and(laterWaiting()[0]->delay->getTimestamp() - now()->getTimestamp())->toBe(30)
        ->and(ProviderDeletion::query()->where('provider', 'assemblyai')->count())->toBe(12)->and(laterInDoubt($w))->toBe(range(0, 11));

    expect(laterRun())->toBe(2)->and(laterSent())->toHaveCount(12)->and(laterSaid($w))->toMatchArray(['provider' => 'assemblyai', 'checked' => 12, 'failed' => 0])->not->toHaveKey('of')
        ->and(laterHeard($w))->toBe(range(0, 11))->and(laterUnheard($w))->toBe([])->and(laterBilled($w))->toBe(12 * 4600 - 300);

    $this->travel(5)->minutes();
    $this->artisan('stt:reconcile')->assertSuccessful();
    expect(test()->kept)->toHaveCount(0)->and(ProviderDeletion::query()->count())->toBe(0);
});

it('leaves no copy at AssemblyAI of a call that was deleted before the answers came', function () {
    laterAssembly();
    config(['echoledger.double_check.assemblyai' => true]);
    $w = laterCall(laterLines(3));
    laterFirst($w);
    expect(test()->kept)->toHaveCount(3);
    $w['session']->forceDelete();
    laterRun();
    $this->travel(5)->minutes();
    $this->artisan('stt:reconcile')->assertSuccessful();

    expect(test()->kept)->toHaveCount(0)->and(test()->asked)->toHaveCount(0);
});

it('asks AssemblyAI once more for an answer that it could not give at this moment', function () {
    laterAssembly(broken: 1);
    config(['echoledger.double_check.assemblyai' => true]);
    $w = laterCall(laterLines(2));
    laterFirst($w);
    laterRun();

    expect(laterSaid($w))->toMatchArray(['checked' => 2, 'failed' => 0])->and(laterSent())->toHaveCount(2)->and(laterUnheard($w))->toBe([]);
});

it('takes nothing for an answer once the copy at AssemblyAI may be deleted', function () {
    laterAssembly();
    config(['echoledger.double_check.assemblyai' => true]);
    $w = laterCall(laterLines(2));
    laterFirst($w);
    $this->travel(6)->minutes(); // the worker is late, and the copies went first
    $this->artisan('stt:reconcile')->assertSuccessful();
    expect(test()->kept)->toHaveCount(0);
    laterRun();

    expect(test()->asked)->toHaveCount(0)->and(laterSaid($w))->toMatchArray(['checked' => 0, 'of' => 2, 'failed' => 2])->and(laterHeard($w))->toBe([])->and(laterInDoubt($w))->toBe([0, 1])->and(laterWaiting())->toBe([]);
});

it('gives up on AssemblyAI in time, and those lines stay in doubt', function () {
    laterAssembly(asks: 1000);
    config(['echoledger.double_check.assemblyai' => true]);
    $w = laterCall(laterLines(2));
    laterFirst($w);
    laterRun();

    expect(laterSaid($w))->toMatchArray(['checked' => 0, 'of' => 2])->and(laterInDoubt($w))->toBe([0, 1])->and(laterWaiting())->toBe([])->and(now()->diffInMinutes('2027-08-03 10:00:00', true))->toBeLessThanOrEqual(15);
});

/*
| What goes wrong, and what stands in the log about it.
*/

/** What a company can write when it refuses a clip: the words, and where the sound of the customer lies. */
const LATER_SPILL = 'Cannot read https://cdn.assemblyai.com/upload/0a1b2c3d for "'.LATER_DAY[0].'"';

/** Every line that is written into the log from here on, with all that stands beside it. */
function laterLog(): ArrayObject
{
    $log = new ArrayObject;
    Event::listen(MessageLogged::class, function (MessageLogged $event) use ($log): void {
        $error = $event->context['exception'] ?? null;
        $log->append([$event->message, $event->context, $error instanceof Throwable ? $error->getMessage() : '']);
    });

    return $log;
}

it('writes only a short reason into the log when an engine cannot hear a line, and nothing of what it answered', function (string $writer, Closure $refuse, string $engine, string $reason) {
    $refuse();
    config(['echoledger.double_check.assemblyai' => true]);
    $w = laterCall(laterLines(1), $writer);
    $log = laterLog();
    laterFirst($w);
    laterRun();

    expect(laterSaid($w))->toMatchArray(['checked' => 0, 'of' => 1, 'failed' => 1])->and(laterInDoubt($w))->toBe([0])
        ->and(json_encode($log, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR))->not->toContain('photos')->not->toContain('cdn.assemblyai.com')->not->toContain('0a1b2c3d')
        ->and($log->getArrayCopy())->toContain(['Double-check clip failed', ['transcript' => $w['transcript']->id, 'provider' => $engine, 'error' => $reason], '']);
})->with([
    'Groq refuses it' => ['soniox', fn () => laterHears(fn (): array => [['error' => ['message' => LATER_SPILL]], 400]), 'groq', 'HTTP 400'],
    'ElevenLabs refuses it' => ['soniox', function () {
        elevenLabsHearsCustomers(lists: false);
        app(CredentialVault::class)->put('elevenlabs', 'api_key', 'xi_test_key_1234567890');
        laterUsed(100, 7200);
        test()->resetHttpFakes();
        Http::fake(['api.elevenlabs.io/*' => Http::response(['detail' => ['message' => LATER_SPILL]], 422)]);
    }, 'elevenlabs', 'HTTP 422'],
    'Soniox says that its job failed' => ['groq', function () {
        test()->resetHttpFakes();
        Http::fake(['*soniox.com/*' => fn (HttpRequest $request) => Http::response(['id' => 'x1', 'status' => 'error', 'error_message' => LATER_SPILL], $request->method() === 'DELETE' ? 204 : 200)]);
    }, 'soniox', 'ProviderJobFailed'],
    'AssemblyAI does not take the sound' => ['soniox', fn () => laterAssembly(instead: fn (string $step) => $step === 'upload' ? Http::response(['error' => LATER_SPILL], 400) : null), 'assemblyai', 'HTTP 400'],
    'AssemblyAI refuses to begin' => ['soniox', fn () => laterAssembly(instead: fn (string $step) => $step === 'start' ? Http::response(['error' => LATER_SPILL], 400) : null), 'assemblyai', 'HTTP 400'],
    'AssemblyAI says that its job failed' => ['soniox', fn () => laterAssembly(instead: fn (string $step) => $step === 'ask' ? Http::response(['id' => 'job0', 'status' => 'error', 'error' => LATER_SPILL], 200) : null), 'assemblyai', 'ProviderJobFailed'],
    'AssemblyAI does not know the job' => ['soniox', fn () => laterAssembly(instead: fn (string $step) => $step === 'ask' ? Http::response(['error' => LATER_SPILL], 404) : null), 'assemblyai', 'HTTP 404'],
]);

/*
| A copy at AssemblyAI is never forgotten, whatever becomes of its answer to our start.
*/

/** AssemblyAI takes every start, and what comes back is not its answer but [$lost]. */
function laterTakes(Closure $lost): Closure
{
    return function (string $step, HttpRequest $request) use ($lost) {
        if ($step !== 'start') {
            return null;
        }
        test()->kept['job'.basename($request['audio_url'])] = true;

        return $lost($request);
    };
}

/** @return list<string> what stands on the list of deletions for AssemblyAI, the oldest first */
function laterListed(): array
{
    return ProviderDeletion::query()->where('provider', 'assemblyai')->orderBy('id')->pluck('provider_job_id')->all();
}

/** The server's five minutes, so many times: whatever is due is deleted, as stt:reconcile does it. */
function laterReconcile(int $times): void
{
    foreach (range(1, $times) as $_) {
        test()->travel(5)->minutes();
        test()->artisan('stt:reconcile')->assertSuccessful();
    }
}

/** What our start can get though AssemblyAI has taken it. */
dataset('starts without an answer', [
    'no answer in time' => [fn () => throw new ConnectionException('cURL error 28: Operation timed out after 60001 milliseconds with 0 bytes received')],
    'the line broke' => [fn () => throw new ConnectionException('cURL error 56: Recv failure: Connection reset by peer')],
    'its door gave up' => [fn () => Http::response('Bad Gateway', 502)],
    'its server failed' => [fn () => Http::response(['error' => 'Server error'], 500)],
    'no number in the answer' => [fn () => Http::response(['status' => 'queued'], 200)],
    'an answer that nobody can read' => [fn () => Http::response('<html>', 200)],
    'another address' => [fn () => Http::response('', 302, ['Location' => 'https://api.assemblyai.com/v2/transcript'])],
]);

it('has a line on the list for every copy AssemblyAI may have, also when its answer to our start never came, and tells the admin', function (Closure $lost) {
    laterAssembly(instead: laterTakes($lost));
    config(['echoledger.double_check.assemblyai' => true]);
    $w = laterCall(laterLines(3));
    laterFirst($w);
    laterRun();
    expect(test()->kept)->toHaveCount(2)->and(laterSaid($w))->toMatchArray(['checked' => 0, 'of' => 3, 'failed' => 2])->and(laterInDoubt($w))->toBe([0, 1, 2]);

    $this->travel(55)->minutes();
    laterReconcile(1);
    expect(laterListed())->toHaveCount(2)->and(array_unique(laterListed()))->toHaveCount(2);

    // Nobody can delete it before its job has a name: asked for our own mark, AssemblyAI would say "not found", and that counts as deleted.
    laterReconcile(4);
    expect(test()->kept)->toHaveCount(2)->and(laterListed())->toHaveCount(2)
        ->and(array_map(fn (array $at): array => [$at['company'], $at['copies']], app(ProviderCopyEraser::class)->stuck()))->toBe([['AssemblyAI', 2]]);
    Http::assertNotSent(fn (HttpRequest $request): bool => $request->method() === 'DELETE' || str_contains(urldecode($request->url()), 'marked'));

    // After 30 days AssemblyAI has deleted it by itself, and nothing is left to tell.
    $this->travel(35)->days();
    laterReconcile(1);
    expect(laterListed())->toBe([]);
})->with('starts without an answer');

it('puts a line on the list before AssemblyAI is asked to begin, so that nothing is forgotten when the worker is gone right then', function () {
    $outside = DB::transactionLevel();
    $seen = [];
    laterAssembly(instead: function (string $step) use (&$seen, $outside) {
        $step === 'start' ? $seen[] = [count(laterListed()), DB::transactionLevel() - $outside] : null;

        return null;
    });
    config(['echoledger.double_check.assemblyai' => true]);
    laterFirst(laterCall(laterLines(3)));

    // One for each clip that is there, and one for this one, for everybody to see.
    expect($seen)->toBe([[1, 0], [2, 0], [3, 0]])->and(laterListed())->toBe(['eu_job0', 'eu_job1', 'eu_job2']);
});

it('puts nothing on the list that AssemblyAI cannot have, and counts no cost for it', function (string $at, Closure $answer) {
    laterAssembly(instead: fn (string $step) => $step === $at ? $answer() : null);
    config(['echoledger.double_check.assemblyai' => true]);
    $w = laterCall(laterLines(3));
    laterFirst($w);
    laterRun();

    expect(laterSaid($w))->toMatchArray(['checked' => 0, 'of' => 3])->and(laterInDoubt($w))->toBe([0, 1, 2])->and(laterListed())->toBe([])->and(laterCosts($w))->toBe([]);
})->with([
    'it refuses the sound' => ['upload', fn () => Http::response(['error' => 'no'], 400)],
    'the sound got lost on its way' => ['upload', fn () => throw new ConnectionException('cURL error 28: Operation timed out after 60001 milliseconds with 0 bytes received')],
    'it refuses to begin' => ['start', fn () => Http::response(['error' => 'no'], 400)],
    'our key is wrong' => ['start', fn () => Http::response(['error' => 'Invalid API key'], 401)],
    'it has no room' => ['start', fn () => Http::response(['error' => 'Too many requests'], 429)],
    'nobody was there' => ['start', fn () => throw new ConnectionException('cURL error 7: Failed to connect to api.eu.assemblyai.com port 443 after 3 ms: Couldn\'t connect to server')],
    'there was no address' => ['start', fn () => throw new ConnectionException('cURL error 6: Could not resolve host: api.eu.assemblyai.com')],
    'no connection in time' => ['start', fn () => throw new ConnectionException('cURL error 28: Connection timed out after 15001 milliseconds')],
]);

/** AssemblyAI calls the address that came with a start, with the header it was given for it. */
function laterCallsBack(array $start, string $status = 'completed'): void
{
    $address = parse_url($start['webhook_url']);
    test()->postJson($address['path'].'?'.$address['query'], ['transcript_id' => 'job'.basename($start['audio_url']), 'status' => $status], [$start['webhook_auth_header_name'] => $start['webhook_auth_header_value']])
        ->assertOk()->assertExactJson(['received' => true, 'ignored' => 'unknown transcript']);
}

it('finds the copy of a lost answer by the callback of AssemblyAI, and has it deleted five minutes later', function (string $status) {
    config(['app.url' => 'https://ledger.example.com', 'echoledger.double_check.assemblyai' => true]);
    app(CredentialVault::class)->put('assemblyai', 'webhook_secret', 'whsec_later_1234567890');
    $starts = [];
    laterAssembly(instead: laterTakes(function (HttpRequest $request) use (&$starts) {
        $starts[] = $request->data();
        throw new ConnectionException('cURL error 28: Operation timed out after 60001 milliseconds with 0 bytes received');
    }));
    $w = laterCall(laterLines(2));
    laterFirst($w);
    expect($starts)->toHaveCount(2)->and(test()->kept)->toHaveCount(2);

    laterCallsBack($starts[0], $status);
    expect(laterListed())->toHaveCount(2)->toContain('eu_job0');
    laterCallsBack($starts[1], $status);
    laterCallsBack($starts[1], $status); // once more, as a company does that got no answer from us
    expect(laterListed())->toBe(['eu_job0', 'eu_job1'])
        // The address says nothing about whose call it is.
        ->and(json_encode($starts, JSON_THROW_ON_ERROR))->not->toContain($w['transcript']->id)->not->toContain($w['session']->id);

    laterReconcile(1);
    expect(test()->kept)->toHaveCount(0)->and(laterListed())->toBe([])->and(laterCosts($w))->toBe([4300, 4600]);
})->with(['it heard the line' => ['completed'], 'it failed' => ['error']]);

it('keeps one line for each copy when AssemblyAI calls back, before its answer to our start or after it', function (bool $before) {
    config(['app.url' => 'https://ledger.example.com', 'echoledger.double_check.assemblyai' => true]);
    app(CredentialVault::class)->put('assemblyai', 'webhook_secret', 'whsec_later_1234567890');
    $starts = [];
    laterAssembly(instead: function (string $step, HttpRequest $request) use (&$starts, $before) {
        if ($step === 'start') {
            $starts[] = $request->data();
            $before ? laterCallsBack($request->data()) : null;
        }

        return null;
    });
    $w = laterCall(laterLines(3));
    laterFirst($w);
    $this->travel(2)->minutes();
    $before ? null : array_map(laterCallsBack(...), $starts);
    expect(laterListed())->toBe(['eu_job0', 'eu_job1', 'eu_job2']);

    // The copy goes when it was due: a callback puts nothing off.
    $this->travel(3)->minutes();
    $this->artisan('stt:reconcile')->assertSuccessful();
    expect(test()->kept)->toHaveCount(0)->and(laterListed())->toBe([])->and(laterCosts($w))->toBe([4300, 4600, 4600]);
})->with(['before' => [true], 'after' => [false]]);

/*
| What a check costs is written down when it is spent.
*/

it('writes down what each line costs before the next one goes to AssemblyAI, a row for each, and never twice', function () {
    $outside = DB::transactionLevel();
    $seen = [];
    $w = laterCall(laterLines(4));
    laterAssembly(instead: function (string $step) use (&$seen, $outside, $w) {
        $step === 'upload' ? $seen[] = [laterCosts($w), DB::transactionLevel() - $outside] : null;

        return null;
    });
    config(['echoledger.double_check.assemblyai' => true]);
    laterFirst($w);
    // For everybody to see: a worker that dies now loses nothing.
    expect($seen)->toBe([[[], 0], [[4300], 0], [[4300, 4600], 0], [[4300, 4600, 4600], 0]])->and(laterCosts($w))->toBe([4300, 4600, 4600, 4600]);

    laterRun();
    laterReconcile(2);
    expect(laterSaid($w))->toMatchArray(['checked' => 4, 'failed' => 0])->and(laterCosts($w))->toBe([4300, 4600, 4600, 4600]);
});

it('counts a line with its own length when AssemblyAI may have taken it and its answer got lost, and never twice', function (Closure $lost) {
    laterAssembly(instead: laterTakes($lost));
    config(['echoledger.double_check.assemblyai' => true]);
    $w = laterCall(laterLines(3));
    laterFirst($w);
    expect(laterCosts($w))->toBe([4300, 4600]);

    laterRun();
    laterReconcile(2);
    expect(laterCosts($w))->toBe([4300, 4600]);
})->with('starts without an answer');

it('counts a line too that AssemblyAI called back for before its answer to our start got lost', function () {
    config(['app.url' => 'https://ledger.example.com', 'echoledger.double_check.assemblyai' => true]);
    app(CredentialVault::class)->put('assemblyai', 'webhook_secret', 'whsec_later_1234567890');
    laterAssembly(instead: laterTakes(function (HttpRequest $request) {
        laterCallsBack($request->data());
        throw new ConnectionException('cURL error 28: Operation timed out after 60001 milliseconds with 0 bytes received');
    }));
    $w = laterCall(laterLines(2));
    laterFirst($w);
    laterReconcile(1);
    expect(laterCosts($w))->toBe([4300, 4600])->and(test()->kept)->toHaveCount(0)->and(laterListed())->toBe([]);
});

it('counts a line once that AssemblyAI had no room for at first', function () {
    $refused = 0;
    laterAssembly(instead: function (string $step, HttpRequest $request) use (&$refused) {
        return $step === 'start' && basename($request['audio_url']) === '1' && $refused++ === 0 ? Http::response(['error' => 'Too many requests'], 429, ['Retry-After' => '30']) : null;
    });
    config(['echoledger.double_check.assemblyai' => true]);
    $w = laterCall(laterLines(3));
    laterFirst($w);
    expect(laterCosts($w))->toBe([4300]);

    laterRun();
    expect(laterSaid($w))->toMatchArray(['checked' => 3, 'failed' => 0])->and(laterCosts($w))->toBe([4300, 4600, 4600]);
});

it('writes down what the lines cost before the next one goes to the other engines too, one row for each of them', function () {
    elevenLabsHearsCustomers(lists: false);
    app(CredentialVault::class)->put('elevenlabs', 'api_key', 'xi_test_key_1234567890');
    $w = laterCall(laterLines(4));
    laterUsed(98, 7200);
    $seen = [];
    laterHears(function () use (&$seen, $w): string {
        $seen[] = laterCosts($w);

        return LATER_DAY[1];
    });
    laterFirst($w);

    // Groq counts ten seconds for each of its two lines, ElevenLabs the length of the two others.
    expect($seen)->toBe([[], [10_000], [20_000], [20_000, 4600]])->and(laterCosts($w))->toBe([20_000, 9200])
        ->and(UsageLedgerEntry::query()->where('report_id', 'like', 'check/%')->orderBy('id')->pluck('provider')->all())->toBe(['groq', 'elevenlabs']);
});

/** The row of the money cannot be written at its [$times] writes, counted from here on; the mistake holds words of the call. */
function laterNoMoney(int ...$times): void
{
    $write = 0;
    UsageLedgerEntry::saving(function () use (&$write, $times): void {
        if (in_array(++$write, $times, true)) {
            throw new RuntimeException(LATER_SPILL);
        }
    });
}

it('loses no answer when its cost cannot be written down, and the next one makes the sum good', function () {
    laterHears(fn (): string => LATER_DAY[0]);
    $w = laterCall(laterLines(6));
    $full = null;
    UsageLedgerEntry::saved(function (UsageLedgerEntry $row) use (&$full): void {
        $full = $row->billed_ms;
    });
    laterNoMoney(1, 3);
    $log = laterLog();

    expect(laterFirst($w))->toMatchArray(['checked' => 6, 'failed' => 0])->and(laterSent())->toHaveCount(6)->and(laterInDoubt($w))->toBe([])
        ->and($w['transcript']->meta)->not->toHaveKey('double_check_left')->and(laterCosts($w))->toBe([$full])->and($full % 6)->toBe(0)
        ->and(array_column($log->getArrayCopy(), 0))->toBe(array_fill(0, 2, 'The cost of a check was not written down'))
        ->and($log[1][1])->toMatchArray(['transcript' => $w['transcript']->id, 'provider' => 'groq', 'billed_ms' => $full / 2])
        ->and(json_encode($log, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR))->not->toContain('photos')->not->toContain('0a1b2c3d');
});

it('keeps the number of a job at AssemblyAI when its cost cannot be written down, and fetches the answer', function () {
    laterAssembly(asks: 2);
    config(['echoledger.double_check.assemblyai' => true]);
    $w = laterCall(laterLines(3));
    laterNoMoney(2);
    $log = laterLog();
    laterFirst($w);
    expect(laterListed())->toBe(['eu_job0', 'eu_job1', 'eu_job2']);
    laterRun();

    expect(laterSaid($w))->toMatchArray(['checked' => 3, 'failed' => 0])->and(laterSent())->toHaveCount(3)->and(laterUnheard($w))->toBe([])->and(laterCosts($w))->toHaveCount(2)
        ->and(array_column($log->getArrayCopy(), 0))->toBe(['The cost of a check was not written down'])
        ->and($log[0][1])->toMatchArray(['transcript' => $w['transcript']->id, 'provider' => 'assemblyai'])->toHaveKey('billed_ms')
        ->and(json_encode($log, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR))->not->toContain('photos')->not->toContain('0a1b2c3d');
});

it('still says why AssemblyAI gave no answer to our start when its cost cannot be written down either', function () {
    laterAssembly(instead: laterTakes(fn () => Http::response(['error' => LATER_SPILL], 500)));
    config(['echoledger.double_check.assemblyai' => true]);
    $w = laterCall(laterLines(1));
    laterNoMoney(1);
    $log = laterLog();
    laterFirst($w);
    laterRun();

    expect(laterSaid($w))->toMatchArray(['checked' => 0, 'failed' => 1])->and(laterInDoubt($w))->toBe([0])
        ->and($log->getArrayCopy())->toContain(['Double-check clip failed', ['transcript' => $w['transcript']->id, 'provider' => 'assemblyai', 'error' => 'HTTP 500'], '']);
});

it('tells that the minutes of the month are used up when the lines of a check reach the limit', function () {
    app(SettingsRepository::class)->set('budget.monthly_minutes', 1);
    $w = laterCall(laterLines(8)); // ten seconds each with Groq: the sixth reaches it
    laterFirst($w);

    expect(laterBilled($w))->toBe(80_000)
        ->and($w['session']->user->notifications()->get()->map(ActivityFeed::kindOf(...))->all())->toContain('budget_reached');
});

/*
| A company that is slow holds nobody: the worker of these jobs also makes everybody's transcripts.
*/

/**
 * AssemblyAI needs so many seconds for a step ([$seconds]: upload, start, ask) as long as [$when] says so of a request. One that does not
 * wait that long ends as curl ends it, and a start is taken all the same.
 */
function laterSlow(array $seconds, ?Closure $when = null): Closure
{
    return function (string $step, HttpRequest $request, array $options) use ($seconds, $when) {
        if (! isset($seconds[$step]) || ($when !== null && ! $when($request))) {
            return null;
        }
        $ms = (int) round(1000 * min($seconds[$step], $options['timeout']));
        test()->travel($ms)->milliseconds();
        if ($seconds[$step] < $options['timeout']) {
            return null;
        }
        $step === 'start' ? test()->kept['job'.basename($request['audio_url'])] = true : null;
        throw new ConnectionException("cURL error 28: Operation timed out after {$ms} milliseconds with 0 bytes received");
    };
}

/** Runs the check of a call to its end. @return list<float> for how many seconds each of its jobs had the worker */
function laterHeld(array $w): array
{
    $held = [];
    $run = function (Closure $job) use (&$held): void {
        $began = now();
        $job();
        $held[] = $began->diffInSeconds(now(), true);
    };
    $run(fn () => laterFirst($w));
    while (count($held) < 100 && ($job = laterWaiting()[0] ?? null) !== null) {
        $job->delay->gt(now()) ? test()->travelTo($job->delay) : null;
        $run(fn () => laterRun(1));
    }

    return $held;
}

it('stops after the second question that gets no answer in time, asks again in the next job, and hears every line in the end', function () {
    $unanswered = [];
    laterAssembly(instead: laterSlow(['ask' => 600], function () use (&$unanswered): bool {
        $isSlow = now()->lt('2027-08-03 10:02:00');
        $isSlow ? $unanswered[] = count(test()->ran) : null;

        return $isSlow;
    }));
    config(['echoledger.double_check.assemblyai' => true]);
    $w = laterCall(laterLines(12));
    $held = laterHeld($w);

    expect(max($held))->toBeLessThanOrEqual(40.0)->and(max(array_count_values($unanswered)))->toBe(2)
        ->and(laterSaid($w))->toMatchArray(['provider' => 'assemblyai', 'checked' => 12, 'failed' => 0])->and(laterUnheard($w))->toBe([])
        ->and(laterSent())->toHaveCount(12)->and(laterBilled($w))->toBe(12 * 4600 - 300);
});

it('asks for the other lines first when two of them never get an answer', function () {
    laterAssembly(instead: laterSlow(['ask' => 600], fn (HttpRequest $request): bool => in_array(basename($request->url()), ['job0', 'job1'], true)));
    config(['echoledger.double_check.assemblyai' => true]);
    $w = laterCall(laterLines(12));
    $held = laterHeld($w);

    expect(max($held))->toBeLessThanOrEqual(40.0)
        ->and(laterSaid($w))->toMatchArray(['checked' => 10, 'of' => 12, 'failed' => 2])->and(laterUnheard($w))->toBe([0, 1]);
});

it('has the worker for 40 seconds at most when AssemblyAI takes a line slowly or never says that it has it, and gives up after two lines', function (array $seconds, int $copies) {
    laterAssembly(instead: laterSlow($seconds));
    config(['echoledger.double_check.assemblyai' => true]);
    $w = laterCall(laterLines(12));
    $held = laterHeld($w);

    expect(max($held))->toBeLessThanOrEqual(40.0)
        ->and(laterSaid($w))->toMatchArray(['checked' => 0, 'of' => 12, 'failed' => 2])->and(laterInDoubt($w))->toBe(range(0, 11))
        ->and(test()->kept)->toHaveCount($copies)->and(laterListed())->toHaveCount($copies)->and(laterCosts($w))->toHaveCount($copies);
})->with([
    'the sound does not get there' => [['upload' => 600], 0],
    'no answer to our start' => [['start' => 600], 2],
    'the sound gets there slowly, and no answer to our start' => [['upload' => 9, 'start' => 600], 2],
]);

it('hears every line of a slow company, each once, and has the worker for 40 seconds at most each time', function (int $seconds) {
    laterAssembly(asks: 2, instead: laterSlow(['upload' => $seconds, 'start' => $seconds, 'ask' => $seconds]));
    config(['echoledger.double_check.assemblyai' => true]);
    $w = laterCall(laterLines(12));
    $held = laterHeld($w);

    expect(max($held))->toBeLessThanOrEqual(40.0)
        ->and(laterSent())->toBe(array_map(fn (int $n): array => ['assemblyai', $n], range(0, 11)))
        ->and(laterSaid($w))->toMatchArray(['checked' => 12, 'failed' => 0])->and(laterUnheard($w))->toBe([])->and(laterCosts($w))->toHaveCount(12)
        ->and(now()->diffInMinutes('2027-08-03 10:00:00', true))->toBeLessThanOrEqual(15);
})->with(['a second for each step' => 1, 'four seconds' => 4, 'seven seconds' => 7]);

it('sends no line in a job in which AssemblyAI was not there, and loses none by it', function (int $taken, Closure $away) {
    $isAway = false;
    $refused = 0;
    laterAssembly(instead: function (string $step) use (&$isAway, &$refused, $taken, $away) {
        if ($isAway) {
            return $away();
        }

        // Some lines are taken, then there is no room for a moment.
        return $step === 'upload' && count(laterSent()) === $taken && $refused++ === 0 ? Http::response(['error' => 'Too many requests'], 429, ['Retry-After' => '30']) : null;
    });
    config(['echoledger.double_check.assemblyai' => true]);
    $w = laterCall(laterLines(8));
    laterFirst($w);
    expect(laterSent())->toHaveCount($taken);
    $isAway = true;
    laterRun(1);
    $isAway = false;
    laterRun();

    expect(laterSaid($w))->toMatchArray(['checked' => 8, 'failed' => 0])->and(laterUnheard($w))->toBe([])->and(laterSent())->toHaveCount(8);
})->with(['one answer is open' => 1, 'four are' => 4])->with([
    'nobody answers' => fn () => throw new ConnectionException('cURL error 7: Failed to connect to api.eu.assemblyai.com port 443 after 3 ms: Couldn\'t connect to server'),
    'it answers with an error of its own' => fn () => Http::response('Service Unavailable', 503),
]);

it('sends the lines that are left once AssemblyAI is back, and loses no more than the two that it did not take', function () {
    $tries = 0;
    laterAssembly(instead: function (string $step) use (&$tries) {
        return $step === 'upload' && in_array(++$tries, [5, 6], true) ? Http::response('Server Error', 500) : null;
    });
    config(['echoledger.double_check.assemblyai' => true]);
    $w = laterCall(laterLines(12));
    laterFirst($w);
    expect(laterSent())->toHaveCount(4)->and($tries)->toBe(6); // the second line that is lost ends the sending in this job
    laterRun();

    expect(laterSaid($w))->toMatchArray(['checked' => 10, 'of' => 12, 'failed' => 2])->and(laterUnheard($w))->toBe([4, 5])->and(laterSent())->toHaveCount(10);
});

it('leaves a whole recording the time it had for each step', function () {
    $limits = [];
    laterAssembly(instead: function (string $step, HttpRequest $request, array $options) use (&$limits) {
        $limits[$step] = [$options['connect_timeout'], $options['timeout']];

        return $step === 'upload' ? Http::response(['upload_url' => 'https://cdn.assemblyai.com/upload/0'], 200) : null;
    });
    $w = laterCall(laterLines(1));
    $driver = app(AssemblyAiDriver::class);
    $driver->within(5, 5); // a copy, for a single line
    $job = $driver->submitFinal(new FinalJobRequest($w['transcript'], $w['session'], $w['session']->recordings()->firstOrFail(), __FILE__, null, null, null, null, [], 'en', null))->jobId;
    $driver->fetchResult((new Transcript)->forceFill(['provider' => 'assemblyai', 'provider_job_id' => $job]));

    expect($limits)->toEqual(['upload' => [15, EngineLimits::sendSeconds((int) filesize(__FILE__))], 'start' => [15, 60], 'ask' => [10, 30]])
        ->and($limits['upload'][1])->toBeGreaterThanOrEqual(60);
});

it('lets no job pause for an answer that came without its words: the next one reads it again', function (int $times, int $heard) {
    Sleep::fake(syncWithCarbon: true);
    $read = 0;
    laterAssembly(instead: function (string $step, HttpRequest $request) use (&$read, $times) {
        return $step === 'ask' && basename($request->url()) === 'job1' && $read++ < $times
            ? Http::response(['id' => 'job1', 'status' => 'completed', 'text' => null, 'words' => null, 'audio_channels' => 1], 200) : null;
    });
    config(['echoledger.double_check.assemblyai' => true]);
    $w = laterCall(laterLines(3));
    laterHeld($w);

    Sleep::assertNeverSlept();
    expect(laterSaid($w))->toMatchArray(['checked' => $heard, 'failed' => 3 - $heard])->and(laterUnheard($w))->toBe($heard === 3 ? [] : [1]);
})->with(['twice' => [2, 3], 'always' => [1000, 2]]);

/*
| What is paid for is fetched, a single line has one speaker, and nobody is named who was not asked.
*/

/** The minutes of the month are used up. */
function laterFull(): void
{
    app(SettingsRepository::class)->set('budget.monthly_minutes', 1);
    UsageLedgerEntry::query()->create(['user_id' => Transcript::query()->firstOrFail()->captureSession->user_id, 'source' => 'device', 'report_id' => 'seed-full', 'use_case' => 'dictation', 'provider' => 'assemblyai',
        'duration_ms' => 120_000, 'channels' => 1, 'billed_ms' => 120_000, 'unit_price_usd' => 0.45, 'cost_usd' => 0.015, 'billable' => true, 'occurred_at' => now()]);
}

it('still fetches the answers that are paid for when the limit of the month is reached, and sends nothing more', function (int $taken, array $said) {
    $refused = 0;
    laterAssembly(asks: 3, instead: function (string $step) use (&$refused, $taken) {
        return $step === 'upload' && count(laterSent()) === $taken && $refused++ === 0 ? Http::response(['error' => 'Too many requests'], 429, ['Retry-After' => '30']) : null;
    });
    config(['echoledger.double_check.assemblyai' => true]);
    $w = laterCall(laterLines(8));
    laterFirst($w);
    laterFull();
    $cost = laterBilled($w);
    laterRun();

    expect(laterSent())->toHaveCount($taken)->and(laterBilled($w))->toBe($cost)->and(laterSaid($w))->toBe([...$said, 'at' => now()->toAtomString()])
        ->and(laterHeard($w))->toBe(range(0, $taken - 1))->and(laterUnheard($w))->toBe(array_slice(range(0, 7), $taken))->and(laterWaiting())->toBe([]);
})->with([
    'all lines were sent' => [8, ['provider' => 'assemblyai', 'checked' => 8, 'disagreements' => 0, 'failed' => 0]],
    'four lines still waited for room' => [4, ['provider' => 'assemblyai', 'checked' => 4, 'of' => 8, 'disagreements' => 0, 'failed' => 0, 'skipped' => 'limit_reached']],
]);

it('goes on with the lines that are left when there are minutes again', function () {
    $refused = 0;
    laterAssembly(asks: 3, instead: function (string $step) use (&$refused) {
        return $step === 'upload' && count(laterSent()) === 4 && $refused++ === 0 ? Http::response(['error' => 'Too many requests'], 429, ['Retry-After' => '30']) : null;
    });
    config(['echoledger.double_check.assemblyai' => true]);
    $w = laterCall(laterLines(8));
    laterFirst($w);
    laterFull();
    laterRun(1);
    app(SettingsRepository::class)->set('budget.monthly_minutes', 1000);
    laterRun();

    expect(laterSaid($w))->toMatchArray(['checked' => 8, 'failed' => 0])->not->toHaveKey('skipped')->and(laterSent())->toHaveCount(8)->and(laterUnheard($w))->toBe([]);
});

it('fetches no answer once the second engine is switched off, also when the limit of the month is reached', function (Closure $off) {
    laterAssembly();
    config(['echoledger.double_check.assemblyai' => true]);
    $w = laterCall(laterLines(3));
    laterFirst($w);
    laterFull();
    $off();
    laterRun();

    expect(test()->asked)->toHaveCount(0)->and(laterSaid($w))->toMatchArray(['checked' => 0, 'of' => 3, 'skipped' => 'turned_off'])->and(laterInDoubt($w))->toBe([0, 1, 2])->and(laterWaiting())->toBe([]);
})->with([
    'the check of recordings' => function () {
        app(SettingsRepository::class)->set('accuracy.double_check', false);
        app(SettingsRepository::class)->set('accuracy.double_check_clients', false);
    },
    'all transcription' => fn () => app(SettingsRepository::class)->set(AiOff::SETTING, [AiOff::TRANSCRIPTION]),
]);

it('names only a company that was asked for a line', function (Closure $begin, string $name, int $failed) {
    $begin();
    config(['echoledger.double_check.assemblyai' => true]);
    $w = laterCall(laterLines(3));
    laterFirst($w);
    laterRun();

    expect(laterSaid($w))->toMatchArray(['provider' => $name, 'checked' => 0, 'of' => 3, 'failed' => $failed])->and(laterInDoubt($w))->toBe([0, 1, 2]);
})->with([
    'AssemblyAI did not take the lines' => [fn () => laterAssembly(instead: fn (string $step) => $step === 'upload' ? Http::response('Server Error', 500) : null), 'assemblyai', 2],
    'AssemblyAI gave no answer in time' => [fn () => laterAssembly(asks: 1000), 'assemblyai', 3],
    'Groq did not hear them' => [fn () => laterHears(fn (): array => [['error' => ['message' => 'gone']], 400]), 'groq', 2],
]);

it('asks AssemblyAI to tell no speakers apart in a single line, also of a recording of several people', function () {
    $starts = [];
    laterAssembly(instead: function (string $step, HttpRequest $request) use (&$starts) {
        $step === 'start' ? $starts[] = $request->data() : null;

        return null;
    });
    config(['echoledger.double_check.assemblyai' => true]);
    $w = laterCall(laterLines(2));
    $w['session']->update(['recording_mode' => CaptureSession::MODE_IN_PERSON]);
    $w['transcript']->update(['meta' => [...$w['transcript']->meta ?? [], 'speakers' => 2]]);
    laterFirst($w);

    expect($starts)->toHaveCount(2)
        ->and(array_map(fn (array $start): array => array_intersect_key($start, array_flip(['speaker_labels', 'speakers_expected', 'speaker_options'])), $starts))->toBe([[], []]);
});
