<?php

declare(strict_types=1);

use App\Enums\TranscriptKind;
use App\Enums\TranscriptStatus;
use App\Exceptions\ApiError;
use App\Models\CaptureSession;
use App\Models\Client;
use App\Models\Transcript;
use App\Models\TranscriptRevision;
use App\Services\EngineComparison;
use App\Services\Retranscriber;
use App\Services\TranscriptEditor;
use App\Services\TranscriptImprover;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Tests\Feature\Api\Support\InteractsWithDeviceApi;

uses(InteractsWithDeviceApi::class);

/*
 * docs/API.md "Editing transcripts" (since v1.1): segment edits keep timings, find and replace, restore the original,
 * the revision list, and speaker names per session remembered per client.
 */

beforeEach(function () {
    [$this->device, $this->token] = $this->enroll(platform: 'windows');
    $this->asToken($this->token);
    $this->session = CaptureSession::factory()->create(['user_id' => $this->device->user_id, 'device_id' => $this->device->id]);
    $this->transcript = editableTranscript($this->session);
});

function editableTranscript(CaptureSession $session, TranscriptStatus $status = TranscriptStatus::Completed): Transcript
{
    return $session->transcripts()->create([
        'kind' => TranscriptKind::Final, 'provider' => 'assemblyai', 'status' => $status, 'language' => 'en',
        'text' => "Me: Hello Acme.\nClient: We need the invoice by friday.",
        'segments' => [
            ['channel' => 1, 'speaker' => 'Me', 'start_ms' => 0, 'end_ms' => 1200, 'text' => 'Hello Acme.', 'words' => [['text' => 'Hello', 'start_ms' => 0, 'end_ms' => 400]]],
            ['channel' => 2, 'speaker' => 'Client', 'start_ms' => 1500, 'end_ms' => 4000, 'text' => 'We need the invoice by friday.'],
        ],
    ]);
}

describe('editing segments', function () {
    it('changes the text, keeps the timings, drops stale word timings and marks the transcript edited', function () {
        $response = $this->patchJson("/api/transcripts/{$this->transcript->id}", ['edits' => [['index' => 0, 'text' => "  Hello\n ACME team. "]]])->assertOk();

        expect($response->json('segments.0.text'))->toBe('Hello ACME team.')
            ->and($response->json('segments.0.start_ms'))->toBe(0)
            ->and($response->json('segments.0.end_ms'))->toBe(1200)
            ->and($response->json('segments.0'))->not->toHaveKey('words')
            ->and($response->json('segments.1.text'))->toBe('We need the invoice by friday.')
            ->and($response->json('edited_at'))->toBeString()
            ->and($response->json('text'))->toContain('Hello ACME team.');
    });

    it('keeps the original as the first revision and records each edit with its author', function () {
        $this->patchJson("/api/transcripts/{$this->transcript->id}", ['edits' => [['index' => 0, 'text' => 'Hi Acme.']]])->assertOk();
        $this->patchJson("/api/transcripts/{$this->transcript->id}", ['edits' => [['index' => 1, 'text' => 'We need it by Friday.']]])->assertOk();

        $revisions = $this->getJson("/api/transcripts/{$this->transcript->id}/revisions")->assertOk()->json('data');
        expect(array_column($revisions, 'source'))->toBe(['edit', 'edit', 'original'])
            ->and($revisions[0]['author'])->toBe($this->device->name);
        $original = TranscriptRevision::query()->where('source', 'original')->sole();
        expect($original->segments[0]['text'])->toBe('Hello Acme.')
            ->and($original->segments[0])->toHaveKey('words');
    });

    it('saves nothing when the text is unchanged', function () {
        $this->patchJson("/api/transcripts/{$this->transcript->id}", ['edits' => [['index' => 0, 'text' => 'Hello Acme.']]])->assertOk()
            ->assertJsonPath('edited_at', null);
        expect(TranscriptRevision::query()->count())->toBe(0);
    });

    it('refuses an unknown segment, an empty text and an unfinished transcript', function () {
        $this->patchJson("/api/transcripts/{$this->transcript->id}", ['edits' => [['index' => 7, 'text' => 'x']]])
            ->assertUnprocessable()->assertJsonPath('code', 'segment_not_found');
        $this->patchJson("/api/transcripts/{$this->transcript->id}", ['edits' => [['index' => 0, 'text' => '   ']]])
            ->assertUnprocessable();
        $pending = editableTranscript(CaptureSession::factory()->create(['user_id' => $this->device->user_id, 'device_id' => $this->device->id]), TranscriptStatus::Processing);
        $this->patchJson("/api/transcripts/{$pending->id}", ['edits' => [['index' => 0, 'text' => 'x']]])
            ->assertStatus(409)->assertJsonPath('code', 'transcript_not_ready');
    });

    it('validates the request shape', function (array $body) {
        $this->patchJson("/api/transcripts/{$this->transcript->id}", $body)->assertUnprocessable();
    })->with([
        'no edits' => [[]],
        'empty list' => [['edits' => []]],
        'negative index' => [['edits' => [['index' => -1, 'text' => 'x']]]],
        'text too long' => [['edits' => [['index' => 0, 'text' => str_repeat('a', 5001)]]]],
    ]);

    it('hides another owner\'s transcript', function () {
        [$other] = $this->enroll();
        $foreign = editableTranscript(CaptureSession::factory()->create(['user_id' => $other->user_id, 'device_id' => $other->id]));

        $this->patchJson("/api/transcripts/{$foreign->id}", ['edits' => [['index' => 0, 'text' => 'x']]])
            ->assertNotFound()->assertJsonPath('code', 'transcript_not_found');
        $this->getJson("/api/transcripts/{$foreign->id}/revisions")->assertNotFound();
    });

    it('bumps the session so other devices sync the edit', function () {
        $before = $this->session->fresh()->updated_at;
        $this->travel(2)->minutes();
        $this->patchJson("/api/transcripts/{$this->transcript->id}", ['edits' => [['index' => 0, 'text' => 'Hi.']]])->assertOk();

        expect($this->session->fresh()->updated_at->greaterThan($before))->toBeTrue();
    });
});

/*
 * docs/API.md "Editing transcripts", `was`: an edit may carry the words that stood in the line in front of the person. When
 * the line, or the whole version, is another one by now, nothing is saved and the answer has the newer words.
 */
describe('words that changed since the person saw them', function () {
    beforeEach(function () {
        $this->seen = 'Hello Acme.';
        $this->edit = fn (array $edit, array ...$more) => $this->patchJson("/api/transcripts/{$this->transcript->id}", ['edits' => [$edit, ...$more]]);
        $this->lines = fn (?Transcript $of = null): array => array_column(($of ?? $this->transcript)->fresh()->segments, 'text');
        /** A finished transcript of another run, in the place an Improve keeps it until it is the recording's. */
        $this->better = fn (string $line = 'Hello Acme, this is Sam.', TranscriptKind $kind = TranscriptKind::Alternate): Transcript => $this->session->transcripts()->create([
            'kind' => $kind, 'provider' => 'soniox', 'status' => TranscriptStatus::Completed, 'language' => 'en', 'text' => 'Me: '.$line, 'completed_at' => now(),
            'segments' => [['channel' => 1, 'speaker' => 'Me', 'start_ms' => 0, 'end_ms' => 1200, 'text' => $line]]]);
        $this->improve = function (): Transcript {
            $better = ($this->better)();
            expect(app(Retranscriber::class)->choose($better))->toBeTrue();
            app(TranscriptImprover::class)->keepReplaced($this->session->fresh());

            return $better->fresh();
        };
    });

    it('answers the second of two devices with the newer words and keeps them', function () {
        [, $phone] = $this->enroll($this->device->user);
        ($this->edit)(['index' => 0, 'text' => 'Hello Acme team.', 'was' => $this->seen])->assertOk()->assertJsonPath('segments.0.text', 'Hello Acme team.');
        $before = $this->session->fresh()->updated_at;
        $this->travel(2)->minutes();

        $clash = $this->asToken($phone)->patchJson("/api/transcripts/{$this->transcript->id}", ['edits' => [['index' => 0, 'text' => 'Hallo Acme.', 'was' => $this->seen]]]);

        $clash->assertStatus(409)->assertJsonPath('code', 'line_changed')->assertJsonPath('index', 0)
            ->assertJsonPath('message', "This line has a newer text now. What you typed wasn't saved.")
            ->assertJsonPath('transcript.id', $this->transcript->id)->assertJsonPath('transcript.segments.0.text', 'Hello Acme team.');
        expect(array_keys($clash->json()))->toEqualCanonicalizing(['message', 'code', 'index', 'transcript'])
            // The same transcript as everywhere else, field by field.
            ->and($clash->json('transcript'))->toBe($this->getJson("/api/transcripts/{$this->transcript->id}")->assertOk()->json())
            ->and(($this->lines)())->toBe(['Hello Acme team.', 'We need the invoice by friday.'])
            ->and(TranscriptRevision::query()->where('source', 'edit')->count())->toBe(1)
            ->and($this->session->fresh()->updated_at->equalTo($before))->toBeTrue();
    });

    it('lets Try again through over the newer words, and finds a third change in between', function () {
        ($this->edit)(['index' => 0, 'text' => 'Hello Acme team.', 'was' => $this->seen])->assertOk();
        $newer = ($this->edit)(['index' => 0, 'text' => 'Mine.', 'was' => $this->seen])->assertStatus(409)->json('transcript.segments.0.text');
        app(TranscriptEditor::class)->edit($this->transcript->fresh(), [0 => 'Somebody again.']);

        $newest = ($this->edit)(['index' => 0, 'text' => 'Mine.', 'was' => $newer])->assertStatus(409)->assertJsonPath('code', 'line_changed')->json('transcript.segments.0.text');
        expect($newest)->toBe('Somebody again.');
        ($this->edit)(['index' => 0, 'text' => 'Mine.', 'was' => $newest])->assertOk()->assertJsonPath('segments.0.text', 'Mine.');
    });

    it('takes no space and no mark for a change', function (string $stands, ?string $seen = null) {
        $segments = $this->transcript->segments;
        $this->transcript->update(['segments' => [[...$segments[0], 'text' => $stands], $segments[1]]]);

        ($this->edit)(['index' => 0, 'text' => 'Corrected.', 'was' => $seen ?? $stands])->assertOk()->assertJsonPath('segments.0.text', 'Corrected.');
    })->with([
        'spaces and a line break' => ['Hello Acme.', " Hello \n\n  Acme. "],
        'the engine\'s own spaces' => ["Hello  Acme.\n", 'Hello Acme.'],
        'a no-break space' => ["Hello\u{00A0}Acme.", 'Hello Acme.'],
        // The framework takes these off the ends of whatever an app sends, so they never come back as they were read.
        'direction marks at both ends' => ["\u{200F}قیمت 500 ہے\u{200E}"],
        'a zero-width space at the end' => ["Hello Acme.\u{200B}"],
        'a mark inside stays what it is' => ["می\u{200C}خواہم"],
    ]);

    it('takes what a second engine found out about a line for no change of its words', function () {
        $segments = $this->transcript->segments;
        $segments[0] = [...$segments[0], 'uncertain' => true, 'check' => ['provider' => 'soniox', 'label' => 'Soniox', 'text' => 'Hello Acne.'], 'words' => [['text' => 'Acme.', 'start_ms' => 500, 'end_ms' => 900, 'confidence' => 0.2]]];
        $this->transcript->update(['segments' => $segments, 'meta' => ['views' => ['status' => 'ready', 'roman' => ['Helo Acme.', null]]]]);

        ($this->edit)(['index' => 0, 'text' => 'Hello Acme team.', 'was' => $this->seen])->assertOk()->assertJsonPath('segments.0.text', 'Hello Acme team.');
    });

    it('saves nothing and refuses nothing when the line says the new words already', function () {
        ($this->edit)(['index' => 0, 'text' => 'Hello Acme team.', 'was' => $this->seen])->assertOk();

        ($this->edit)(['index' => 0, 'text' => ' Hello  Acme team. ', 'was' => $this->seen])->assertOk()->assertJsonPath('segments.0.text', 'Hello Acme team.');
        expect(TranscriptRevision::query()->where('source', 'edit')->count())->toBe(1);
    });

    it('saves all edits of a request or none', function () {
        app(TranscriptEditor::class)->edit($this->transcript->fresh(), [1 => 'We need it today.']);

        ($this->edit)(['index' => 0, 'text' => 'Hallo Acme.', 'was' => $this->seen], ['index' => 1, 'text' => 'We need the invoice by Friday.', 'was' => 'We need the invoice by friday.'])
            ->assertStatus(409)->assertJsonPath('code', 'line_changed')->assertJsonPath('index', 1);
        expect(($this->lines)())->toBe(['Hello Acme.', 'We need it today.']);

        // One of them without `was` goes over whatever stands there, as it always did; the other one still decides for both.
        ($this->edit)(['index' => 0, 'text' => 'Hallo Acme.'], ['index' => 1, 'text' => 'We need it on Friday.', 'was' => 'We need it today.'])->assertOk();
        expect(($this->lines)())->toBe(['Hallo Acme.', 'We need it on Friday.']);
    });

    it('takes two edits of one line in one request for one change of the words before them', function () {
        ($this->edit)(['index' => 0, 'text' => 'Hallo Acme.', 'was' => $this->seen], ['index' => 0, 'text' => 'Hallo Acme team.', 'was' => 'Hallo Acme.'])->assertOk()->assertJsonPath('segments.0.text', 'Hallo Acme team.');
    });

    it('compares a line longer than an edit may be to its end', function () {
        $segments = $this->transcript->segments;
        $long = trim(str_repeat('word ', 1_600)); // 7,999 characters
        $set = fn (string $text) => $this->transcript->update(['segments' => [[...$segments[0], 'text' => $text], $segments[1]]]);
        $set($long);
        ($this->edit)(['index' => 0, 'text' => 'Short.', 'was' => $long])->assertOk()->assertJsonPath('segments.0.text', 'Short.');

        $set($long.' and the end');
        ($this->edit)(['index' => 0, 'text' => 'Short again.', 'was' => $long])->assertStatus(409)->assertJsonPath('code', 'line_changed');
        expect(($this->lines)()[0])->toEndWith('and the end');

        $set(str_repeat('a', 100_000));
        ($this->edit)(['index' => 0, 'text' => 'Short.', 'was' => str_repeat('a', 100_001)])->assertUnprocessable()->assertJsonPath('code', 'validation_failed');
        ($this->edit)(['index' => 0, 'text' => 'Short.', 'was' => str_repeat('a', 100_000)])->assertOk();
    });

    it('never saves into a version that an Improve has replaced, and answers with the one the recording shows now', function () {
        $better = ($this->improve)();

        $clash = ($this->edit)(['index' => 1, 'text' => 'We need the invoice by Friday.', 'was' => 'We need the invoice by friday.']);

        $clash->assertStatus(409)->assertJsonPath('code', 'transcript_replaced')->assertJsonPath('index', 1)
            ->assertJsonPath('message', "This recording has a newer version of its text now. What you typed wasn't saved.");
        expect(array_keys($clash->json()))->toEqualCanonicalizing(['message', 'code', 'index', 'transcript'])
            ->and($clash->json('transcript'))->toBe($this->getJson("/api/transcripts/{$better->id}")->assertOk()->json())
            ->and($better->kind)->toBe(TranscriptKind::Final)
            ->and(($this->lines)())->toBe(['Hello Acme.', 'We need the invoice by friday.'])->and(($this->lines)($better))->toBe(['Hello Acme, this is Sam.'])
            ->and(TranscriptRevision::query()->count())->toBe(0);
        // A line that the old version has in the new words already is no way in either: the recording shows another one.
        ($this->edit)(['index' => 0, 'text' => 'Hello Acme.', 'was' => 'Hallo.'])->assertStatus(409)->assertJsonPath('code', 'transcript_replaced');
    });

    it('finds "Use this version" and a second version that was chosen', function () {
        $better = ($this->improve)();
        app(TranscriptImprover::class)->useVersion($this->session->fresh(), $this->transcript->id);

        $this->patchJson("/api/transcripts/{$better->id}", ['edits' => [['index' => 0, 'text' => 'Hello Acme, this is Samir.', 'was' => 'Hello Acme, this is Sam.']]])
            ->assertStatus(409)->assertJsonPath('code', 'transcript_replaced')->assertJsonPath('transcript.id', $this->transcript->id);
        ($this->edit)(['index' => 0, 'text' => 'Hallo Acme.', 'was' => $this->seen])->assertOk()->assertJsonPath('id', $this->transcript->id);

        // The console's Compare engines: a run of it becomes the transcript, and this one the second version.
        $run = ($this->better)('Hello from a third engine.', TranscriptKind::Trial);
        app(EngineComparison::class)->useAsTranscript($run);
        ($this->edit)(['index' => 0, 'text' => 'Hello.', 'was' => 'Hallo Acme.'])->assertStatus(409)->assertJsonPath('code', 'transcript_replaced')->assertJsonPath('transcript.id', $run->id);
    });

    it('finds Find and replace, a suggested fix and Restore in between, each only in the lines they changed', function () {
        $this->postJson("/api/transcripts/{$this->transcript->id}/replace", ['find' => 'acme', 'replace' => 'Acme Ltd'])->assertOk()->assertJsonPath('replaced', 1);

        ($this->edit)(['index' => 0, 'text' => 'Hallo Acme.', 'was' => $this->seen])->assertStatus(409)->assertJsonPath('code', 'line_changed')->assertJsonPath('transcript.segments.0.text', 'Hello Acme Ltd.');
        ($this->edit)(['index' => 1, 'text' => 'We need the invoice by Friday.', 'was' => 'We need the invoice by friday.'])->assertOk();

        $this->transcript->fresh()->changeMeta(fn (array $meta): array => [...$meta, 'suggestions' => [['line' => 1, 'from' => 'invoice', 'to' => 'proforma', 'reason' => '', 'status' => 'open']]]);
        $this->postJson("/api/transcripts/{$this->transcript->id}/suggestions/0", ['accept' => true])->assertOk();
        ($this->edit)(['index' => 1, 'text' => 'Mine.', 'was' => 'We need the invoice by Friday.'])->assertStatus(409)->assertJsonPath('transcript.segments.1.text', 'We need the proforma by Friday.');

        $this->postJson("/api/transcripts/{$this->transcript->id}/restore")->assertOk();
        ($this->edit)(['index' => 0, 'text' => 'Hallo Acme.', 'was' => 'Hello Acme Ltd.'])->assertStatus(409)->assertJsonPath('transcript.segments.0.text', 'Hello Acme.');
    });

    it('goes over newer words without the ones a person saw, as an older app sends it, but never into a version that was replaced', function (array $not) {
        ($this->edit)(['index' => 0, 'text' => 'Hello Acme team.'] + $not)->assertOk();
        ($this->edit)(['index' => 0, 'text' => 'Hallo Acme.'] + $not)->assertOk()->assertJsonPath('segments.0.text', 'Hallo Acme.');
        $better = ($this->improve)();
        $kept = TranscriptRevision::query()->count();

        // "Saved" would be said of a text that nobody sees any more.
        $refused = ($this->edit)(['index' => 1, 'text' => 'We need it today.'] + $not, ['index' => 0, 'text' => 'Hello again.'] + $not);
        $refused->assertStatus(409)->assertJsonPath('code', 'transcript_replaced')->assertJsonPath('index', 1)->assertJsonPath('transcript.id', $better->id)
            ->assertJsonPath('message', "This recording has a newer version of its text now. What you typed wasn't saved.");
        // Also words that stand in the one before already.
        ($this->edit)(['index' => 0, 'text' => 'Hallo Acme.'] + $not)->assertStatus(409)->assertJsonPath('code', 'transcript_replaced');
        expect(($this->lines)())->toBe(['Hallo Acme.', 'We need the invoice by friday.'])->and(($this->lines)($better))->toBe(['Hello Acme, this is Sam.'])->and(TranscriptRevision::query()->count())->toBe($kept);

        // What was wrong before comes first, as with the words.
        ($this->edit)(['index' => 7, 'text' => 'x'] + $not)->assertUnprocessable()->assertJsonPath('code', 'segment_not_found');
        // And the version of now takes it.
        $this->patchJson("/api/transcripts/{$better->id}", ['edits' => [['index' => 0, 'text' => 'Hello again.'] + $not]])->assertOk()->assertJsonPath('segments.0.text', 'Hello again.');
    })->with(['not sent' => [[]], 'null' => [['was' => null]], 'empty' => [['was' => '']], 'only spaces' => [['was' => "  \n"]]]);

    // Its open sheet would send the same line number once more, into the version it shows by then, where another sentence can stand.
    it('saves the line of an Android phone without those words in the version before, as it always did: up to 2.4.0 it sends none', function (array $not) {
        [, $phone] = $this->enroll($this->device->user, platform: 'android');
        $better = ($this->improve)();

        $this->asToken($phone)->patchJson("/api/transcripts/{$this->transcript->id}", ['edits' => [['index' => 0, 'text' => 'Hello again.'] + $not]])
            ->assertOk()->assertJsonPath('id', $this->transcript->id)->assertJsonPath('segments.0.text', 'Hello again.');
        expect(($this->lines)($better))->toBe(['Hello Acme, this is Sam.']);
    })->with(['not sent' => [[]], 'null' => [['was' => null]], 'empty' => [['was' => '']]]);

    it('refuses it to every other device without them, and to an Android phone that sends them', function (string $platform, array $words) {
        [, $device] = $this->enroll($this->device->user, platform: $platform);
        $better = ($this->improve)();

        $this->asToken($device)->patchJson("/api/transcripts/{$this->transcript->id}", ['edits' => [['index' => 0, 'text' => 'Hello again.'] + $words]])
            ->assertStatus(409)->assertJsonPath('code', 'transcript_replaced')->assertJsonPath('transcript.id', $better->id);
        expect(($this->lines)()[0])->toBe('Hello Acme.');
    })->with([
        'Android with them' => ['android', ['was' => 'Hello Acme.']],
        'Windows' => ['windows', []], 'Mac' => ['macos', []], 'Linux' => ['linux', []], 'an iPhone' => ['ios', []],
    ]);

    it('compares a line that really was empty', function () {
        $segments = $this->transcript->segments;
        $this->transcript->update(['segments' => [[...$segments[0], 'text' => ' '], $segments[1]]]);
        $this->travel(1)->minutes();

        ($this->edit)(['index' => 0, 'text' => 'Hello Acme.', 'was' => 'Hello.'])->assertStatus(409)->assertJsonPath('code', 'line_changed')->assertJsonPath('transcript.segments.0.text', ' ');
        ($this->improve)();
        ($this->edit)(['index' => 0, 'text' => 'Hello Acme.', 'was' => ''])->assertStatus(409)->assertJsonPath('code', 'transcript_replaced');
        expect(($this->lines)()[0])->toBe(' ');
    });

    it('answers what was wrong before first: not finished, no such line, an empty line', function () {
        app(TranscriptEditor::class)->edit($this->transcript->fresh(), [0 => 'Hello Acme team.']);
        ($this->edit)(['index' => 0, 'text' => 'Hallo.', 'was' => $this->seen], ['index' => 7, 'text' => 'x', 'was' => 'x'])->assertUnprocessable()->assertJsonPath('code', 'segment_not_found');
        // Through the API a text of spaces alone ends as a missing field before that; the console's reaches the editor.
        expect(fn () => app(TranscriptEditor::class)->edit($this->transcript->fresh(), [0 => 'Hallo.', 1 => ' '], was: [0 => $this->seen, 1 => 'x']))
            ->toThrow(fn (ApiError $e) => expect($e->apiCode())->toBe('segment_empty'));
        ($this->improve)();
        ($this->edit)(['index' => 7, 'text' => 'x', 'was' => 'x'])->assertUnprocessable()->assertJsonPath('code', 'segment_not_found');
        $this->transcript->fresh()->update(['status' => TranscriptStatus::Processing]);
        ($this->edit)(['index' => 0, 'text' => 'Hallo.', 'was' => $this->seen])->assertStatus(409)->assertJsonPath('code', 'transcript_not_ready');
    });

    it('takes the captions for what the recording shows until its final transcript has words', function () {
        $captions = ($this->better)('Hello from the captions.', TranscriptKind::Live);
        $edit = fn (string $text, string $was) => $this->patchJson("/api/transcripts/{$captions->id}", ['edits' => [['index' => 0, 'text' => $text, 'was' => $was]]]);
        $finished = $this->transcript->only(['status', 'segments']);
        $this->transcript->update(['status' => TranscriptStatus::Processing, 'segments' => null]);

        $edit('Hello from our captions.', 'Hello from the captions.')->assertOk();
        $this->transcript->update($finished);
        $edit('Hello.', 'Hello from our captions.')->assertStatus(409)->assertJsonPath('code', 'transcript_replaced')->assertJsonPath('transcript.id', $this->transcript->id);
    });

    it('hides another person\'s transcript as before, with the words or without', function () {
        [$other] = $this->enroll();
        $foreign = editableTranscript(CaptureSession::factory()->create(['user_id' => $other->user_id, 'device_id' => $other->id]));

        foreach ([$this->seen, 'Something else.'] as $was) {
            $this->patchJson("/api/transcripts/{$foreign->id}", ['edits' => [['index' => 0, 'text' => 'x', 'was' => $was]]])
                ->assertNotFound()->assertExactJson(['message' => 'Transcript not found.', 'code' => 'transcript_not_found']);
        }
    });

    it('wants words, and no more than an engine writes in a line', function (mixed $was) {
        ($this->edit)(['index' => 0, 'text' => 'x', 'was' => $was])->assertUnprocessable()->assertJsonPath('code', 'validation_failed');
        expect(($this->lines)()[0])->toBe('Hello Acme.');
    })->with(['a number' => [7], 'a list' => [['Hello Acme.']], 'too long' => [str_repeat('a', 100_001)]]);
});

describe('find and replace', function () {
    it('replaces case-insensitively by default and says how many', function () {
        $response = $this->postJson("/api/transcripts/{$this->transcript->id}/replace", ['find' => 'acme', 'replace' => 'Acme Ltd'])->assertOk();

        expect($response->json('replaced'))->toBe(1)
            ->and($response->json('transcript.segments.0.text'))->toBe('Hello Acme Ltd.');
        expect(TranscriptRevision::query()->where('source', 'replace')->count())->toBe(1);
    });

    it('honours match case and whole word', function () {
        $this->postJson("/api/transcripts/{$this->transcript->id}/replace", ['find' => 'ACME', 'replace' => 'x', 'match_case' => true])
            ->assertOk()->assertJsonPath('replaced', 0);
        $this->postJson("/api/transcripts/{$this->transcript->id}/replace", ['find' => 'in', 'replace' => 'x', 'whole_word' => true])
            ->assertOk()->assertJsonPath('replaced', 0);
        $this->postJson("/api/transcripts/{$this->transcript->id}/replace", ['find' => 'friday', 'replace' => 'Friday', 'whole_word' => true])
            ->assertOk()->assertJsonPath('replaced', 1)->assertJsonPath('transcript.segments.1.text', 'We need the invoice by Friday.');
    });

    it('treats the search text literally and supports Urdu text', function () {
        $this->patchJson("/api/transcripts/{$this->transcript->id}", ['edits' => [['index' => 0, 'text' => 'قیمت (price) ٹھیک ہے']]])->assertOk();

        $this->postJson("/api/transcripts/{$this->transcript->id}/replace", ['find' => '(price)', 'replace' => ''])
            ->assertOk()->assertJsonPath('replaced', 1)->assertJsonPath('transcript.segments.0.text', 'قیمت ٹھیک ہے');
        $this->postJson("/api/transcripts/{$this->transcript->id}/replace", ['find' => 'قیمت', 'replace' => 'دام', 'whole_word' => true])
            ->assertOk()->assertJsonPath('replaced', 1);
    });

    it('needs something to find', function () {
        $this->postJson("/api/transcripts/{$this->transcript->id}/replace", ['find' => '', 'replace' => 'x'])->assertUnprocessable();
    });
});

describe('restoring the original', function () {
    it('puts the provider text back and clears the edited mark', function () {
        $this->patchJson("/api/transcripts/{$this->transcript->id}", ['edits' => [['index' => 0, 'text' => 'Changed.']]])->assertOk();

        $response = $this->postJson("/api/transcripts/{$this->transcript->id}/restore")->assertOk();

        expect($response->json('segments.0.text'))->toBe('Hello Acme.')
            ->and($response->json('segments.0.words'))->toHaveCount(1)
            ->and($response->json('edited_at'))->toBeNull();
        expect(TranscriptRevision::query()->where('source', 'restore')->count())->toBe(1);
    });

    it('leaves a never-edited transcript alone', function () {
        $this->postJson("/api/transcripts/{$this->transcript->id}/restore")->assertOk()->assertJsonPath('segments.0.text', 'Hello Acme.');
        expect(TranscriptRevision::query()->count())->toBe(0);
    });

    it('keeps the original and the newest fifty revisions', function () {
        $editor = app(TranscriptEditor::class);
        for ($i = 0; $i < TranscriptEditor::MAX_REVISIONS + 5; $i++) {
            $editor->edit($this->transcript->fresh(), [0 => "Version {$i}"]);
        }

        expect(TranscriptRevision::query()->where('source', 'original')->count())->toBe(1)
            ->and(TranscriptRevision::query()->where('source', 'edit')->count())->toBe(TranscriptEditor::MAX_REVISIONS);
        $this->postJson("/api/transcripts/{$this->transcript->id}/restore")->assertOk()->assertJsonPath('segments.0.text', 'Hello Acme.');
    });
});

describe('speaker names', function () {
    it('renames speakers for the session and shows them in the session detail', function () {
        $this->putJson("/api/sessions/{$this->session->id}/speakers", ['names' => ['Client' => 'Jane (Acme)', 'Me' => 'Sam']])
            ->assertOk()->assertJsonPath('speaker_names.Client', 'Jane (Acme)');

        $this->getJson("/api/sessions/{$this->session->id}")->assertOk()
            ->assertJsonPath('speaker_names.Client', 'Jane (Acme)')
            ->assertJsonPath('speaker_names.Me', 'Sam');
    });

    it('remembers names for the client, and puts on its next recording only the person\'s own', function () {
        $client = Client::factory()->create(['user_id' => $this->device->user_id]);
        $this->session->update(['client_id' => $client->id]);
        $this->putJson("/api/sessions/{$this->session->id}/speakers", ['names' => ['Me' => 'Sam', 'Client' => 'Jane'], 'remember_for_client' => true])->assertOk();

        // Whoever calls next is not Jane because she called before (NamesAProjectRemembersTest).
        $next = CaptureSession::factory()->create(['user_id' => $this->device->user_id, 'device_id' => $this->device->id, 'client_id' => $client->id]);
        $this->getJson("/api/sessions/{$next->id}")->assertOk()->assertJsonPath('speaker_names', ['Me' => 'Sam']);
        expect($client->fresh()->speaker_names)->toBe(['Me' => 'Sam', 'Client' => 'Jane']);
    });

    it('has the name that was given in the session, and none once a blank one removed it', function () {
        $client = Client::factory()->create(['user_id' => $this->device->user_id, 'speaker_names' => ['Client' => 'Jane']]);
        $this->session->update(['client_id' => $client->id]);

        $this->putJson("/api/sessions/{$this->session->id}/speakers", ['names' => ['Client' => 'Omar']])->assertOk()->assertJsonPath('speaker_names.Client', 'Omar');
        $this->putJson("/api/sessions/{$this->session->id}/speakers", ['names' => ['Client' => '']])->assertOk()->assertExactJson(['speaker_names' => []]);
        expect($this->session->fresh()->speaker_names)->toBeNull();
    });

    /*
     * BW-123: Speakers opened before the names had loaded and then saved: the desktop up to 2.2.0 sends every speaker and
     * null for each blank field. The three bodies below are what the apps send, byte for byte.
     */
    it('leaves a speaker as it is when the desktop sends null for a blank field', function (string $body, array $session, array $project) {
        $client = Client::factory()->create(['user_id' => $this->device->user_id, 'speaker_names' => ['Me' => 'Sara', 'Client' => 'Jane']]);
        $this->session->update(['client_id' => $client->id, 'speaker_names' => ['Client' => 'Omar']]);

        $answer = $this->call('PUT', "/api/sessions/{$this->session->id}/speakers", server: $this->transformHeadersToServerVars(
            ['Content-Type' => 'application/json', 'Accept' => 'application/json', ...$this->defaultHeaders]), content: $body);

        // Of the project's names the person's own stands there by itself.
        $answer->assertOk()->assertExactJson(['speaker_names' => ['Me' => $project['Me'], ...$session]]);
        expect($this->session->fresh()->speaker_names ?? [])->toBe($session)->and($client->fresh()->speaker_names)->toEqual($project);
    })->with([
        'desktop 2.2.0, nothing typed' => ['{"names":{"Me":null,"Client":null},"remember_for_client":false}', ['Client' => 'Omar'], ['Me' => 'Sara', 'Client' => 'Jane']],
        'desktop 2.2.0, nothing typed, kept for the project' => ['{"names":{"Me":null,"Client":null},"remember_for_client":true}', ['Client' => 'Omar'], ['Me' => 'Sara', 'Client' => 'Jane']],
        'desktop 2.2.0, one typed' => ['{"names":{"Me":null,"Client":"Bilal"},"remember_for_client":false}', ['Client' => 'Bilal'], ['Me' => 'Sara', 'Client' => 'Jane']],
        'desktop 2.2.0, one typed, kept for the project' => ['{"names":{"Me":null,"Client":"Bilal"},"remember_for_client":true}', ['Client' => 'Bilal'], ['Me' => 'Sara', 'Client' => 'Bilal', 'Jane' => 'Jane']],
        'the phone, one name' => ['{"names":{"Client":"Bilal"}}', ['Client' => 'Bilal'], ['Me' => 'Sara', 'Client' => 'Jane']],
        'desktop from build 31, only what changed' => ['{"names":{"Me":"Ali"},"remember_for_client":false}', ['Client' => 'Omar', 'Me' => 'Ali'], ['Me' => 'Sara', 'Client' => 'Jane']],
        // It is Omar who is taken away here: the project goes on knowing Jane (NamesAProjectRemembersTest).
        'desktop from build 31, one cleared' => ['{"names":{"Client":""},"remember_for_client":true}', [], ['Me' => 'Sara', 'Client' => 'Jane']],
        'one left, one cleared, one new' => ['{"names":{"Me":null,"Client":"  ","Speaker 3":"Zara"},"remember_for_client":true}', ['Speaker 3' => 'Zara'], ['Me' => 'Sara', 'Client' => 'Jane', 'Speaker 3' => 'Zara']],
    ]);

    it('counts in the log how many names stayed, and never which', function () {
        $this->device->forceFill(['app_version' => '2.2.0'])->save();
        $this->session->update(['speaker_names' => ['Client' => 'Omar']]);
        Log::spy();
        $send = fn (array $names) => $this->putJson("/api/sessions/{$this->session->id}/speakers", ['names' => $names])->assertOk();

        $send(['Me' => null, 'Client' => null]);
        Log::shouldHaveReceived('warning')->once()->with('Speaker names left as they are, the app sent null for them', ['kept' => 1, 'sent' => 2, 'app' => '2.2.0']);
        // Nothing to lose, or a name taken away on purpose: no line.
        $send(['Me' => null, 'Client' => 'Bilal']);
        $send(['Client' => '']);
        Log::shouldHaveReceived('warning')->once();
    });

    it('validates names and hides other owners\' sessions', function () {
        $this->putJson("/api/sessions/{$this->session->id}/speakers", ['names' => ['Client' => str_repeat('n', 61)]])->assertUnprocessable();
        $this->putJson("/api/sessions/{$this->session->id}/speakers", ['names' => []])->assertUnprocessable();
        [$other] = $this->enroll();
        $foreign = CaptureSession::factory()->create(['user_id' => $other->user_id, 'device_id' => $other->id]);
        $this->putJson("/api/sessions/{$foreign->id}/speakers", ['names' => ['Me' => 'x']])->assertNotFound();
    });

    it('answers an empty object when nobody was renamed', function () {
        expect($this->getJson("/api/sessions/{$this->session->id}")->assertOk()->getContent())->toContain('"speaker_names":{}');
    });
});

it('rolls the editing migration back and forth', function () {
    $migration = 'database/migrations/2026_10_27_000001_create_transcript_revisions_table.php';
    Artisan::call('migrate:rollback', ['--path' => $migration, '--force' => true]);
    expect(Schema::hasTable('transcript_revisions'))->toBeFalse()
        ->and(Schema::hasColumn('capture_sessions', 'speaker_names'))->toBeFalse()
        ->and(Schema::hasColumn('transcripts', 'edited_at'))->toBeFalse();

    Artisan::call('migrate', ['--path' => $migration, '--force' => true]);
    expect(Schema::hasTable('transcript_revisions'))->toBeTrue()
        ->and(Schema::hasColumn('clients', 'speaker_names'))->toBeTrue();
});
