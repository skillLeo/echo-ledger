<?php

declare(strict_types=1);

use App\Enums\TranscriptKind;
use App\Enums\TranscriptStatus;
use App\Models\CaptureSession;
use App\Models\Transcript;
use App\Models\TranscriptRevision;
use App\Services\EngineComparison;
use App\Services\Retranscriber;
use App\Services\TranscriptEditor;
use App\Services\TranscriptImprover;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Feature\Api\Support\InteractsWithDeviceApi;

uses(InteractsWithDeviceApi::class);

/*
 * A recording gets a better version of its text (an Improve, "Use this version") while its page is open in an app. Accept of a
 * suggested fix, Find and replace and Restore then named the version before, and changed it: the person read that the price is
 * corrected, and the recording still showed the wrong one. Now nothing changes there, and the answer has the version of now.
 */
beforeEach(function () {
    Queue::fake();
    [$this->device, $this->token] = $this->enroll(platform: 'windows');
    $this->asToken($this->token);
    $this->session = CaptureSession::factory()->create(['user_id' => $this->device->user_id, 'device_id' => $this->device->id]);
    /** A finished version with a suggested fix of its own, and a line that was corrected, so that there is something to restore. */
    $this->version = function (string $heard, string $corrected, array $fix, TranscriptKind $kind, string $engine): Transcript {
        $line = fn (string $text): array => ['channel' => 1, 'speaker' => 'Me', 'start_ms' => 0, 'end_ms' => 1200, 'text' => $text];
        $version = $this->session->transcripts()->create(['kind' => $kind, 'provider' => $engine, 'status' => TranscriptStatus::Completed, 'language' => 'en', 'completed_at' => now(),
            'text' => 'Me: '.$heard, 'segments' => [$line($heard)], 'meta' => ['suggestions' => [['line' => 0, 'from' => $fix[0], 'to' => $fix[1], 'reason' => 'name', 'status' => 'open']]]]);

        return app(TranscriptEditor::class)->saveSegments($version, [$line($corrected)], TranscriptRevision::REPLACE, 'Vocabulary')->fresh();
    };
    $this->shown = ($this->version)('The price is 4,000, Ahmd.', 'The price is 4,000 now, Ahmd.', ['Ahmd', 'Ahmad'], TranscriptKind::Final, 'assemblyai');
    $this->better = ($this->version)('The price is four thousand, Aly.', 'The price is 4,000 in all, Aly.', ['Aly', 'Ali'], TranscriptKind::Alternate, 'soniox');
    $this->improve = function (): void {
        expect(app(Retranscriber::class)->choose($this->better))->toBeTrue();
        app(TranscriptImprover::class)->keepReplaced($this->session->fresh());
    };
    $this->press = fn (Transcript $version, string $where, array $body) => $this->postJson("/api/transcripts/{$version->id}/{$where}", $body);
    $this->says = fn (Transcript $version): string => $version->fresh()->segments[0]['text'];
    /** Every version of every recording and all that was kept of them, as the database has it. */
    $this->stored = fn (): string => json_encode([DB::table('transcripts')->orderBy('id')->get(), DB::table('transcript_revisions')->orderBy('id')->get(), DB::table('capture_sessions')->orderBy('id')->get()], JSON_THROW_ON_ERROR);
});

/** What a person presses: its address, what is sent, and what they read when the recording has another version by now. */
function pressesOnAVersion(): array
{
    $closed = 'That suggestion is no longer open.';
    $newer = 'This recording has a newer version of its text now. Nothing was changed.';

    return [
        'Accept' => ['suggestions/0', ['accept' => true], $closed],
        'Dismiss' => ['suggestions/0', ['accept' => false], $closed],
        'Find and replace' => ['replace', ['find' => '4,000', 'replace' => '5,000'], $newer],
        'Restore' => ['restore', [], $newer],
    ];
}

it('changes nothing in a version that an Improve has replaced, and answers with the one the recording shows now', function (string $where, array $body, string $sentence) {
    ($this->improve)();
    $stored = ($this->stored)();

    $answer = ($this->press)($this->shown, $where, $body)->assertStatus(409)->assertJsonPath('code', 'transcript_replaced')->assertJsonPath('message', $sentence);

    expect(array_keys($answer->json()))->toEqualCanonicalizing(['message', 'code', 'transcript'])
        // The same transcript as everywhere else, field by field, with the fixes that are open in it.
        ->and($answer->json('transcript'))->toBe($this->getJson("/api/transcripts/{$this->better->id}")->assertOk()->json())
        ->and($answer->json('transcript.segments.0.text'))->toBe('The price is 4,000 in all, Aly.')
        ->and(array_column($answer->json('transcript.suggestions'), 'from'))->toBe(['Aly'])
        ->and(($this->stored)())->toBe($stored);
})->with(pressesOnAVersion());

it('does as it is told when the press comes again for the version of now', function (string $where, array $body, string $sentence, string $says) {
    ($this->improve)();
    $now = ($this->press)($this->shown, $where, $body)->assertStatus(409)->json('transcript.id');

    $this->postJson("/api/transcripts/{$now}/{$where}", $body)->assertOk();

    expect(($this->says)($this->better))->toBe($says)->and(($this->says)($this->shown))->toBe('The price is 4,000 now, Ahmd.');
})->with([
    'Accept' => [...pressesOnAVersion()['Accept'], 'The price is 4,000 in all, Ali.'],
    'Dismiss' => [...pressesOnAVersion()['Dismiss'], 'The price is 4,000 in all, Aly.'],
    'Find and replace' => [...pressesOnAVersion()['Find and replace'], 'The price is 5,000 in all, Aly.'],
    'Restore' => [...pressesOnAVersion()['Restore'], 'The price is four thousand, Aly.'],
]);

it('finds "Use this version" and a version of Compare engines too', function (string $where, array $body, string $sentence) {
    ($this->improve)();
    app(TranscriptImprover::class)->useVersion($this->session->fresh(), $this->shown->id);

    ($this->press)($this->better, $where, $body)->assertStatus(409)->assertJsonPath('code', 'transcript_replaced')->assertJsonPath('message', $sentence)->assertJsonPath('transcript.id', $this->shown->id);
    // The one that is the recording's again takes every press again.
    ($this->press)($this->shown, $where, $body)->assertOk();

    $run = ($this->version)('The price is 4 thousand.', 'The price is 4,000, from a third engine.', ['third', 'other'], TranscriptKind::Trial, 'deepgram');
    app(EngineComparison::class)->useAsTranscript($run);
    ($this->press)($this->shown, $where, $body)->assertStatus(409)->assertJsonPath('code', 'transcript_replaced')->assertJsonPath('transcript.id', $run->id);
})->with(pressesOnAVersion());

it('takes the captions for what the recording shows until its final transcript has words', function (string $where, array $body, string $sentence) {
    $captions = ($this->version)('The price is 4,000, from the captions.', 'The price is 4,000, from our captions.', ['our', 'the'], TranscriptKind::Live, 'deepgram');
    $finished = $this->shown->only(['status', 'segments']);
    $this->shown->update(['status' => TranscriptStatus::Processing, 'segments' => null]);

    ($this->press)($captions, $where, $body)->assertOk()->assertJsonPath(isset($body['find']) ? 'transcript.id' : 'id', $captions->id);

    $this->shown->update($finished);
    ($this->press)($captions, $where, $body)->assertStatus(409)->assertJsonPath('code', 'transcript_replaced')->assertJsonPath('message', $sentence)->assertJsonPath('transcript.id', $this->shown->id);
})->with(pressesOnAVersion());

it('never looks for a fix of the version before in the one of now, nor the other way round', function () {
    $this->shown->changeMeta(fn (array $meta): array => ['suggestions' => [['status' => 'accepted'] + $meta['suggestions'][0]]] + $meta);
    ($this->improve)();

    // Decided there already, or never there: the recording has another version, and that comes first.
    foreach ([0, 7] as $fix) {
        ($this->press)($this->shown, "suggestions/{$fix}", ['accept' => true])->assertStatus(409)->assertJsonPath('code', 'transcript_replaced');
    }
    ($this->press)($this->better, 'suggestions/7', ['accept' => true])->assertNotFound()->assertJsonPath('code', 'suggestion_not_found')->assertJsonPath('message', 'That suggestion is no longer open.');
    expect(($this->says)($this->better))->toBe('The price is 4,000 in all, Aly.');
});

it('says first what was wrong before: nothing to find, not finished, not theirs', function () {
    ($this->improve)();
    ($this->press)($this->shown, 'replace', ['find' => '', 'replace' => 'x'])->assertUnprocessable()->assertJsonPath('code', 'validation_failed');
    $this->shown->fresh()->update(['status' => TranscriptStatus::Processing]);
    ($this->press)($this->shown, 'replace', ['find' => '4,000', 'replace' => '5,000'])->assertStatus(409)->assertJsonPath('code', 'transcript_not_ready');

    [, $stranger] = $this->enroll();
    foreach (pressesOnAVersion() as [$where, $body]) {
        $this->asToken($stranger)->postJson("/api/transcripts/{$this->shown->id}/{$where}", $body)->assertNotFound()->assertExactJson(['message' => 'Transcript not found.', 'code' => 'transcript_not_found']);
    }
});

it('leaves the version of now as it was for everybody: an original that nobody changed, and words that are not there', function () {
    $fresh = CaptureSession::factory()->create(['user_id' => $this->device->user_id, 'device_id' => $this->device->id])->transcripts()->create(['kind' => TranscriptKind::Final, 'provider' => 'soniox',
        'status' => TranscriptStatus::Completed, 'text' => 'Me: Hello.', 'segments' => [['channel' => 1, 'speaker' => 'Me', 'start_ms' => 0, 'end_ms' => 900, 'text' => 'Hello.']]]);

    ($this->press)($fresh, 'restore', [])->assertOk()->assertJsonPath('id', $fresh->id);
    ($this->press)($fresh, 'replace', ['find' => 'zebra', 'replace' => 'x'])->assertOk()->assertJsonPath('replaced', 0)->assertJsonPath('transcript.id', $fresh->id);
    expect(TranscriptRevision::query()->where('transcript_id', $fresh->id)->count())->toBe(0);
});
