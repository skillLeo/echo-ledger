<?php

declare(strict_types=1);

use App\Enums\TranscriptKind;
use App\Enums\TranscriptStatus;
use App\Models\CaptureSession;
use App\Models\Client;
use App\Models\Transcript;
use App\Models\User;
use App\Services\Connector\ConnectorLibrary;
use App\Services\EngineComparison;
use App\Services\Retranscriber;
use App\Services\TranscriptExporter;
use App\Services\TranscriptImprover;
use App\Services\VoiceNames;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Feature\Api\Support\InteractsWithDeviceApi;

uses(InteractsWithDeviceApi::class);

/*
 * In a recording with one track an engine counts the voices: "Speaker 1", "Speaker 2". A person says who they are. After an
 * Improve another engine can count them the other way round, and the names stood at the wrong person's words without a sign,
 * on the page, in exports and in what was sent. Now a name belongs to the version it was given in, the next version says
 * "Speaker 1" until somebody answers, and the names wait as answers. "Me" and "Client" are the recording's own two tracks:
 * nothing changes for them.
 */
beforeEach(function () {
    Queue::fake();
    [$this->device, $this->token] = $this->enroll(platform: 'windows');
    $this->asToken($this->token);
    $this->project = Client::factory()->create(['user_id' => $this->device->user_id, 'name' => 'Acme']);
    $this->session = CaptureSession::factory()->create(['user_id' => $this->device->user_id, 'device_id' => $this->device->id, 'client_id' => $this->project->id]);
    /** A finished version: [voice, words] for each second. */
    $this->version = function (array $lines, TranscriptKind $kind = TranscriptKind::Alternate, string $engine = 'soniox'): Transcript {
        $segments = array_map(fn (array $line, int $i): array => ['channel' => 1, 'speaker' => $line[0], 'start_ms' => $i * 1000, 'end_ms' => $i * 1000 + 900, 'text' => $line[1]], $lines, array_keys($lines));

        return $this->session->transcripts()->create(['kind' => $kind, 'provider' => $engine, 'status' => TranscriptStatus::Completed, 'language' => 'en', 'completed_at' => now(),
            'text' => implode("\n", array_map(fn (array $line): string => "{$line[0]}: {$line[1]}", $lines)), 'segments' => $segments]);
    };
    $this->first = ($this->version)([['Speaker 1', 'The price is 4,000.'], ['Speaker 2', 'That is too much.']], TranscriptKind::Final, 'assemblyai');
    $this->choose = function (Transcript $version): void {
        expect(app(Retranscriber::class)->choose($version))->toBeTrue();
        app(TranscriptImprover::class)->keepReplaced($this->session->fresh());
    };
    /** An Improve whose engine counts the two voices the other way round. */
    $this->improve = function (): Transcript {
        $better = ($this->version)([['Speaker 2', 'The price is 4,000.'], ['Speaker 1', 'That is too much.']]);
        ($this->choose)($better);

        return $better;
    };
    $this->useVersion = fn (Transcript $version) => app(TranscriptImprover::class)->useVersion($this->session->fresh(), $version->id);
    $this->name = fn (array $names, array $more = []) => $this->putJson("/api/sessions/{$this->session->id}/speakers", ['names' => $names] + $more)->assertOk();
    /** What the apps get, and what stands in the lines of a version wherever they are written out. */
    $this->names = fn (): array => $this->getJson("/api/sessions/{$this->session->id}")->assertOk()->json('speaker_names');
    $this->reads = fn (Transcript $version): array => array_map(fn (array $line): string => "{$line['speaker']}: {$line['text']}", app(TranscriptExporter::class)->lines($version->fresh(), $this->session->fresh()));
    $this->asks = fn (): ?array => VoiceNames::question($now = $this->session->fresh(), $now->finalTranscript);
    /** Everything that is kept of the recording, its versions and its project, as the database has it. */
    $this->stored = fn (): string => json_encode([DB::table('transcripts')->orderBy('id')->get(['id', 'meta', 'segments']), DB::table('capture_sessions')->orderBy('id')->get(['id', 'speaker_names']), DB::table('clients')->orderBy('id')->get(['id', 'speaker_names'])], JSON_THROW_ON_ERROR);
});

it('puts no name on the voices of another version: they say Speaker 1 and Speaker 2, and the names wait as answers', function (Closure $changes) {
    ($this->name)(['Speaker 1' => 'Ahmed', 'Speaker 2' => 'Sara']);
    expect(($this->reads)($this->first))->toBe(['Ahmed: The price is 4,000.', 'Sara: That is too much.']);

    $now = $changes->call($this);

    expect($this->session->fresh()->finalTranscript->id)->toBe($now->id)->and(($this->names)())->toBe([])
        ->and(($this->reads)($now))->toBe(['Speaker 2: The price is 4,000.', 'Speaker 1: That is too much.'])
        ->and(($this->asks)())->toBe(['voices' => [
            ['label' => 'Speaker 2', 'text' => 'The price is 4,000.', 'at_ms' => 0],
            ['label' => 'Speaker 1', 'text' => 'That is too much.', 'at_ms' => 1000],
        ], 'names' => ['Ahmed', 'Sara']]);
    // Everything that is sent or saved in between says it too.
    foreach (['txt', 'md', 'srt', 'vtt', 'json', 'html'] as $format) {
        expect($this->get("/api/transcripts/{$now->id}/export?format={$format}")->assertOk()->getContent())->toContain('Speaker 1')->not->toContain('Ahmed')->not->toContain('Sara');
    }
    expect($this->getJson('/api/library')->assertOk()->json('data.0.transcript.preview'))->toContain('Speaker 2: The price')->not->toContain('Ahmed')
        // And the version they were given in still has them, wherever it is written out.
        ->and(($this->reads)($this->first))->toBe(['Ahmed: The price is 4,000.', 'Sara: That is too much.'])
        ->and($this->get("/api/transcripts/{$this->first->id}/export?format=txt")->assertOk()->getContent())->toContain('Ahmed: The price is 4,000.');
})->with([
    'an Improve' => [fn (): Transcript => ($this->improve)()],
    'Use this version, for one that nobody named' => [function (): Transcript {
        $older = ($this->version)([['Speaker 2', 'The price is 4,000.'], ['Speaker 1', 'That is too much.']], TranscriptKind::Previous, 'deepgram');
        ($this->useVersion)($older);

        return $older;
    }],
    'the best of Compare engines' => [function (): Transcript {
        $run = ($this->version)([['Speaker 2', 'The price is 4,000.'], ['Speaker 1', 'That is too much.']], TranscriptKind::Trial, 'deepgram');
        app(EngineComparison::class)->useAsTranscript($run);

        return $run;
    }],
]);

it('writes nothing down for a voice that nobody has named: an older server that is put back gives it to the apps as it is, and the phone reads only names', function () {
    ($this->name)(['Speaker 1' => 'Ahmed', 'Speaker 2' => 'Sara', 'Client' => 'Jane']);
    $written = fn (): string => (string) DB::table('capture_sessions')->where('id', $this->session->id)->value('speaker_names');

    ($this->improve)();
    expect($written())->toBe('{"Client":"Jane"}')->and(array_column(($this->asks)()['voices'], 'label'))->toBe(['Speaker 2', 'Speaker 1']);
    ($this->name)(['Speaker 2' => 'Ahmed']);
    expect($written())->toBe('{"Client":"Jane","Speaker 2":"Ahmed"}')->and(array_column(($this->asks)()['voices'], 'label'))->toBe(['Speaker 1']);
    ($this->useVersion)($this->first);
    ($this->improve)();
    expect($written())->toBe('{"Client":"Jane"}');
});

it('gives a version that is chosen again its own names, and asks nobody twice', function () {
    ($this->name)(['Speaker 1' => 'Ahmed', 'Speaker 2' => 'Sara']);
    $better = ($this->improve)();
    ($this->name)(['Speaker 2' => 'Ahmed']);
    // One voice has its name, the other one is still asked about.
    expect(($this->names)())->toBe(['Speaker 2' => 'Ahmed'])->and(array_column(($this->asks)()['voices'], 'label'))->toBe(['Speaker 1']);
    ($this->name)(['Speaker 1' => 'Sara']);
    expect(($this->reads)($better))->toBe(['Ahmed: The price is 4,000.', 'Sara: That is too much.'])->and(($this->asks)())->toBeNull();

    ($this->useVersion)($this->first);
    expect(($this->names)())->toBe(['Speaker 1' => 'Ahmed', 'Speaker 2' => 'Sara'])->and(($this->asks)())->toBeNull()
        ->and(($this->reads)($this->first))->toBe(['Ahmed: The price is 4,000.', 'Sara: That is too much.'])
        ->and(($this->reads)($better))->toBe(['Ahmed: The price is 4,000.', 'Sara: That is too much.']);
    ($this->name)(['Speaker 1' => 'Ahmed Khan']);

    ($this->useVersion)($better);
    expect(($this->names)())->toEqual(['Speaker 1' => 'Sara', 'Speaker 2' => 'Ahmed'])->and(($this->asks)())->toBeNull();
    ($this->useVersion)($this->first);
    expect(($this->names)())->toBe(['Speaker 1' => 'Ahmed Khan', 'Speaker 2' => 'Sara']);
});

it('goes on asking for a version that was left before anybody answered', function () {
    ($this->name)(['Speaker 1' => 'Ahmed', 'Speaker 2' => 'Sara']);
    $better = ($this->improve)();
    $question = ($this->asks)();

    ($this->useVersion)($this->first);
    ($this->useVersion)($better);

    expect(($this->asks)())->toBe($question)->and(($this->names)())->toBe([]);
});

it('keeps the names for the next version when nobody answered in between', function () {
    ($this->name)(['Speaker 1' => 'Ahmed', 'Speaker 2' => 'Sara']);
    ($this->improve)();
    ($this->name)(['Speaker 1' => 'Sara Khan']);
    $third = ($this->version)([['Speaker 1', 'The price is 4,000.'], ['Speaker 2', 'That is too much.']], engine: 'deepgram');

    ($this->choose)($third);

    expect(($this->names)())->toBe([])->and(($this->asks)()['names'])->toBe(['Sara Khan', 'Ahmed', 'Sara']);
});

it('changes nothing in a recording with two tracks', function () {
    $this->first->update(['segments' => [['channel' => 1, 'speaker' => 'Me', 'start_ms' => 0, 'end_ms' => 900, 'text' => 'The price is 4,000.'], ['channel' => 2, 'speaker' => 'Client', 'start_ms' => 1000, 'end_ms' => 1900, 'text' => 'That is too much.']]]);
    $this->project->update(['speaker_names' => ['Me' => 'Sam']]);
    ($this->name)(['Client' => 'Jane']);
    $better = ($this->version)([['Me', 'The price is 4,000.'], ['Client', 'That is too much.']]);
    $stored = ($this->stored)();

    expect(app(Retranscriber::class)->choose($better))->toBeTrue()
        ->and(($this->stored)())->toBe($stored)->and(($this->asks)())->toBeNull()
        ->and(($this->names)())->toEqual(['Me' => 'Sam', 'Client' => 'Jane'])->and(($this->reads)($better))->toBe(['Sam: The price is 4,000.', 'Jane: That is too much.']);
});

it('keeps the names of the two tracks when one version has them and the other one counts voices', function () {
    ($this->name)(['Speaker 1' => 'Ahmed', 'Speaker 2' => 'Sara', 'Client' => 'Jane']);
    $tracks = ($this->version)([['Me', 'The price is 4,000.'], ['Client', 'That is too much.']]);

    ($this->choose)($tracks);
    expect(($this->names)())->toBe(['Client' => 'Jane'])->and(($this->asks)())->toBeNull()->and(($this->reads)($tracks))->toBe(['Me: The price is 4,000.', 'Jane: That is too much.']);

    ($this->useVersion)($this->first);
    expect(($this->names)())->toEqual(['Speaker 1' => 'Ahmed', 'Speaker 2' => 'Sara', 'Client' => 'Jane']);
});

it('says nothing and keeps nothing when nobody has a name', function () {
    $better = ($this->version)([['Speaker 2', 'The price is 4,000.'], ['Speaker 1', 'That is too much.']]);
    $stored = ($this->stored)();

    expect(app(Retranscriber::class)->choose($better))->toBeTrue()->and(($this->stored)())->toBe($stored)->and(($this->asks)())->toBeNull()->and(($this->names)())->toBe([]);
});

it('takes the name along when there is one voice before and one now: nobody can be meant but that one', function (string $before, string $now) {
    $this->first->update(['segments' => [['channel' => 1, 'speaker' => $before, 'start_ms' => 0, 'end_ms' => 900, 'text' => 'Buy milk.']]]);
    ($this->name)([$before => 'Ahmed']);
    $better = ($this->version)([[$now, 'Buy milk today.']]);

    ($this->choose)($better);

    expect(($this->names)())->toBe([$now => 'Ahmed'])->and(($this->asks)())->toBeNull()->and(($this->reads)($better))->toBe(['Ahmed: Buy milk today.']);
})->with(['the same label' => ['Speaker 1', 'Speaker 1'], 'an engine that names it otherwise' => ['Speaker', 'Speaker 1']]);

it('offers every name when the number of voices is another one', function (array $before, array $names, array $now, array $voices) {
    $this->first->update(['segments' => array_map(fn (string $voice, int $i): array => ['channel' => 1, 'speaker' => $voice, 'start_ms' => $i * 1000, 'end_ms' => $i * 1000 + 900, 'text' => "Line {$i}."], $before, array_keys($before))]);
    ($this->name)($names);
    ($this->choose)(($this->version)(array_map(fn (string $voice): array => [$voice, 'Words.'], $now)));

    expect(($this->names)())->toBe([])->and($voices === [] ? ($this->asks)() : array_column(($this->asks)()['voices'], 'label'))->toBe($voices === [] ? null : $voices);

    // None of them is lost: the version they were given in has them, and a later one is asked about with them.
    if ($voices === []) {
        ($this->choose)(($this->version)([['Speaker 1', 'One.'], ['Speaker 2', 'Two.']], engine: 'deepgram'));
    }
    expect(($this->asks)()['names'])->toBe(array_values($names));
})->with([
    'three that become two' => [['Speaker 1', 'Speaker 2', 'Speaker 3'], ['Speaker 1' => 'Ahmed', 'Speaker 2' => 'Sara', 'Speaker 3' => 'Omar'], ['Speaker 1', 'Speaker 2'], ['Speaker 1', 'Speaker 2']],
    'one that becomes two' => [['Speaker'], ['Speaker' => 'Ahmed'], ['Speaker 1', 'Speaker 2'], ['Speaker 1', 'Speaker 2']],
    // "Speaker" alone: the engine did not tell them apart, and one name would stand at the words of both.
    'two that are not told apart any more' => [['Speaker 1', 'Speaker 2'], ['Speaker 1' => 'Ahmed', 'Speaker 2' => 'Sara'], ['Speaker'], []],
    'two that become one' => [['Speaker 1', 'Speaker 2'], ['Speaker 1' => 'Ahmed', 'Speaker 2' => 'Sara'], ['Speaker 1'], ['Speaker 1']],
    'a version without a word' => [['Speaker 1', 'Speaker 2'], ['Speaker 1' => 'Ahmed', 'Speaker 2' => 'Sara'], [], []],
]);

describe('the names a project remembers', function () {
    beforeEach(fn () => $this->project->update(['speaker_names' => ['Speaker 1' => 'Ahmed', 'Me' => 'Sam']]));

    it('are put on no version by themselves: they wait as answers, and stand where somebody gave them', function () {
        expect(($this->names)())->toBe(['Me' => 'Sam'])->and(($this->asks)()['names'])->toBe(['Ahmed', 'Sam']);
        ($this->name)(['Speaker 1' => 'Ahmed']);

        $better = ($this->improve)();
        expect(($this->names)())->toBe(['Me' => 'Sam'])->and(($this->asks)()['names'])->toBe(['Ahmed', 'Sam'])->and(($this->reads)($better)[1])->toBe('Speaker 1: That is too much.')
            ->and(($this->reads)($this->first)[0])->toBe('Ahmed: The price is 4,000.');

        ($this->useVersion)($this->first);
        expect(($this->names)())->toEqual(['Speaker 1' => 'Ahmed', 'Me' => 'Sam']);
    });

    it('do not come back at a voice whose name somebody took away again', function () {
        ($this->name)(['Speaker 1' => 'Omar']);
        ($this->name)(['Speaker 1' => '']);
        expect(($this->names)())->toBe(['Me' => 'Sam'])->and(array_column(($this->asks)()['voices'], 'label'))->toBe(['Speaker 2']); // nobody is asked about it again

        ($this->improve)();
        ($this->name)(['Speaker 1' => 'Sara', 'Speaker 2' => 'Ahmed']);
        ($this->name)(['Speaker 1' => '']);
        expect(($this->names)())->toEqual(['Me' => 'Sam', 'Speaker 2' => 'Ahmed'])->and(($this->asks)())->toBeNull();
    });

    it('are still asked about after an app saved its list with that field empty', function () {
        ($this->improve)();
        ($this->name)(['Speaker 2' => 'Ahmed', 'Speaker 1' => '']);

        expect(($this->names)())->toEqual(['Me' => 'Sam', 'Speaker 2' => 'Ahmed'])->and(array_column(($this->asks)()['voices'], 'label'))->toBe(['Speaker 1']);
    });

    it('learn only names, never that a voice has none', function () {
        ($this->improve)();
        ($this->name)(['Speaker 2' => 'Omar'], ['remember_for_client' => true]);

        expect($this->project->fresh()->speaker_names)->toEqual(['Speaker 1' => 'Ahmed', 'Me' => 'Sam', 'Speaker 2' => 'Omar']);
    });
});

describe('names that an app gives for the version in front of the person', function () {
    beforeEach(function () {
        ($this->name)(['Speaker 1' => 'Ahmed', 'Speaker 2' => 'Sara']);
        $this->give = fn (?string $version, array $names = ['Speaker 1' => 'Ahmed Khan'], array $more = []) => $this->putJson("/api/sessions/{$this->session->id}/speakers", ['transcript_id' => $version, 'names' => $names, 'remember_for_client' => true] + $more);
    });

    it('are refused when the recording shows another one by now: nothing is saved, and the answer has the one of now', function (Closure $version) {
        $better = ($this->improve)();
        $old = $version->call($this);
        $stored = ($this->stored)();

        $refused = ($this->give)($old)->assertStatus(409)->assertJsonPath('code', 'transcript_replaced')
            ->assertJsonPath('message', 'This recording has a newer version of its text now. Nothing was changed.');
        expect(array_keys($refused->json()))->toEqualCanonicalizing(['message', 'code', 'transcript'])
            ->and($refused->json('transcript'))->toBe($this->getJson("/api/transcripts/{$better->id}")->assertOk()->json())
            ->and(($this->stored)())->toBe($stored);

        // For the one of now they are saved, also in the project, as before.
        ($this->give)($better->id, ['Speaker 2' => 'Ahmed Khan'])->assertOk()->assertExactJson(['speaker_names' => ['Speaker 2' => 'Ahmed Khan']]);
        expect($this->project->fresh()->speaker_names)->toBe(['Speaker 2' => 'Ahmed Khan']);
    })->with([
        'the one before' => [fn (): string => $this->first->id],
        'one that is deleted' => [function (): string {
            app(Retranscriber::class)->discard($this->first->fresh());

            return $this->first->id;
        }],
        'one of another recording' => [fn (): string => CaptureSession::factory()->create()->transcripts()->create(['kind' => TranscriptKind::Final, 'provider' => 'soniox', 'status' => TranscriptStatus::Completed, 'text' => 'Me: No.', 'segments' => []])->id],
        'no id at all' => [fn (): string => 'x'],
    ]);

    it('leave a voice without a name to be asked about when its field came empty', function () {
        $better = ($this->improve)();

        ($this->give)($better->id, ['Speaker 2' => 'Ahmed', 'Speaker 1' => ''])->assertOk()->assertExactJson(['speaker_names' => ['Speaker 2' => 'Ahmed']]);
        expect(array_column(($this->asks)()['voices'], 'label'))->toBe(['Speaker 1']);
    });

    it('are refused also when nothing in them is to be changed: the page would take the names of the version of now for its own', function () {
        ($this->improve)();

        ($this->give)($this->first->id, ['Speaker 1' => null])->assertStatus(409)->assertJsonPath('code', 'transcript_replaced');
    });

    it('are saved as before for an app that does not say which version it shows', function (array $body) {
        ($this->improve)();

        $this->putJson("/api/sessions/{$this->session->id}/speakers", ['names' => ['Speaker 1' => 'Sara']] + $body)->assertOk()->assertExactJson(['speaker_names' => ['Speaker 1' => 'Sara']]);
    })->with(['not sent' => [[]], 'null' => [['transcript_id' => null]], 'empty' => [['transcript_id' => '']]]);

    it('are for the captions while the recording shows them, and no longer once its final text has come', function () {
        $captions = ($this->version)([['Speaker 1', 'The price is four.'], ['Speaker 2', 'Too much.']], TranscriptKind::Live, 'deepgram');
        $words = $this->first->only(['status', 'segments']);
        $this->first->update(['status' => TranscriptStatus::Processing, 'segments' => null]);

        ($this->give)($captions->id)->assertOk()->assertJsonPath('speaker_names', ['Speaker 1' => 'Ahmed Khan', 'Speaker 2' => 'Sara']);

        $this->first->update($words);
        ($this->give)($captions->id)->assertStatus(409)->assertJsonPath('transcript.id', $this->first->id);
        ($this->give)($this->first->id)->assertOk();
    });

    it('say first what was wrong before', function () {
        ($this->improve)();
        ($this->give)($this->first->id, [])->assertUnprocessable()->assertJsonPath('code', 'validation_failed');
        ($this->give)($this->first->id, [str_repeat('a', 61) => 'x'])->assertUnprocessable();

        [, $stranger] = $this->enroll();
        $this->asToken($stranger);
        ($this->give)($this->first->id)->assertNotFound()->assertExactJson(['message' => 'Session not found.', 'code' => 'session_not_found']);
    });
});

it('has no name in the lines of a version that nobody ever named: a second one that was not chosen, one from before this update', function (TranscriptKind $kind) {
    ($this->name)(['Speaker 1' => 'Ahmed', 'Speaker 2' => 'Sara', 'Client' => 'Jane']);
    $other = ($this->version)([['Speaker 2', 'The price is 4,000.'], ['Speaker 1', 'That is too much.'], ['Client', 'Good.']], $kind);

    expect(($this->reads)($other))->toBe(['Speaker 2: The price is 4,000.', 'Speaker 1: That is too much.', 'Jane: Good.'])
        ->and($this->get("/api/transcripts/{$other->id}/export?format=json")->assertOk()->json('speaker_names'))->toBe(['Client' => 'Jane'])
        ->and(($this->reads)($this->first))->toBe(['Ahmed: The price is 4,000.', 'Sara: That is too much.']);
})->with(['a second one' => TranscriptKind::Alternate, 'an earlier one' => TranscriptKind::Previous]);

it('hands a copy on as its sender read it, without the question and the names that wait', function () {
    $this->project->update(['speaker_names' => ['Speaker 1' => 'Ahmed']]);
    ($this->name)(['Speaker 2' => 'Sara']);
    ($this->improve)();
    $receiver = User::factory()->create(['email' => 'receiver@example.test']);
    [, $theirs] = $this->enroll($receiver);
    $this->postJson("/api/sessions/{$this->session->id}/send", ['to' => [$receiver->email]])->assertCreated();

    $sent = $this->asToken($theirs)->getJson('/api/shared-with-me')->assertOk();
    $copy = CaptureSession::query()->withoutGlobalScopes()->findOrFail($this->postJson("/api/shared-with-me/{$sent->json('data.0.id')}/save")->assertCreated()->json('session_id'));

    expect(array_map(fn (array $line): string => $line['speaker'], app(TranscriptExporter::class)->lines($copy->finalTranscript, $copy)))->toBe(['Speaker 2', 'Speaker 1'])
        ->and(VoiceNames::question($copy, $copy->finalTranscript))->toBeNull()->and($sent->getContent().json_encode([$copy->speaker_names, $copy->finalTranscript->meta]))->not->toContain('Ahmed')->not->toContain('Sara');
});

it('finds no wrong name in the connector, also in a line of an earlier version', function () {
    $this->first->update(['text' => 'Speaker 1: The price is four thousand.', 'segments' => [['speaker' => 'Speaker 1', 'text' => 'The price is four thousand.'] + $this->first->segments[0], $this->first->segments[1]]]);
    ($this->name)(['Speaker 1' => 'Ahmed', 'Speaker 2' => 'Sara']);
    ($this->improve)();
    ($this->name)(['Speaker 2' => 'Ahmed', 'Speaker 1' => 'Sara']);
    $finds = fn (string $words): string => app(ConnectorLibrary::class)->search($this->device->user, $this->device->workspace_id, $words, null, 5);

    // "Four thousand" stands only in the version before, where the same person was Speaker 1.
    expect($finds('4,000'))->toContain('Ahmed: The price is 4,000.')->and($finds('four thousand'))->toContain('Ahmed: The price is four thousand.');
});
