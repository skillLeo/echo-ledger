<?php

declare(strict_types=1);

use App\Enums\TranscriptKind;
use App\Enums\TranscriptStatus;
use App\Models\CaptureSession;
use App\Models\Transcript;
use App\Models\TranscriptRevision;
use App\Models\UsageLedgerEntry;
use App\Services\CredentialVault;
use App\Services\DoubleCheck;
use App\Services\Madad\Facts\Claim;
use App\Services\Madad\Facts\Gates;
use App\Services\Madad\Facts\Lines;
use App\Services\SettingsRepository;
use App\Services\ShortNoteCheck;
use App\Services\TranscriptEditor;
use App\Services\TranscriptStore;
use App\Stt\Audio\AudioPrep;
use App\Stt\Data\NormalizedTranscript;
use App\Stt\Data\Segment;
use App\Stt\Data\Word;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\Feature\Api\Support\Fixtures;
use Tests\Feature\Api\Support\InteractsWithDeviceApi;

uses(InteractsWithDeviceApi::class);

/*
| "Restore original" gives the first words back, and with them what a second engine heard or could not hear there: no line is surer after
| the button than before it. All companies, prices and days are invented.
*/

const KEEPS_NAME = 'Welcome to eco ledger, my friend.';

const KEEPS_PRICE = 'The website is five thousand riyals.';

const KEEPS_OTHER = 'The website is nine thousand riyals.';

beforeEach(function () {
    config(['madad.open' => true]);
    app(CredentialVault::class)->put('groq', 'api_key', 'gsk_test_key_1234567890');
    app(SettingsRepository::class)->set('accuracy.double_check', true);
    app(SettingsRepository::class)->set('vocabulary.replacements', [['from' => 'eco ledger', 'to' => 'EchoLedger']]);
    $this->prep = new class(app(SettingsRepository::class)) extends AudioPrep
    {
        public ?Closure $during = null;

        public function available(): bool
        {
            return true;
        }

        public function extractChannel(string $input, ?int $channel, string $out): string
        {
            $this->during === null ? null : ($this->during)();
            file_put_contents($out, 'piece-'.($channel ?? 1).'-');

            return $out;
        }

        public function cut(string $wav, float $startS, float $endS, string $out): string
        {
            // Each line begins ten seconds after the one before it.
            file_put_contents($out, 'piece-'.(int) round($startS / 10).'-');

            return $out;
        }

        public function durationSeconds(string $wav): float
        {
            return 30.0;
        }
    };
    app()->instance(AudioPrep::class, $this->prep);
    $this->asked = 0;
    Queue::fake();
    $this->freezeSecond();
    $this->travelTo('2027-08-03 10:00:00');
    [$this->device, $token] = $this->enroll(platform: 'windows');
    $this->asToken($token);
});

/** The second engine writes [$says] for a side of a short recording (1, 2), or for a line of a long one (0, 1, …). */
function keepsHears(Closure|string $says): void
{
    test()->resetHttpFakes();
    Http::fake([
        'api.groq.com/*' => function (HttpRequest $request) use ($says) {
            test()->asked++;
            $text = is_string($says) ? $says : $says(preg_match('/piece-(\d+)-/', $request->body(), $m) === 1 ? (int) $m[1] : -1);

            return $text === null ? Http::response(['error' => ['message' => 'Invalid API Key']], 401) : Http::response(['task' => 'transcribe', 'language' => 'english', 'duration' => 30.0, 'text' => $text,
                'segments' => $text === '' ? [] : [['id' => 0, 'start' => 0.0, 'end' => 30.0, 'text' => $text, 'avg_logprob' => -0.2, 'compression_ratio' => 1.2, 'no_speech_prob' => 0.01]], 'words' => []], 200);
        },
        '*' => Http::response(['error' => 'nobody asks this one'], 500),
    ]);
}

/**
 * A recording as TranscriptStore keeps it when Soniox has written it: [$said] by one person, "?" before a word that the engine was not sure of.
 *
 * @param  list<string>  $said
 */
function keepsCall(array $said, int $minutes = 1): Transcript
{
    $session = CaptureSession::factory()->create(['user_id' => test()->device->user_id, 'device_id' => test()->device->id, 'duration_ms' => $minutes * 60_000]);
    test()->makeReadyRecording($session, Fixtures::audio(4000), ['channels' => 1]);
    $transcript = $session->transcripts()->create(['kind' => TranscriptKind::Final, 'provider' => 'soniox', 'status' => TranscriptStatus::Processing, 'language' => 'en']);
    $lines = array_map(static fn (string $text, int $i): Segment => new Segment(1, 'Me', $i * 10_000, $i * 10_000 + 5000, str_replace('?', '', $text),
        array_map(static fn (string $word): Word => new Word(ltrim($word, '?'), $i * 10_000, $i * 10_000 + 500, $word[0] === '?' ? 0.2 : 0.95), explode(' ', $text))), $said, array_keys($said));

    return app(TranscriptStore::class)->complete($transcript, new NormalizedTranscript('Me: '.str_replace('?', '', implode("\nMe: ", $said)), $lines, 'en'));
}

/** The second engine hears it now, as the queue's worker lets it. */
function keepsCheck(Transcript $transcript): Transcript
{
    $check = app($transcript->captureSession->duration_ms > ShortNoteCheck::MAX_MS ? DoubleCheck::class : ShortNoteCheck::class);
    $check->run($transcript->refresh());
    // An engine without room for all lines hears the rest a little later.
    while (($token = $transcript->refresh()->meta[$check::LEFT]['token'] ?? null) !== null) {
        test()->travel(1)->minutes();
        $check->run($transcript, $token);
    }

    return $transcript;
}

function keepsEdit(Transcript $transcript, int $line, string $text): Transcript
{
    return app(TranscriptEditor::class)->edit($transcript->refresh(), [$line => $text], 'Omar');
}

/** The button, as an app presses it. */
function keepsRestore(Transcript $transcript): Transcript
{
    test()->postJson("/api/transcripts/{$transcript->id}/restore")->assertOk();

    return $transcript->refresh();
}

/** @return list<int> the lines that Madad must not be sure of */
function keepsInDoubt(Transcript $transcript): array
{
    return array_keys(array_filter(Lines::ofCall($transcript->refresh()->segments), fn ($line): bool => ! $line->clear));
}

describe('a short recording', function () {
    it('keeps what the second engine heard when a word rule was there before it', function () {
        keepsHears(KEEPS_NAME.' '.KEEPS_OTHER);
        $call = keepsCall([KEEPS_NAME, KEEPS_PRICE]);
        $heard = keepsCheck($call)->segments[1];
        expect($call->segments[0]['text'])->toBe('Welcome to EchoLedger, my friend.')->and($heard['check']['text'])->toBe(KEEPS_OTHER);

        $restored = keepsRestore($call);
        expect(array_column($restored->segments, 'text'))->toBe([KEEPS_NAME, KEEPS_PRICE])->and($restored->text)->toBe('Me: '.KEEPS_NAME."\nMe: ".KEEPS_PRICE)
            ->and($restored->edited_at)->toBeNull()->and($restored->segments[1])->toEqual($heard)
            ->and($restored->segments[1]['uncertain'])->toBeTrue()->and($restored->segments[1]['words'][3])->toMatchArray(['text' => 'five', 'alt' => 'nine']);
    });

    it('compares the first words of a line with what was heard there', function (string $second, bool $isSame) {
        keepsHears($second);
        $call = keepsCall(['The plan of eco ledger is five thousand riyals.']);
        expect(keepsCheck($call)->segments[0])->toHaveKey('check');

        $line = keepsRestore($call)->segments[0];
        expect($line['text'])->toBe('The plan of eco ledger is five thousand riyals.')->and(isset($line['check']))->toBe(! $isSame)->and(isset($line['uncertain']))->toBe(! $isSame)
            ->and(keepsInDoubt($call))->toBe($isSame ? [] : [0]);
    })->with([
        'the same words' => ['The plan of eco ledger is five thousand riyals.', true],
        'another number' => ['The plan of eco ledger is nine thousand riyals.', false],
        'another name' => ['The plan of echo lecture is five thousand riyals.', false],
    ]);

    it('has a short line in doubt of which nearly nothing was heard twice', function () {
        keepsHears('Echo lecture. '.KEEPS_PRICE);
        $call = keepsCall(['eco ledger.', KEEPS_PRICE]);
        expect(keepsCheck($call)->segments[0]['check']['text'])->toBe('Echo lecture.');

        expect(keepsRestore($call)->segments[0])->toMatchArray(['text' => 'eco ledger.', 'uncertain' => true])->and($call->segments[0]['check']['text'])->toBe('Echo lecture.')
            ->and(keepsInDoubt($call))->toBe([0]);
    });

    it('has a line in doubt whose first words nobody heard twice', function () {
        keepsHears('Welcome to EchoLedger, my friend. '.KEEPS_PRICE);
        $call = keepsCall([KEEPS_NAME, KEEPS_PRICE]);
        expect(keepsCheck($call)->segments[0])->not->toHaveKey('check')->and(keepsInDoubt($call))->toBe([]);

        keepsRestore($call);
        expect(keepsInDoubt($call))->toBe([0])->and($call->segments[1])->not->toHaveKeys(['check', 'uncertain', 'not_heard_again']);
    });

    it('has a line in doubt that a person changed before the second engine answered', function (string $first) {
        keepsHears(KEEPS_NAME.' '.KEEPS_OTHER);
        $call = keepsCall([$first, KEEPS_PRICE]);
        keepsEdit($call, 1, 'The website is eight thousand riyals.');
        $this->travel(5)->seconds();
        keepsCheck($call);

        expect(keepsRestore($call)->segments[1]['text'])->toBe(KEEPS_PRICE)->and(keepsInDoubt($call))->toContain(1);
    })->with(['with a word rule' => KEEPS_NAME, 'without one' => 'Good morning, my friend.']);

    it('keeps the marks of the other lines when a person changed one before the answer', function () {
        keepsHears('Good morning, my friend. '.KEEPS_OTHER);
        $call = keepsCall(['Good morning, my friend.', KEEPS_PRICE]);
        keepsEdit($call, 0, 'Good evening, my friend.');
        $heard = keepsCheck($call)->segments[1];

        expect($heard)->toHaveKey('check')->and(keepsRestore($call)->segments[1])->toEqual($heard);
    });

    it('gives a line its marks back that a person changed after the answer', function (string $first) {
        keepsHears($first.' '.KEEPS_OTHER.' See you soon.');
        $call = keepsCall([$first, KEEPS_PRICE, 'See you soon.']);
        $before = keepsCheck($call)->segments;
        keepsEdit($call, 1, 'The website is eight thousand riyals.');
        keepsEdit($call, 2, 'See you later.');
        expect($call->segments[1])->not->toHaveKeys(['check', 'uncertain']);

        $restored = keepsRestore($call)->segments;
        expect($restored[1])->toEqual($before[1])->and($restored[1])->toHaveKey('check')
            ->and($restored[2])->toEqual($before[2])->and(keepsInDoubt($call))->not->toContain(2);
    })->with(['with a word rule' => KEEPS_NAME, 'without one' => 'Good morning, my friend.']);

    it('gives the marks back again and again', function () {
        keepsHears(KEEPS_NAME.' '.KEEPS_OTHER);
        $call = keepsCall([KEEPS_NAME, KEEPS_PRICE]);
        keepsCheck($call);
        $once = keepsRestore($call)->segments;
        expect(keepsRestore($call)->segments)->toEqual($once);
        keepsEdit($call, 1, 'The website is eight thousand riyals.');
        keepsEdit($call, 1, 'The website is six thousand riyals.');
        keepsEdit($call, 0, 'Welcome.');

        expect(keepsRestore($call)->segments)->toEqual($once)->and($once[1])->toHaveKey('check');
    });

    it('stays in doubt when a person wrote the first words again by hand', function () {
        keepsHears(KEEPS_NAME.' '.KEEPS_OTHER);
        $call = keepsCall([KEEPS_NAME, KEEPS_PRICE]);
        $heard = keepsCheck($call)->segments[1];
        keepsEdit($call, 1, 'The website is eight thousand riyals.');
        keepsEdit($call, 1, KEEPS_PRICE);

        expect(keepsRestore($call)->segments[1])->toEqual($heard);
    });

    it('stays in doubt when the button is pressed while the second engine listens', function () {
        keepsHears('Welcome to EchoLedger, my friend. '.KEEPS_OTHER);
        $call = keepsCall([KEEPS_NAME, KEEPS_PRICE, '?Maybe we meet on Monday.']);
        $this->prep->during = function () use ($call): void {
            $this->prep->during = null;
            keepsRestore($call);
        };
        keepsCheck($call);

        expect(array_column($call->segments, 'text'))->toBe([KEEPS_NAME, KEEPS_PRICE, 'Maybe we meet on Monday.'])
            ->and($call->segments[1]['check']['text'])->toBe(KEEPS_OTHER)->and(keepsInDoubt($call))->toBe([0, 1, 2]);
        // And pressed once more when the answer is there.
        expect(keepsRestore($call)->segments[1]['check']['text'])->toBe(KEEPS_OTHER)->and(keepsInDoubt($call))->toBe([0, 1, 2]);
    });

    it('stays in doubt when the first words come back while the second engine is compared with a correction', function (Closure $back) {
        keepsHears('Good morning, my friend. '.KEEPS_OTHER);
        $call = keepsCall(['Good morning, my friend.', KEEPS_PRICE]);
        keepsEdit($call, 1, KEEPS_OTHER);
        $this->prep->during = function () use ($call, $back): void {
            $this->prep->during = null;
            $back($call);
        };
        keepsCheck($call);
        expect($call->segments[1]['text'])->toBe(KEEPS_PRICE)->and($call->segments[0])->not->toHaveKeys(['check', 'not_heard_again']);

        expect(keepsRestore($call)->segments[1]['text'])->toBe(KEEPS_PRICE)->and(keepsInDoubt($call))->toBe([1]);
    })->with(['by the button' => [fn (Transcript $call) => keepsRestore($call)], 'by hand' => [fn (Transcript $call) => keepsEdit($call, 1, KEEPS_PRICE)]]);

    it('keeps the marks of the other lines while Madad is shut, also when the words change while the second engine listens', function (Closure $change, string $first) {
        config(['madad.open' => false]);
        keepsHears('Welcome to EchoLedger, my friend. '.KEEPS_OTHER);
        $call = keepsCall([KEEPS_NAME, KEEPS_PRICE]);
        $this->prep->during = function () use ($call, $change): void {
            $this->prep->during = null;
            $change($call);
            $call->refresh()->changeMeta(fn (array $meta): array => [...$meta, 'views' => ['fingerprint' => 'made meanwhile']]);
        };
        keepsCheck($call);

        expect($call->segments[0]['text'])->toBe($first)->and($call->segments[1]['check']['text'] ?? null)->toBe(KEEPS_OTHER)->and($call->segments[1]['uncertain'])->toBeTrue()
            // What was made of the words without their marks is made again.
            ->and($call->meta['views'])->toBe(ShortNoteCheck::OLD_VIEWS)->and((string) json_encode($call->segments))->not->toContain('not_heard_again');
    })->with([
        'the button' => [fn (Transcript $call) => keepsRestore($call), KEEPS_NAME],
        'an edit' => [fn (Transcript $call) => keepsEdit($call, 0, 'Good evening.'), 'Good evening.'],
    ]);

    it('stays in doubt when the second engine never answered, or heard something else altogether', function (?string $answer) {
        keepsHears(fn (): ?string => $answer);
        $call = keepsCall([KEEPS_NAME, str_replace('five', '?five', KEEPS_PRICE)]);
        keepsCheck($call);
        expect(keepsInDoubt($call))->toContain(1);

        keepsRestore($call);
        expect(keepsInDoubt($call))->toContain(1)->and($call->segments[1]['text'])->toBe(KEEPS_PRICE);
    })->with(['refused' => [null], 'nothing' => [''], 'something else' => ['Thank you for watching this wonderful video about gardens, trees and birds.']]);
});

describe('a long recording', function () {
    beforeEach(function () {
        $this->said = [KEEPS_NAME, str_replace('five', '?five', KEEPS_PRICE), '?Well, I will send all the new photos to you by 21 August.', '?So we meet again on Monday.', 'Bye.'];
        keepsHears(fn (int $line): string => [1 => 'Our cat was asleep under that old table.', 2 => 'Well, I will send all the new photos to you by 25 August.', 3 => 'So we meet again on Monday.'][$line] ?? '');
    });

    it('keeps what the second engine heard when a word rule was there before it', function () {
        $call = keepsCall($this->said, 10);
        $heard = keepsCheck($call)->segments;
        expect($heard[1])->toHaveKey('check')->and($heard[2])->toHaveKey('second_reading');

        $restored = keepsRestore($call)->segments;
        expect($restored[0]['text'])->toBe(KEEPS_NAME)->and(array_slice($restored, 1))->toEqual(array_slice($heard, 1))
            // Nobody was to hear the first line again, neither before the button nor after it.
            ->and($restored[0])->not->toHaveKeys(['check', 'uncertain', 'not_heard_again']);
    });

    it('gives a line its marks back that a person changed after the answer', function () {
        $call = keepsCall($this->said, 10);
        $heard = keepsCheck($call)->segments;
        foreach ([1, 2, 3, 4] as $line) {
            keepsEdit($call, $line, 'Something else.');
        }

        expect(array_slice(keepsRestore($call)->segments, 1))->toEqual(array_slice($heard, 1));
    });

    it('has a line in doubt that a person changed before the answer', function () {
        $call = keepsCall($this->said, 10);
        keepsEdit($call, 1, 'The website is eight thousand riyals.');
        keepsEdit($call, 4, 'Bye bye.');
        $this->travel(5)->seconds();
        keepsCheck($call);

        keepsRestore($call);
        // The third line too: another day was heard there.
        expect(keepsInDoubt($call))->toBe([1, 2])->and($call->segments[2])->toHaveKey('second_reading');
    });

    it('compares the first words of a line with what was heard there', function (string $second, ?string $key) {
        keepsHears($second);
        $call = keepsCall(['?eco ledger costs five thousand riyals.'], 10);
        // The rule takes the words of the line away, and with them the doubt of the first engine: only a mark of the whole line is heard again.
        $call->update(['segments' => [[...$call->segments[0], 'uncertain' => true]]]);
        keepsCheck($call);

        $line = keepsRestore($call)->segments[0];
        expect($line['text'])->toBe('eco ledger costs five thousand riyals.')->and(array_values(array_intersect(['check', 'second_reading'], array_keys($line))))->toBe($key === null ? [] : [$key]);
    })->with([
        'the same words' => ['eco ledger costs five thousand riyals.', null],
        'another number' => ['eco ledger costs nine thousand riyals.', 'second_reading'],
        'other words' => ['Our cat was asleep under that old table.', 'check'],
    ]);

    it('stays in doubt behind the most lines that are heard again', function () {
        keepsHears(KEEPS_PRICE);
        $call = keepsCall([KEEPS_NAME, ...array_fill(0, DoubleCheck::MAX_LINES + 2, str_replace('five', '?five', KEEPS_PRICE))], 180);
        keepsCheck($call);
        expect(keepsInDoubt($call))->toBe([13, 14]);

        keepsRestore($call);
        expect(keepsInDoubt($call))->toBe([13, 14]);
    });
});

describe('a transcript from before', function () {
    beforeEach(function () {
        /** What the older code left: the first words without a mark, and one line that a person changed after the second engine had heard it. */
        keepsHears('Good morning, my friend. '.KEEPS_OTHER.' '.KEEPS_OTHER);
        $this->call = keepsCall(['Good morning, my friend.', KEEPS_PRICE, KEEPS_PRICE]);
        $first = $this->call->segments;
        $this->heard = keepsCheck($this->call)->segments;
        $changed = [...array_diff_key($this->heard[2], ['words' => 1, 'uncertain' => 1, 'check' => 1, 'second_reading' => 1]), 'text' => 'The website is six thousand riyals.'];
        $this->call->update(['segments' => [$this->heard[0], $this->heard[1], $changed], 'edited_at' => now()]);
        $this->keep = fn (string $at) => $this->call->revisions()->create(['source' => TranscriptRevision::ORIGINAL, 'segments' => $first, 'text' => 'x'])->forceFill(['created_at' => $at])->save();
    });

    it('takes the marks that the row still has, and has the line in doubt that lost them', function () {
        ($this->keep)('2027-08-03 10:00:00');
        $restored = keepsRestore($this->call)->segments;

        expect($restored[1])->toEqual($this->heard[1])->and($restored[2]['text'])->toBe(KEEPS_PRICE)->and(keepsInDoubt($this->call))->toBe([1, 2]);
    });

    it('believes the first words that were kept after the second engine had answered', function () {
        ($this->keep)('2027-08-03 10:00:09');
        keepsRestore($this->call);

        expect(keepsInDoubt($this->call))->toBe([1]);
    });
});

describe('two at the same moment', function () {
    it('restores the row as it is now, not as somebody read it before', function () {
        keepsHears(KEEPS_NAME.' '.KEEPS_OTHER);
        $call = keepsCall([KEEPS_NAME, KEEPS_PRICE]);
        $early = Transcript::query()->findOrFail($call->id);
        $heard = keepsCheck($call)->segments[1];

        expect(app(TranscriptEditor::class)->restoreOriginal($early)->segments[1])->toEqual($heard)->and($call->refresh()->segments[1])->toEqual($heard);

        $early = Transcript::query()->findOrFail($call->id);
        keepsEdit($call, 1, 'The website is eight thousand riyals.');
        expect(app(TranscriptEditor::class)->restoreOriginal($early)->segments[1])->toEqual($heard)->and($call->refresh()->segments[1])->toEqual($heard);
    });

    it('keeps the marks of a line that is changed by somebody who read it before the answer', function () {
        keepsHears(KEEPS_NAME.' '.KEEPS_OTHER);
        $call = keepsCall([KEEPS_NAME, KEEPS_PRICE]);
        $early = Transcript::query()->findOrFail($call->id);
        $heard = keepsCheck($call)->segments[1];
        app(TranscriptEditor::class)->edit($early, [1 => 'The website is eight thousand riyals.']);

        expect(keepsRestore($call)->segments[1])->toEqual($heard);
    });
});

it('asks no engine, bills nothing, deletes nothing and answers with the fields it had', function () {
    keepsHears(KEEPS_NAME.' '.KEEPS_OTHER);
    $call = keepsCall([KEEPS_NAME, KEEPS_PRICE]);
    keepsCheck($call);
    keepsEdit($call, 1, 'The website is eight thousand riyals.');
    $fields = fn (): array => array_keys($this->getJson("/api/transcripts/{$call->id}/revisions")->assertOk()->json('data.0'));
    [$asked, $billed, $jobs, $listed] = [$this->asked, UsageLedgerEntry::query()->count(), count(Queue::pushedJobs()), $fields()];
    $kept = TranscriptRevision::query()->orderBy('id')->get(['id', 'source', 'text', 'created_at'])->toArray();
    expect($asked)->toBeGreaterThan(0);

    $answer = $this->postJson("/api/transcripts/{$call->id}/restore")->assertOk();
    expect($this->asked)->toBe($asked)->and(UsageLedgerEntry::query()->count())->toBe($billed)->and(count(Queue::pushedJobs()))->toBe($jobs)
        ->and(TranscriptRevision::query()->orderBy('id')->get(['id', 'source', 'text', 'created_at'])->take(count($kept))->toArray())->toBe($kept)
        ->and(TranscriptRevision::query()->pluck('source')->sort()->values()->all())->toBe(['edit', 'original', 'replace', 'restore'])
        ->and($answer->getContent())->not->toContain('not_heard_again')->not->toContain('second_reading')->and($fields())->toBe($listed);
});

it('leaves a transcript as it always was that no second engine was to hear', function () {
    app(SettingsRepository::class)->set('accuracy.double_check', false);
    app(SettingsRepository::class)->set(ShortNoteCheck::SETTING, false);
    $call = keepsCall([KEEPS_NAME, str_replace('five', '?five', KEEPS_PRICE)]);
    $first = $call->revisions()->where('source', TranscriptRevision::ORIGINAL)->sole()->segments;
    keepsEdit($call, 1, 'The website is eight thousand riyals.');

    expect(keepsRestore($call)->segments)->toEqual($first)->and($call->revisions()->where('source', TranscriptRevision::ORIGINAL)->sole()->segments)->toEqual($first);
});

it('writes nothing for Madad while it is shut, and keeps what everybody sees', function () {
    config(['madad.open' => false]);
    keepsHears('Welcome to EchoLedger, my friend. '.KEEPS_OTHER);
    $call = keepsCall([KEEPS_NAME, KEEPS_PRICE]);
    $heard = keepsCheck($call)->segments[1];
    keepsEdit($call, 1, 'The website is eight thousand riyals.');

    $restored = keepsRestore($call)->segments;
    expect($restored[1])->toEqual($heard)->and($restored[1])->toHaveKey('check')->and($restored[0]['text'])->toBe(KEEPS_NAME)
        ->and((string) json_encode($call->revisions()->pluck('segments')->push($restored)))->not->toContain('not_heard_again')->not->toContain('second_reading');
});

it('knows no price after the button that it did not know before it', function () {
    $price = fn (Transcript $transcript): array => array_map(fn (array $claim): int => count(Gates::run('call', Lines::ofCall($transcript->refresh()->segments), [new Claim(...$claim)], now())->facts),
        [['L1', 'The website of EchoLedger is five thousand riyals', 'price', 'said'], ['L1', 'The website of eco ledger is five thousand riyals', 'price', 'said'], ['L2', 'The app is three thousand riyals', 'price', 'said']]);
    keepsHears('The website of EchoLedger is nine thousand riyals. The app is four thousand riyals.');
    $call = keepsCall(['The website of eco ledger is five thousand riyals.', 'The app is three thousand riyals.']);
    keepsCheck($call);
    expect($price($call))->toBe([0, 0, 0]);
    keepsRestore($call);
    expect($price($call))->toBe([0, 0, 0]);

    // The same prices, heard twice: known before the button. After it the line that has other words waits for the person.
    keepsHears('The website of EchoLedger is five thousand riyals. The app is three thousand riyals.');
    $call = keepsCall(['The website of eco ledger is five thousand riyals.', 'The app is three thousand riyals.']);
    keepsCheck($call);
    expect($price($call))->toBe([1, 0, 1]);
    keepsRestore($call);
    expect($price($call))->toBe([0, 0, 1]);
});

it('finds the first words of an engine of the server whenever they were kept', function () {
    $call = keepsCall([KEEPS_NAME]);
    $call->revisions()->where('source', TranscriptRevision::ORIGINAL)->update(['created_at' => now()->subHour()]);

    expect(keepsRestore($call)->segments[0]['text'])->toBe(KEEPS_NAME)->and($call->edited_at)->toBeNull();
});

it('does not bring back the words of captions that a device has sent anew', function () {
    $session = CaptureSession::factory()->create(['user_id' => $this->device->user_id, 'device_id' => $this->device->id]);
    $send = fn (string $text): string => (string) $this->postJson("/api/sessions/{$session->id}/transcripts", ['kind' => 'live', 'provider' => 'soniox', 'language' => 'en',
        'segments' => [['channel' => 1, 'speaker' => 'Me', 'start_ms' => 0, 'end_ms' => 900, 'text' => $text]]])->assertCreated()->json('id');
    $live = Transcript::query()->findOrFail($send('Good morning.'));
    keepsEdit($live, 0, 'Good evening.');
    $this->travel(5)->seconds();
    expect($send('We begin at nine.'))->toBe($live->id)->and(keepsRestore($live)->segments[0]['text'])->toBe('We begin at nine.');

    keepsEdit($live, 0, 'We begin at ten.');
    expect(keepsRestore($live)->segments[0]['text'])->toBe('We begin at nine.')->and($live->revisions()->count())->toBe(5);
});
