<?php

declare(strict_types=1);

use App\Enums\TranscriptStatus;
use App\Exceptions\ApiError;
use App\Filament\Resources\CaptureSessions\Pages\ViewCaptureSession;
use App\Models\Transcript;
use App\Models\TranscriptRevision;
use App\Services\ClientAi\ClientWorkspace;
use App\Services\SettingsRepository;
use App\Services\TextReplacements;
use App\Services\TranscriptEditor;
use App\Services\TranscriptStore;
use App\Stt\Data\NormalizedTranscript;
use App\Stt\Data\Segment;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Livewire\Livewire;
use Tests\Feature\Api\Support\InteractsWithDeviceApi;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

uses(InteractsWithDeviceApi::class);

/*
 * An engine writes a line of any length when it hears no pause. An app sends at most 5,000 characters as one line, and a
 * longer line once lost all that came after them when a single word of it was replaced, by whatever way. And words that are
 * replaced in many places make no line and no call longer than it should be: the line stays as it is then.
 */
const LONG_LINE = 1_600 * 5; // characters before the last words

/** A line of 8,007 characters that ends with [$end]. */
function longLine(string $end = 'the end'): string
{
    return str_repeat('word ', intdiv(LONG_LINE, 5)).$end;
}

beforeEach(function () {
    Queue::fake();
    Filament::setCurrentPanel('app');
    $this->device = Fx::device();
    $this->session = Fx::session($this->device->user, $this->device, ['language' => 'en']);
    $this->transcript = Fx::transcript($this->session, longLine());
    $this->says = fn (): string => (string) Transcript::query()->findOrFail($this->transcript->id)->segments[0]['text'];
    $this->page = fn () => Livewire::actingAs($this->device->user->fresh(), 'web')->test(ViewCaptureSession::class, ['record' => $this->session->id]);
});

it('keeps every word of a long line when one of them is changed', function (Closure $change) {
    expect(mb_strlen(($this->says)()))->toBe(8_007)->toBeGreaterThan(TranscriptEditor::MAX_SEGMENT_CHARS);

    $change->call($this);

    expect(($this->says)())->toBe(longLine('an end'));
})->with([
    'by Find and replace in an app' => [fn () => $this->asToken(Fx::token($this->device))->postJson("/api/transcripts/{$this->transcript->id}/replace", ['find' => 'the end', 'replace' => 'an end'])
        ->assertOk()->assertJsonPath('replaced', 1)->assertJsonPath('transcript.segments.0.text', longLine('an end'))],
    'by Find and replace on its page' => [fn () => ($this->page)()->callAction('replace', data: ['find' => 'the end', 'replace' => 'an end', 'whole_word' => true])
        ->assertNotified(Notification::make()->title('Replaced 1 time')->success())],
    'by hand on its page' => [fn () => expect(($this->page)()->instance()->saveSegment(0, longLine('an end')))->not->toHaveKey('error')],
    'by a suggested fix' => [function (): void {
        $this->transcript->forceFill(['meta' => ['suggestions' => [['line' => 0, 'from' => 'the end', 'to' => 'an end', 'reason' => 'name', 'status' => 'open']]]])->save();
        app(ClientWorkspace::class)->decideFix($this->transcript->fresh(), 0, true);
    }],
    'by a rule of the vocabulary, as it is written' => [function (): void {
        app(SettingsRepository::class)->set('vocabulary.replacements', [['from' => 'the end', 'to' => 'an end']]);
        $this->transcript->update(['status' => TranscriptStatus::Processing, 'segments' => null]);
        app(TranscriptStore::class)->complete($this->transcript->fresh(), new NormalizedTranscript('x', [new Segment(1, 'Me', 0, 900_000, longLine())]));
    }],
]);

/** The transcript gets these lines, one after the other. */
function linesOf(object $test, string ...$lines): void
{
    $test->transcript->update(['segments' => array_map(fn (int $i, string $text): array => ['channel' => 1, 'speaker' => 'Me', 'start_ms' => $i * 1_000, 'end_ms' => $i * 1_000 + 900, 'text' => $text], array_keys($lines), $lines)]);
}

/** Find and replace in an app, as whole words. */
function replaceWords(object $test, string $find, string $replace): TestResponse
{
    return $test->asToken(Fx::token($test->device))->postJson("/api/transcripts/{$test->transcript->id}/replace", ['find' => $find, 'replace' => $replace, 'whole_word' => true]);
}

/** A new transcript of the recording, written while the vocabulary says "always write [$from] as [$to]". */
function writtenWithRule(object $test, string $from, string $to, string ...$lines): array
{
    app(SettingsRepository::class)->set('vocabulary.replacements', [['from' => $from, 'to' => $to]]);
    $test->transcript->update(['status' => TranscriptStatus::Processing, 'segments' => null]);
    app(TranscriptStore::class)->complete($test->transcript->fresh(), new NormalizedTranscript('x', array_map(
        fn (int $i, string $text): Segment => new Segment(1, 'Me', $i * 1_000, $i * 1_000 + 900, $text), array_keys($lines), $lines)));

    return array_column(Transcript::query()->findOrFail($test->transcript->id)->segments, 'text');
}

const LINE_STAYS = 'A line stays as it is when the text would get too long.';

describe('replacing words', function () {
    it('makes no line longer than 5,000 characters', function (string $to, bool $fits) {
        $line = str_repeat('b', 4_996).' x'; // 4,998 characters
        linesOf($this, $line, 'x marks it');
        $new = str_repeat('b', 4_996).' '.$to;

        expect(replaceWords($this, 'x', $to)->assertOk()->json())->toMatchArray(['replaced' => $fits ? 2 : 1])
            ->and(array_column($this->transcript->fresh()->segments, 'text'))->toBe([$fits ? $new : $line, $to.' marks it'])
            ->and(writtenWithRule($this, 'x', $to, $line, 'x marks it'))->toBe([$fits ? $new : $line, $to.' marks it']);
    })->with(['to the last one' => ['xyz', true], 'one more' => ['wxyz', false]]);

    it('makes a longer line of an engine no longer than it is', function (string $to, bool $fits) {
        $new = str_replace('the end', $to, longLine());

        replaceWords($this, 'the end', $to)->assertStatus($fits ? 200 : 422);
        expect(($this->says)())->toBe($fits ? $new : longLine())
            ->and(writtenWithRule($this, 'the end', $to, longLine()))->toBe([$fits ? $new : longLine()]);
    })->with(['a shorter word' => ['an end', true], 'one as long' => ['the top', true], 'a longer one' => ['the last', false]]);

    it('makes all lines of a call together no longer than a million characters', function () {
        // 300 lines of 49 characters; each alone could get to 4,774, all of them together to 1.4 million.
        $lines = array_fill(0, 300, trim(str_repeat('a ', 25)));
        $long = str_repeat('b', 190);
        linesOf($this, ...$lines);

        $answer = replaceWords($this, 'a', $long)->assertOk();
        $now = $answer->json('transcript.segments.*.text');
        $done = array_filter($now, fn (string $text): bool => str_contains($text, 'b'));
        expect(mb_strlen(implode('', $now)))->toBeLessThanOrEqual(1_000_000)->toBeGreaterThan(1_000_000 - 4_725)
            ->and($answer->json('replaced'))->toBe(25 * count($done))
            ->and(array_values(array_unique(array_diff_key($now, $done))))->toBe([$lines[0]]);

        $now = writtenWithRule($this, 'a', str_repeat('b', 100), ...array_fill(0, 500, $lines[0]));
        expect(mb_strlen(implode('', $now)))->toBeLessThanOrEqual(1_000_000)->toBeGreaterThan(1_000_000 - 2_475)
            ->and(array_unique(array_filter($now, fn (string $text): bool => ! str_contains($text, 'b'))))->toHaveCount(1);
    });

    it('makes a call that has more already no longer than it is', function () {
        $lines = array_fill(0, 251, str_repeat('b', 3_998).' x'); // 1,004,000 characters
        linesOf($this, ...$lines);

        replaceWords($this, 'x', 'xy')->assertStatus(422);
        expect($this->transcript->fresh()->segments[0]['text'])->toBe($lines[0]);
        replaceWords($this, 'x', 'y')->assertOk()->assertJsonPath('replaced', 251);
    });

    it('works out the length before a word is written', function () {
        $line = trim(str_repeat('a ', 200_000)); // written out it would have 40 million characters
        linesOf($this, $line);
        $editor = app(TranscriptEditor::class);
        $transcript = $this->transcript->fresh();
        memory_reset_peak_usage();
        $before = memory_get_usage();

        expect(fn () => $editor->replace($transcript, 'a', str_repeat('b', 200), wholeWord: true))->toThrow(fn (ApiError $e) => expect($e->said())->toBe(LINE_STAYS));
        expect(memory_get_peak_usage() - $before)->toBeLessThan(20 * 1024 * 1024)->and(($this->says)())->toBe($line);

        memory_reset_peak_usage();
        $before = memory_get_usage();
        [$written] = TextReplacements::apply([['text' => $line]], TextReplacements::rules([['from' => 'a', 'to' => str_repeat('b', 100)], ['from' => 'a', 'to' => 'c']]));
        expect(memory_get_peak_usage() - $before)->toBeLessThan(20 * 1024 * 1024)->and($written[0]['text'])->toBe($line);
    });
});

describe('a line that was left as it is', function () {
    it('is told of in an app when it is the only one, and nothing is saved', function () {
        replaceWords($this, 'the end', 'the very end')->assertStatus(422)->assertJsonPath('code', 'validation_failed')->assertJsonPath('message', LINE_STAYS);

        expect(($this->says)())->toBe(longLine())->and(TranscriptRevision::query()->count())->toBe(0);
    });

    it('is told of on the page, beside what was replaced or alone', function () {
        linesOf($this, longLine(), 'the end, and the end');
        ($this->page)()->callAction('replace', data: ['find' => 'the end', 'replace' => 'the very end', 'whole_word' => true])
            ->assertNotified(Notification::make()->title('Replaced 2 times')->body(LINE_STAYS)->success());

        linesOf($this, longLine());
        ($this->page)()->callAction('replace', data: ['find' => 'the end', 'replace' => 'the very end', 'whole_word' => true])->assertNotified(LINE_STAYS);
        ($this->page)()->callAction('replace', data: ['find' => 'zebra', 'replace' => 'the very end', 'whole_word' => true])
            ->assertNotified(Notification::make()->title('Nothing matched')->warning());
    });
});

it('says so when words typed on the page are too long for their line, and saves none of them', function (string $line, int $most) {
    linesOf($this, $line);
    $typed = str_repeat('b', $most);

    expect(($this->page)()->instance()->saveSegment(0, $typed.'b'))->toBe(['error' => 'Use at most '.number_format($most).' characters.'])->and(($this->says)())->toBe($line)
        ->and(($this->page)()->instance()->saveSegment(0, $typed))->not->toHaveKey('error')->and(($this->says)())->toBe($typed);
})->with(['a line as an app may send it' => ['Hello.', 5_000], 'a longer one of an engine, where a corrected word may be longer too' => [longLine(), 100_000]]);

it('leaves a suggested fix open when it would make a line too long', function () {
    $line = str_repeat('b', 4_990).' acme'; // 4,995 characters
    linesOf($this, $line);
    $this->transcript->fresh()->forceFill(['meta' => ['suggestions' => [['line' => 0, 'from' => 'acme', 'to' => 'Acme Limited', 'reason' => 'name', 'status' => 'open']]]])->save();

    expect(($this->page)()->instance()->decideFix(0, true))->toBe(['error' => 'Use at most 5,000 characters.'])
        ->and(($this->says)())->toBe($line)->and($this->transcript->fresh()->meta['suggestions'][0]['status'])->toBe('open');
});

it('takes no longer line from an app than before', function () {
    $this->asToken(Fx::token($this->device))->patchJson("/api/transcripts/{$this->transcript->id}", ['edits' => [['index' => 0, 'text' => longLine('an end')]]])
        ->assertUnprocessable()->assertJsonPath('code', 'validation_failed');

    expect(($this->says)())->toBe(longLine());
});
