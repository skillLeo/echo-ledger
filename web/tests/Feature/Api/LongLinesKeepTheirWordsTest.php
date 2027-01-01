<?php

declare(strict_types=1);

use App\Enums\TranscriptStatus;
use App\Filament\Resources\CaptureSessions\Pages\ViewCaptureSession;
use App\Models\Transcript;
use App\Services\ClientAi\ClientWorkspace;
use App\Services\SettingsRepository;
use App\Services\TranscriptEditor;
use App\Services\TranscriptStore;
use App\Stt\Data\NormalizedTranscript;
use App\Stt\Data\Segment;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Tests\Feature\Api\Support\InteractsWithDeviceApi;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

uses(InteractsWithDeviceApi::class);

/*
 * An engine writes a line of any length when it hears no pause. An app sends at most 5,000 characters as one line, and a
 * longer line once lost all that came after them when a single word of it was replaced, by whatever way.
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
    'by Find and replace on its page' => [fn () => ($this->page)()->callAction('replace', data: ['find' => 'the end', 'replace' => 'an end', 'whole_word' => true])->assertNotified('Replaced 1 time')],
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

it('leaves a line alone that would grow without end, and counts only what it replaced', function () {
    $many = trim(str_repeat('a ', 1_000)); // each of them becomes 200 characters
    $this->transcript->update(['segments' => [['channel' => 1, 'speaker' => 'Me', 'start_ms' => 0, 'end_ms' => 900, 'text' => $many], ['channel' => 2, 'speaker' => 'Client', 'start_ms' => 1_000, 'end_ms' => 2_000, 'text' => 'a end']]]);

    $answer = $this->asToken(Fx::token($this->device))->postJson("/api/transcripts/{$this->transcript->id}/replace", ['find' => 'a', 'replace' => str_repeat('b', 200), 'whole_word' => true])->assertOk();

    expect($answer->json('replaced'))->toBe(1)->and($answer->json('transcript.segments.*.text'))->toBe([$many, str_repeat('b', 200).' end']);

    app(SettingsRepository::class)->set('vocabulary.replacements', [['from' => 'a', 'to' => str_repeat('b', 100)]]);
    $this->transcript->update(['status' => TranscriptStatus::Processing, 'segments' => null]);
    app(TranscriptStore::class)->complete($this->transcript->fresh(), new NormalizedTranscript('x', [new Segment(1, 'Me', 0, 900, trim(str_repeat('a ', 2_000)))]));
    expect(($this->says)())->toBe(trim(str_repeat('a ', 2_000)));
});

it('says so when a line typed on its page is too long, and saves nothing of it', function () {
    $state = ($this->page)()->instance()->saveSegment(0, str_repeat('word ', 20_001));

    expect($state)->toBe(['error' => 'Use at most 100,000 characters.'])->and(($this->says)())->toBe(longLine());
});

it('takes no longer line from an app than before', function () {
    $this->asToken(Fx::token($this->device))->patchJson("/api/transcripts/{$this->transcript->id}", ['edits' => [['index' => 0, 'text' => longLine('an end')]]])
        ->assertUnprocessable()->assertJsonPath('code', 'validation_failed');

    expect(($this->says)())->toBe(longLine());
});
