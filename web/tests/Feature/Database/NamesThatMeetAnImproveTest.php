<?php

declare(strict_types=1);

use App\Enums\TranscriptKind;
use App\Enums\TranscriptStatus;
use App\Exceptions\ApiError;
use App\Models\CaptureSession;
use App\Models\Client;
use App\Models\Transcript;
use App\Services\Retranscriber;
use App\Services\TranscriptEditor;
use App\Services\TranscriptImprover;
use App\Services\VoiceNames;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Tests\Feature\Api\Support\InteractsWithDeviceApi;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

require_once __DIR__.'/Support/meeting_saves.php';

uses(InteractsWithDeviceApi::class);

/*
 * A person says who "Speaker 1" is at the moment an Improve, or "Use this version", puts another version in the place of the
 * one they look at. The name belongs to the version they saw: it is never lost, and never stands at a voice of the other one.
 * How to run it on a real server: LocksReadTheNewestRowTest.
 */
beforeEach(function () {
    saveForEverybody($this);
    Mail::fake();
    Queue::fake();
    $this->owner = Fx::user(['name' => 'Sample Owner', 'email' => 'owner@example.test']);
    $this->device = Fx::device($this->owner);
    $this->id = Fx::session($this->owner, $this->device, ['speaker_names' => ['Speaker 1' => 'Ahmed']])->id;
    $version = fn (TranscriptKind $kind, string $engine, string $first, string $second): string => Transcript::query()->create(['capture_session_id' => $this->id, 'kind' => $kind, 'provider' => $engine,
        'status' => TranscriptStatus::Completed, 'language' => 'en', 'completed_at' => now(), 'text' => 'Words.', 'segments' => [
            ['channel' => 1, 'speaker' => $first, 'start_ms' => 0, 'end_ms' => 900, 'text' => 'The price is 4,000.'],
            ['channel' => 1, 'speaker' => $second, 'start_ms' => 1000, 'end_ms' => 1900, 'text' => 'That is too much.'],
        ]])->id;
    $this->first = $version(TranscriptKind::Final, 'assemblyai', 'Speaker 1', 'Speaker 2');
    // What an Improve has just finished, its voices counted the other way round: it becomes the recording's transcript next.
    $this->better = $version(TranscriptKind::Alternate, 'soniox', 'Speaker 2', 'Speaker 1');
    // Read anew in each request, by whoever asks.
    $this->session = fn (): CaptureSession => CaptureSession::query()->withoutGlobalScopes()->findOrFail($this->id);
    $this->names = fn (array $names, string $version): array => app(TranscriptEditor::class)->renameSpeakers(($this->session)(), $names, version: $version);
    $this->improves = fn (): bool => app(Retranscriber::class)->choose(Transcript::query()->findOrFail($this->better));
    $this->useVersion = fn (string $version) => app(TranscriptImprover::class)->useVersion(($this->session)(), $version);
    /** Who is who in the version the recording shows, and who is still asked about. */
    $this->stands = function (): array {
        $session = ($this->session)();

        return [$session->finalTranscript->id, app(TranscriptEditor::class)->speakerNames($session), array_column(VoiceNames::question($session, $session->finalTranscript)['voices'] ?? [], 'label')];
    };
});

afterEach(fn () => putBackWhatWasThere($this));

it('keeps a name with the version it was given in when the Improve has begun and does not have the recording yet', function () {
    $happened = meanwhile('/^select .* from transcripts where .*kind = /', fn () => ($this->names)(['Speaker 2' => 'Sara'], $this->first));

    expect(($this->improves)())->toBeTrue()->and($happened())->toBe(1)->and(($this->stands)())->toBe([$this->better, [], ['Speaker 2', 'Speaker 1']]);
    ($this->useVersion)($this->first);
    expect(($this->stands)())->toBe([$this->first, ['Speaker 1' => 'Ahmed', 'Speaker 2' => 'Sara'], []]);
});

it('lets a name wait from there until the other version is in its place, and then refuses it for the one that is not shown any more', function (string $moment) {
    $waits = null;
    $saves = fn () => ($this->names)(['Speaker 2' => 'Sara'], $this->first);
    $happened = meanwhile($moment, function () use (&$waits, $saves): void {
        $waits = hasToWait($saves);
    });

    expect(($this->improves)())->toBeTrue()->and($happened())->toBe(1)->and($waits)->toBeTrue()
        ->and($saves)->toThrow(fn (ApiError $e) => expect($e->apiCode())->toBe('transcript_replaced')->and($e->getMessage())->toBe('This recording has a newer version of its text now. Nothing was changed.'))
        ->and(($this->stands)())->toBe([$this->better, [], ['Speaker 2', 'Speaker 1']]);
})->with([
    'the names go with their version' => '/^select .* from capture_sessions where .* for update/',
    'the two change places' => '/^update transcripts set kind = /',
])->skip(fn () => ! locksRows(), 'Only MariaDB and MySQL lock rows.');

it('lets the Improve wait for a name that is just being saved, and then takes it along with its version', function () {
    $waits = null;
    $happened = meanwhile('/^select .* from capture_sessions where .* for update/', function () use (&$waits): void {
        $waits = hasToWait($this->improves);
    });

    expect(($this->names)(['Speaker 2' => 'Sara'], $this->first))->toBe(['Speaker 1' => 'Ahmed', 'Speaker 2' => 'Sara'])->and($happened())->toBe(1)->and($waits)->toBeTrue();
    expect(($this->improves)())->toBeTrue()->and(($this->stands)())->toBe([$this->better, [], ['Speaker 2', 'Speaker 1']]);
    ($this->useVersion)($this->first);
    expect(($this->stands)())->toBe([$this->first, ['Speaker 1' => 'Ahmed', 'Speaker 2' => 'Sara'], []]);
})->skip(fn () => ! locksRows(), 'Only MariaDB and MySQL lock rows.');

it('keeps both answers when two people answer for two voices at the same moment', function () {
    ($this->improves)();
    // The other one has answered between our look at the recording and our press.
    $happened = meanwhile('/^select .* from capture_sessions /', fn () => ($this->names)(['Speaker 1' => 'Sara'], $this->better));

    ($this->names)(['Speaker 2' => 'Ahmed'], $this->better);

    expect($happened())->toBe(1)->and(($this->stands)())->toEqual([$this->better, ['Speaker 1' => 'Sara', 'Speaker 2' => 'Ahmed'], []]);
});

it('finds a version that was chosen back between the look at the page and the press', function () {
    ($this->improves)();
    $happened = meanwhile('/^select .* from capture_sessions /', fn () => ($this->useVersion)($this->first));

    expect(fn () => ($this->names)(['Speaker 2' => 'Ahmed'], $this->better))->toThrow(ApiError::class)->and($happened())->toBe(1)->and(($this->stands)())->toBe([$this->first, ['Speaker 1' => 'Ahmed'], []]);
});

it('finds an Improve that ends after the app\'s request had read the recording, and answers with the version of now', function () {
    $happened = meanwhile('/^select .* from capture_sessions /', fn () => ($this->improves)());

    $this->asToken(Fx::token($this->device))->putJson("/api/sessions/{$this->id}/speakers", ['transcript_id' => $this->first, 'names' => ['Speaker 1' => 'Ahmed Khan']])
        ->assertStatus(409)->assertJsonPath('code', 'transcript_replaced')->assertJsonPath('transcript.id', $this->better)->assertJsonPath('transcript.segments.0.speaker', 'Speaker 2');
    expect($happened())->toBe(1)->and(($this->stands)())->toBe([$this->better, [], ['Speaker 2', 'Speaker 1']]);
    ($this->useVersion)($this->first);
    expect(($this->stands)())->toBe([$this->first, ['Speaker 1' => 'Ahmed'], []]);
});

it('holds the recording from before it looks which version is shown until the name is saved', function () {
    ($this->improves)();
    $waits = null;
    $happened = meanwhile('/^select .*meta.* from transcripts where .*kind = /', function () use (&$waits): void {
        $waits = hasToWait(fn () => ($this->useVersion)($this->first));
    });

    ($this->names)(['Speaker 2' => 'Ahmed'], $this->better);
    expect($happened())->toBe(1)->and($waits)->toBeTrue();
    ($this->useVersion)($this->first);
    expect(($this->stands)())->toBe([$this->first, ['Speaker 1' => 'Ahmed'], []]);
})->skip(fn () => ! locksRows(), 'Only MariaDB and MySQL lock rows.');

it('remembers both people when two recordings of a project get their names at the same moment', function () {
    $project = Fx::client($this->owner)->id;
    ($this->session)()->update(['client_id' => $project]);
    $other = Fx::session($this->owner, $this->device, ['client_id' => $project])->id;
    $remember = fn (string $recording, string $name) => app(TranscriptEditor::class)->renameSpeakers(CaptureSession::query()->withoutGlobalScopes()->with('client')->findOrFail($recording), ['Speaker 1' => $name], true);
    // We have our recording and have begun to read; the other one is saved before we come to the project.
    $happened = meanwhile('/^select .*meta.* from transcripts where .*kind = /', fn () => $remember($other, 'Sara'));

    $remember($this->id, 'Omar');

    expect($happened())->toBe(1)->and(Client::query()->withoutGlobalScopes()->findOrFail($project)->speaker_names)->toEqual(['Speaker 1' => 'Omar', 'Sara' => 'Sara']);
});

it('loses nothing that is written beside a version at that moment', function () {
    $waits = null;
    $writes = fn () => Transcript::query()->findOrFail($this->better)->changeMeta(fn (array $meta): array => [...$meta, 'views' => ['status' => 'ready']]);
    $happened = meanwhile('/^select id, meta from transcripts where .* for update/', function () use (&$waits, $writes): void {
        $waits = hasToWait($writes);
    });

    expect(($this->improves)())->toBeTrue()->and($happened())->toBe(1)->and($waits)->toBeTrue();
    $writes();
    expect(($this->stands)())->toBe([$this->better, [], ['Speaker 2', 'Speaker 1']])->and(Transcript::query()->findOrFail($this->better)->meta['views'])->toBe(['status' => 'ready']);
})->skip(fn () => ! locksRows(), 'Only MariaDB and MySQL lock rows.');
