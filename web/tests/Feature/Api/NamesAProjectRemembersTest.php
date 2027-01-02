<?php

declare(strict_types=1);

use App\Enums\SourceApp;
use App\Enums\TranscriptKind;
use App\Enums\TranscriptStatus;
use App\Models\CaptureSession;
use App\Models\Client;
use App\Models\Transcript;
use App\Models\User;
use App\Services\Callers\CallerMatcher;
use App\Services\ClientAi\ClientAi;
use App\Services\ClientAi\ClientWorkspace;
use App\Services\Connector\ConnectorLibrary;
use App\Services\ConsoleUploads;
use App\Services\CredentialVault;
use App\Services\Retranscriber;
use App\Services\Sharing\WhatsAppMessage;
use App\Services\TranscriptExporter;
use App\Services\TranscriptImprover;
use App\Services\VoiceNames;
use App\Stt\TranscriptNormalizer;
use Illuminate\Support\Facades\Queue;
use Tests\Feature\Api\Support\InteractsWithDeviceApi;

uses(InteractsWithDeviceApi::class);

/*
 * "Remember these names for this project". A project remembered a name by its label, and put it on the next recording by itself:
 * "Speaker 1" is whoever an engine hears first there, so Sara's name stood at the 4,000 that Ahmed said, in the page, the apps,
 * exports and in what was sent. "Client" is whoever calls. Now the project knows people, and their names are answers: nothing
 * stands by itself but the person's own name at their own microphone, and who the other side is when the call itself says so.
 */
beforeEach(function () {
    Queue::fake();
    [$this->device, $this->token] = $this->enroll(platform: 'windows');
    $this->asToken($this->token);
    $this->project = Client::factory()->create(['user_id' => $this->device->user_id, 'name' => 'Acme']);
    /** A recording of the project with its text: [voice, words] for each second. */
    $this->recording = function (array $lines, array $more = []): CaptureSession {
        $session = CaptureSession::factory()->create([...['user_id' => $this->device->user_id, 'device_id' => $this->device->id, 'client_id' => $this->project->id], ...$more]);
        ($this->version)($session, $lines, TranscriptKind::Final, 'assemblyai');

        return $session;
    };
    $this->version = fn (CaptureSession $of, array $lines, TranscriptKind $kind = TranscriptKind::Alternate, string $engine = 'soniox'): Transcript => $of->transcripts()->create([
        'kind' => $kind, 'provider' => $engine, 'status' => TranscriptStatus::Completed, 'language' => 'en', 'completed_at' => now(),
        'text' => implode("\n", array_map(fn (array $line): string => "{$line[0]}: {$line[1]}", $lines)),
        'segments' => array_map(fn (array $line, int $i): array => ['channel' => $line[0] === 'Client' ? 2 : 1, 'speaker' => $line[0], 'start_ms' => $i * 1000, 'end_ms' => $i * 1000 + 900, 'text' => $line[1]], $lines, array_keys($lines)),
    ]);
    $this->name = fn (CaptureSession $of, array $names, bool $remember = false): array => $this->putJson("/api/sessions/{$of->id}/speakers", ['names' => $names, 'remember_for_client' => $remember])->assertOk()->json('speaker_names');
    $this->names = fn (CaptureSession $of): array => $this->getJson("/api/sessions/{$of->id}")->assertOk()->json('speaker_names');
    $this->asks = function (CaptureSession $of): ?array {
        $question = VoiceNames::question($now = $of->fresh(), $now->finalTranscript);

        return $question === null ? null : [array_column($question['voices'], 'label'), $question['names']];
    };
    $this->knows = fn (array $names) => $this->project->update(['speaker_names' => $names ?: null]);
    $this->room = [['Speaker 1', 'The price is 4,000.'], ['Speaker 2', 'That is too much.']];
    $this->call = [['Me', 'The price is 4,000.'], ['Client', 'That is too much.']];
});

it('puts no name at a voice of the next recording because it has the same number: not in one place that shows names', function () {
    // In the first one Ahmed speaks first and is Speaker 1. In the next one Sara says the first word.
    $first = ($this->recording)($this->room);
    ($this->name)($first, ['Speaker 1' => 'Ahmed', 'Speaker 2' => 'Sara'], true);
    $next = ($this->recording)([['Speaker 1', 'Good morning.'], ['Speaker 2', 'The price is 4,000.']]);
    $text = $next->finalTranscript;
    $lines = ['Speaker 1: Good morning.', 'Speaker 2: The price is 4,000.'];

    expect(($this->names)($next))->toBe([])
        ->and(array_map(fn (array $line): string => "{$line['speaker']}: {$line['text']}", app(TranscriptExporter::class)->lines($text, $next->fresh())))->toBe($lines)
        ->and(WhatsAppMessage::transcriptText($next->fresh(), null))->toBe(implode("\n", $lines));
    foreach (['txt', 'json', 'srt', 'vtt', 'md', 'html'] as $format) {
        $file = (string) $this->get("/api/transcripts/{$text->id}/export?format={$format}")->assertOk()->getContent();
        expect($file)->not->toContain('Ahmed', "the {$format} file")->not->toContain('Sara')->and($format === 'json' ? json_decode($file)->speaker_names : new stdClass)->toEqual(new stdClass);
    }
    // The Library's rows, and the words of one.
    expect($this->getJson('/api/library')->assertOk()->getContent())->toContain('Speaker 2')->and(collect($this->getJson('/api/library')->json('data'))->firstWhere('id', $next->id)['transcript']['preview'])->toContain('Speaker 1: Good morning.');
    // What a connected AI reads, and what ours reads for the notes of the call.
    $library = app(ConnectorLibrary::class);
    expect($library->recording($this->device->user, $this->device->workspace_id, $next->id, null, false))->toContain($lines[1])->not->toContain('Ahmed')->not->toContain('Sara')
        ->and($library->search($this->device->user, $this->device->workspace_id, 'morning', null, 5))->toContain($lines[0])->not->toContain('Ahmed');
    $read = null;
    $this->mock(ClientAi::class)->shouldReceive('callNotes')->andReturnUsing(function (string $project, array $brief, array $said) use (&$read): never {
        $read = $said;
        throw new RuntimeException('Enough.');
    });
    app(CredentialVault::class)->put('anthropic', 'api_key', 'sk-ant-test-1234567890');
    app(ClientWorkspace::class)->makeNotes($next->fresh());
    expect(array_column($read ?? [], 'speaker'))->toBe(['Speaker 1', 'Speaker 2']);

    // Somebody with a link, and a teammate with a copy of it.
    $link = $this->postJson("/api/sessions/{$next->id}/shares", ['expires_in' => 86_400])->assertCreated()->json('url');
    $receiver = User::factory()->create(['email' => 'receiver@example.test']);
    [, $theirs] = $this->enroll($receiver);
    $this->postJson("/api/sessions/{$next->id}/send", ['to' => [$receiver->email]])->assertCreated();
    $sent = $this->asToken($theirs)->getJson('/api/shared-with-me')->assertOk();
    $copy = CaptureSession::query()->withoutGlobalScopes()->findOrFail($this->postJson("/api/shared-with-me/{$sent->json('data.0.id')}/save")->assertCreated()->json('session_id'));
    expect($sent->getContent())->not->toContain('Ahmed')->and($copy->speaker_names)->toBeNull()->and(($this->names)($copy))->toBe([]);
    $this->app['auth']->forgetGuards();
    $page = (string) $this->withHeaders(['Authorization' => ''])->get((string) parse_url($link, PHP_URL_PATH))->assertOk()->getContent();
    expect($page)->toContain('Speaker 2')->toContain('The price is 4,000.')->not->toContain('Ahmed')->not->toContain('Sara');

    // In the recording where somebody gave them they stand as before.
    $this->asToken($this->token);
    expect(($this->names)($first))->toBe(['Speaker 1' => 'Ahmed', 'Speaker 2' => 'Sara']);
});

it('asks who is who there, once, with the names that the project knows', function () {
    ($this->name)(($this->recording)($this->room), ['Speaker 1' => 'Ahmed', 'Speaker 2' => 'Sara'], true);
    $next = ($this->recording)([['Speaker 1', 'Good morning.'], ['Speaker 2', 'The price is 4,000.']]);
    expect(($this->asks)($next))->toBe([['Speaker 1', 'Speaker 2'], ['Ahmed', 'Sara']]);

    ($this->name)($next, ['Speaker 2' => 'Ahmed']);
    expect(($this->asks)($next))->toBe([['Speaker 1'], ['Ahmed', 'Sara']]);
    ($this->name)($next, ['Speaker 1' => 'Sara']);
    expect(($this->asks)($next))->toBeNull()->and(($this->names)($next))->toEqual(['Speaker 1' => 'Sara', 'Speaker 2' => 'Ahmed']);
});

it('asks nobody whose project knows no name, or only the person\'s own', function (array $known) {
    ($this->knows)($known);

    expect(($this->asks)(($this->recording)($this->room)))->toBeNull()->and(($this->asks)(($this->recording)($this->call)))->toBeNull();
    $loose = ($this->recording)($this->room, ['client_id' => null]);
    expect(($this->asks)($loose))->toBeNull();
})->with(['none' => [[]], 'the person\'s own' => [['Me' => 'Sam']]]);

it('does not ask about the other side of a call when the project only knows who spoke in a room', function () {
    ($this->knows)(['Speaker 1' => 'Ahmed']);

    expect(($this->asks)(($this->recording)($this->call)))->toBeNull()->and(($this->asks)(($this->recording)($this->room)))->toBe([['Speaker 1', 'Speaker 2'], ['Ahmed']]);
});

it('is not sure of one voice that was told apart and one known name either: one press', function () {
    ($this->knows)(['Speaker 1' => 'Ahmed']);
    $note = ($this->recording)([['Speaker 1', 'Buy milk.']]);

    expect(($this->names)($note))->toBe([])->and(($this->asks)($note))->toBe([['Speaker 1'], ['Ahmed']]);
});

/*
 * Every recording as it is really sent and stored, with the labels that an engine gives it: each of two tracks has its own, one
 * track says "Speaker" on every line, and only where the voices were told apart they are counted.
 */
describe('as the apps, the website and a link send it', function () {
    beforeEach(function () {
        ($this->knows)(['Me' => 'Sam', 'Client' => 'Jane', 'Speaker' => 'Ahmed', 'Speaker 1' => 'Sara']);
        $this->heard = function (CaptureSession $of): CaptureSession {
            $tracks = (int) $of->recordings()->max('channels');
            $labels = $of->recording_mode === CaptureSession::MODE_IN_PERSON ? ['Speaker 1', 'Speaker 2'] : [TranscriptNormalizer::speakerFor(1, $tracks), TranscriptNormalizer::speakerFor($tracks, $tracks)];
            ($this->version)($of, [[$labels[0], 'The price is 4,000.'], [$labels[1], 'That is too much.']], TranscriptKind::Final, 'assemblyai');

            return $of->fresh();
        };
        $this->sent = fn (array $body, int $tracks): CaptureSession => ($this->heard)(CaptureSession::query()->findOrFail(
            $this->createSession(random_bytes(2000), ['client_id' => $this->project->id, ...$body], ['channels' => $tracks])->assertCreated()->json('session.id')));
        $this->imported = ['source_app' => 'voice_note', 'skip_duplicate' => true, 'title' => 'Meeting.wav'];
        $file = ['name' => 'Meeting.wav', 'size' => 2000, 'sha256' => hash('sha256', 'Meeting'), 'type' => 'audio/wav'];
        $this->uploaded = fn (): CaptureSession => ($this->heard)(app(ConsoleUploads::class)->start($this->device->user, $this->device->workspace_id, [...$file, 'client_id' => $this->project->id], 1000)['recording']->captureSession);
        $this->throughLink = function () use ($file): CaptureSession {
            $link = $this->postJson('/api/request-links', ['client_id' => $this->project->id])->assertCreated()->json('data.url');
            $this->postJson(parse_url($link, PHP_URL_PATH).'/files', $file)->assertCreated();

            return ($this->heard)(CaptureSession::query()->withoutGlobalScopes()->where('origin', CaptureSession::ORIGIN_REQUESTED)->sole());
        };
        /** The same one as somebody has it whom it was sent to, filed in a project of theirs that knows the same names. */
        $this->copyOf = function (CaptureSession $of): CaptureSession {
            $receiver = User::factory()->create(['email' => 'receiver@example.test']);
            [, $theirs] = $this->enroll($receiver);
            $this->postJson("/api/sessions/{$of->id}/send", ['to' => [$receiver->email]])->assertCreated();
            $sent = $this->asToken($theirs)->getJson('/api/shared-with-me')->assertOk()->json('data.0.id');
            $copy = CaptureSession::query()->withoutGlobalScopes()->findOrFail($this->postJson("/api/shared-with-me/{$sent}/save")->assertCreated()->json('session_id'));
            $copy->update(['client_id' => Client::factory()->create(['user_id' => $receiver->id, 'workspace_id' => $copy->workspace_id, 'speaker_names' => $this->project->speaker_names])->id]);

            return $copy->fresh();
        };
    });

    it('puts no name on a file and asks nobody: one press would put it at the words of two people', function (Closure $sends, array $labels) {
        $file = $sends->call($this);
        expect(array_column($file->finalTranscript->segments, 'speaker'))->toBe($labels)->and($file->origin)->not->toBeNull()
            ->and(($this->names)($file))->toBe([])->and(($this->asks)($file))->toBeNull();

        // Nor on a copy of it, which does not say any more where it came from.
        $copy = ($this->copyOf)($file);
        expect($copy->origin)->toBe(CaptureSession::ORIGIN_SAVED)->and(($this->names)($copy))->toBe([])->and(($this->asks)($copy))->toBeNull();
    })->with([
        'an import of the computer or the phone' => [fn () => ($this->sent)($this->imported, 1), ['Speaker', 'Speaker']],
        'an import with two tracks, whose left one is nobody\'s own microphone' => [fn () => ($this->sent)($this->imported, 2), ['Me', 'Client']],
        'a call that the phone\'s own app recorded' => [fn () => ($this->sent)(['source_app' => 'phone_call', 'skip_duplicate' => true, 'caller' => ['number' => '+92 300 1234567', 'source' => 'phone']], 1), ['Speaker', 'Speaker']],
        'a file uploaded on the website' => [fn () => ($this->uploaded)(), ['Speaker', 'Speaker']],
        'a file that came through a link' => [fn () => ($this->throughLink)(), ['Speaker', 'Speaker']],
    ]);

    it('asks about its voices once an engine has told them apart', function () {
        $file = ($this->sent)($this->imported, 1);
        $better = ($this->version)($file, [['Speaker 1', 'The price is 4,000.'], ['Speaker 2', 'That is too much.']]);
        expect(app(Retranscriber::class)->choose($better))->toBeTrue()
            ->and(($this->asks)($file))->toBe([['Speaker 1', 'Speaker 2'], ['Jane', 'Ahmed', 'Sara', 'Sam']]);
    });

    it('asks nobody about a recording of their own either where nobody told the voices apart', function (array $body) {
        expect(($this->asks)(($this->sent)($body, 1)))->toBeNull();
    })->with(['a voice note' => [['source_app' => 'voice_note']], 'a phone call on one track' => [['source_app' => 'phone_call']]]);

    it('has the person\'s own name in their own call, and asks about the other side and about the voices of a room', function () {
        $call = ($this->sent)(['source_app' => 'google_meet', 'caller' => ['name' => 'Weekly sync', 'source' => 'window_title']], 2);
        expect(($this->names)($call))->toBe(['Me' => 'Sam'])->and(($this->asks)($call))->toBe([['Client'], ['Jane', 'Ahmed', 'Sara']]);

        $room = ($this->sent)(['source_app' => 'other', 'recording_mode' => 'in_person'], 1);
        expect(($this->asks)($room))->toBe([['Speaker 1', 'Speaker 2'], ['Jane', 'Ahmed', 'Sara', 'Sam']]);
    });
});

describe('a call, which has the person\'s own microphone and the other side', function () {
    beforeEach(fn () => ($this->knows)(['Me' => 'Sam', 'Client' => 'Jane']));

    it('has the person\'s own name by itself, and nobody\'s at the other side when the call does not say who it is', function (?array $caller) {
        $call = ($this->recording)($this->call);
        app(CallerMatcher::class)->apply($call, $caller);

        expect(($this->names)($call->fresh()))->toBe(['Me' => 'Sam'])
            // It is asked about once, and the answer is somebody else than the person who recorded it.
            ->and(($this->asks)($call))->toBe([['Client'], ['Jane']]);
        expect(($this->name)($call, ['Client' => 'Jane']))->toEqual(['Me' => 'Sam', 'Client' => 'Jane'])->and(($this->asks)($call))->toBeNull();
    })->with([
        'nothing is known' => [null],
        'a number that nobody knows' => [['number' => '+92 300 1234567', 'source' => 'phone']],
        'the title of a meeting' => [['name' => 'Weekly sync', 'source' => 'window_title']],
        'an entry of the calendar with the same name' => [['name' => 'Jane', 'source' => 'calendar']],
    ]);

    it('has the name of one known person by itself, as before: the call says who it is', function (array $caller, string $name) {
        $this->project->contacts()->create(['name' => 'Omar Khan', 'phone' => '+92 300 7654321']);
        $call = ($this->recording)($this->call);
        app(CallerMatcher::class)->apply($call, $caller);

        expect(($this->names)($call->fresh()))->toEqual(['Me' => 'Sam', 'Client' => $name])->and(($this->asks)($call))->toBeNull();
    })->with([
        'from the phone\'s contacts' => [['name' => 'Bilal', 'number' => '+92 300 1112223', 'source' => 'contacts'], 'Bilal'],
        'from WhatsApp' => [['name' => 'Bilal', 'source' => 'whatsapp_notification'], 'Bilal'],
        'a number of the project\'s contact' => [['number' => '0300 7654321', 'source' => 'phone'], 'Omar Khan'],
    ]);

    it('keeps the name that a person gave, and loses it only when somebody takes it away', function () {
        $call = ($this->recording)($this->call, ['speaker_names' => ['Client' => 'Omar']]);
        expect(($this->names)($call))->toEqual(['Me' => 'Sam', 'Client' => 'Omar'])->and(($this->asks)($call))->toBeNull();

        expect(($this->name)($call, ['Client' => '']))->toBe(['Me' => 'Sam'])->and($call->fresh()->speaker_names)->toBeNull();
    });

    it('does not put the person\'s own name at a microphone that was somebody else\'s', function (string $origin, array $names) {
        expect(($this->names)(($this->recording)($this->call, ['origin' => $origin])))->toBe($names);
    })->with([
        'a teammate\'s copy' => [CaptureSession::ORIGIN_SAVED, []],
        'a file that came through a link' => [CaptureSession::ORIGIN_REQUESTED, []],
        'a file of their own, where nobody knows who speaks on which track' => [CaptureSession::ORIGIN_IMPORTED, []],
    ]);

    it('never takes the name of somebody else\'s microphone for the person\'s own, and knows them as another person', function (string $origin) {
        $theirs = ($this->recording)($this->call, ['origin' => $origin, 'speaker_names' => ['Me' => 'Bilal']]);
        ($this->name)($theirs, ['Client' => 'Omar'], true);

        expect(($this->names)(($this->recording)($this->call)))->toBe(['Me' => 'Sam'])->and(($this->asks)(($this->recording)($this->call))[1])->toEqualCanonicalizing(['Omar', 'Jane', 'Bilal']);
        ($this->name)($theirs, ['Me' => ''], true);
        expect(($this->names)(($this->recording)($this->call)))->toBe(['Me' => 'Sam']);
    })->with([CaptureSession::ORIGIN_SAVED, CaptureSession::ORIGIN_REQUESTED, CaptureSession::ORIGIN_IMPORTED]);

    it('goes to a teammate with the name of the one who sends it', function () {
        $call = ($this->recording)($this->call);
        $receiver = User::factory()->create(['email' => 'receiver@example.test']);
        [, $theirs] = $this->enroll($receiver);
        $this->postJson("/api/sessions/{$call->id}/send", ['to' => [$receiver->email]])->assertCreated();
        $sent = $this->asToken($theirs)->getJson('/api/shared-with-me')->assertOk()->json('data.0.id');
        $copy = CaptureSession::query()->withoutGlobalScopes()->findOrFail($this->postJson("/api/shared-with-me/{$sent}/save")->assertCreated()->json('session_id'));

        expect($copy->speaker_names)->toBe(['Me' => 'Sam']);
    });

    it('offers the person\'s own name last, and only where they can be one of the voices', function () {
        expect(($this->asks)(($this->recording)($this->room)))->toBe([['Speaker 1', 'Speaker 2'], ['Jane', 'Sam']])
            ->and(($this->asks)(($this->recording)($this->call)))->toBe([['Client'], ['Jane']]);

        // Also when they were "Speaker 1" in a voice note of their own.
        ($this->knows)(['Me' => 'Sam', 'Speaker 1' => 'Sam', 'Client' => 'Jane']);
        expect(($this->asks)(($this->recording)($this->room))[1])->toBe(['Jane', 'Sam'])->and(($this->asks)(($this->recording)($this->call))[1])->toBe(['Jane']);
        ($this->knows)(['Me' => 'Sam', 'Speaker 1' => 'Sam']);
        expect(($this->asks)(($this->recording)([['Speaker 1', 'Buy milk.']])))->toBe([['Speaker 1'], ['Sam']]);
    });
});

describe('the people of a project', function () {
    it('are all remembered: two who were both Speaker 1 in two recordings do not take each other\'s place', function () {
        ($this->name)(($this->recording)($this->room), ['Speaker 1' => 'Ahmed'], true);
        ($this->name)(($this->recording)($this->room), ['Speaker 1' => 'Sara'], true);
        ($this->name)(($this->recording)($this->call), ['Client' => 'Jane'], true);
        ($this->name)(($this->recording)($this->call), ['Client' => 'Omar'], true);
        ($this->name)(($this->recording)($this->room), ['Speaker 1' => 'Ahmed'], true); // he was known already

        $asks = ($this->asks)(($this->recording)($this->room))[1];
        expect($asks)->toHaveCount(4)->toEqualCanonicalizing(['Ahmed', 'Sara', 'Jane', 'Omar'])
            // The newest at each place stands where it stood until now, for everybody who reads the list.
            ->and($this->project->fresh()->speaker_names)->toMatchArray(['Speaker 1' => 'Ahmed', 'Client' => 'Omar']);
    });

    it('have the name as it was corrected, and not the mistake too', function (bool $isImproved) {
        // Somebody of that name in another project is nobody here.
        ($this->recording)($this->room, ['client_id' => Client::factory()->create(['user_id' => $this->device->user_id])->id, 'speaker_names' => ['Speaker 1' => 'Ahmd']]);
        $first = ($this->recording)($this->room);
        ($this->name)($first, ['Speaker 1' => 'Ahmd'], true);
        if ($isImproved) {
            // The mistake stands in the version of before too, and was chosen again.
            app(Retranscriber::class)->choose(($this->version)($first, $this->room));
            ($this->name)($first, ['Speaker 1' => 'Ahmd'], true);
        }
        ($this->name)($first, ['Speaker 1' => 'Ahmed'], true);

        expect(($this->asks)(($this->recording)($this->room))[1])->toBe(['Ahmed']);
    })->with(['at once' => false, 'in another version of the text' => true]);

    it('are not forgotten because a field was left empty, only when somebody takes the name away', function () {
        ($this->name)(($this->recording)($this->room), ['Speaker 1' => 'Ahmed', 'Speaker 2' => 'Sara'], true);
        $next = ($this->recording)($this->room);

        ($this->name)($next, ['Speaker 1' => 'Omar', 'Speaker 2' => ''], true);
        expect(($this->asks)(($this->recording)($this->room))[1])->toEqualCanonicalizing(['Ahmed', 'Sara', 'Omar']);

        ($this->name)($next, ['Speaker 1' => ''], true);
        expect(($this->asks)(($this->recording)($this->room))[1])->toEqualCanonicalizing(['Ahmed', 'Sara']);
    });

    it('are not forgotten because one of them was chosen by mistake and corrected: another recording has them', function (array $correction, array $left, bool $isImproved) {
        $first = ($this->recording)($this->room);
        ($this->name)($first, ['Speaker 1' => 'Ahmed'], true);
        if ($isImproved) {
            // His name waits in the version of before, and the one that is shown has none.
            app(Retranscriber::class)->choose(($this->version)($first, [['Speaker 2', 'The price is 4,000.'], ['Speaker 1', 'That is too much.']]));
            expect($first->fresh()->speaker_names)->toBeNull();
        }
        $next = ($this->recording)($this->room);
        ($this->name)($next, ['Speaker 1' => 'Ahmed']);

        ($this->name)($next, $correction, true);
        expect(($this->asks)(($this->recording)($this->room))[1])->toEqualCanonicalizing($left);
    })->with([
        'another name' => [['Speaker 1' => 'Sara'], ['Ahmed', 'Sara'], false],
        'another name, and his recording has another version by now' => [['Speaker 1' => 'Sara'], ['Ahmed', 'Sara'], true],
        'no name' => [['Speaker 1' => ''], ['Ahmed'], false],
    ]);

    it('are not forgotten because the name of somebody else was taken away at the same place', function () {
        ($this->name)(($this->recording)($this->call), ['Client' => 'Jane'], true);
        $omar = ($this->recording)($this->call);
        app(CallerMatcher::class)->apply($omar, ['name' => 'Omar', 'source' => 'contacts']);

        ($this->name)($omar->fresh(), ['Client' => ''], true);
        expect($this->project->fresh()->speaker_names)->toBe(['Client' => 'Jane'])->and($omar->fresh()->speaker_names)->toBeNull();
    });

    it('stay when two voices of one recording change their names, or one of two that are the same person', function () {
        $room = ($this->recording)($this->room);
        ($this->name)($room, ['Speaker 1' => 'Sara', 'Speaker 2' => 'Ahmed'], true);
        ($this->name)($room, ['Speaker 1' => 'Ahmed', 'Speaker 2' => 'Sara'], true);
        expect(($this->asks)(($this->recording)($this->room))[1])->toEqualCanonicalizing(['Ahmed', 'Sara']);

        ($this->name)($room, ['Speaker 2' => 'Ahmed'], true); // both are his lines
        ($this->name)($room, ['Speaker 2' => 'Omar'], true);
        expect(($this->asks)(($this->recording)($this->room))[1])->toEqualCanonicalizing(['Ahmed', 'Omar']);
    });

    it('do not get an old name of the person, or an old one of the other side, back from an old recording', function (array $sent) {
        ($this->knows)(['Me' => 'Samuel', 'Client' => 'Jane']);
        $old = ($this->recording)([...$this->call, ['Speaker 1', 'Hello.']], ['speaker_names' => ['Me' => 'Sam', 'Client' => 'Omar']]);

        ($this->name)($old, $sent, true);

        // Everybody who stands there is known, and nobody takes a place from a name that was not touched.
        expect($this->project->fresh()->speaker_names)->toEqual(['Me' => 'Samuel', 'Client' => 'Jane', 'Speaker 1' => 'Lina', 'Omar' => 'Omar'])
            ->and(($this->names)(($this->recording)($this->call)))->toBe(['Me' => 'Samuel']);
    })->with(['an app sends what was typed' => [['Speaker 1' => 'Lina']], 'a page sends every field' => [['Me' => 'Sam', 'Client' => 'Omar', 'Speaker 1' => 'Lina']]]);

    it('do not get it back either when a name was only taken away there', function () {
        ($this->knows)(['Me' => 'Samuel', 'Client' => 'Jane']);
        $old = ($this->recording)($this->call, ['speaker_names' => ['Me' => 'Sam', 'Client' => 'Omar']]);

        ($this->name)($old, ['Client' => ''], true);
        expect($this->project->fresh()->speaker_names)->toBe(['Me' => 'Samuel', 'Client' => 'Jane']);
    });

    it('take their places when nothing but the box was ticked: then these names were meant, also the person\'s own', function (array $known) {
        $call = ($this->recording)($this->call);
        ($this->name)($call, ['Me' => 'Sm', 'Client' => 'Jane'], true);
        ($this->name)($call, ['Me' => 'Sam', 'Client' => 'Omar']); // corrected without the box: the project does not know it
        expect(($this->names)(($this->recording)($this->call)))->toBe(['Me' => 'Sm']);
        $known === [] ?: ($this->knows)($known);

        ($this->name)($call, ['Me' => 'Sam', 'Client' => 'Omar'], true); // what the apps and the page send then

        expect($this->project->fresh()->speaker_names)->toMatchArray(['Me' => 'Sam', 'Client' => 'Omar'])->and(($this->names)(($this->recording)($this->call)))->toBe(['Me' => 'Sam'])
            // Jane may be somebody from a recording that is gone: she is not forgotten for it.
            ->and(($this->asks)(($this->recording)($this->call))[1])->toBe(['Omar', 'Jane']);
    })->with(['a slip of this recording' => [[]], 'names from another one' => [['Me' => 'Samuel', 'Client' => 'Jane']]]);

    it('are all that stand in the recording, as the box says, also a name that was given before without it', function () {
        $room = ($this->recording)($this->room);
        ($this->name)($room, ['Speaker 1' => 'Ahmed']);
        expect($this->project->fresh()->speaker_names)->toBeNull();

        ($this->name)($room, ['Speaker 2' => 'Sara'], true);
        expect(($this->asks)(($this->recording)($this->room))[1])->toEqualCanonicalizing(['Ahmed', 'Sara']);
    });

    it('are only those with a name: an older server that was put back can leave a label without one', function () {
        ($this->knows)(['Me' => null, 'Client' => '', 'Speaker 1' => null, 'Speaker 2' => 'Ahmed', 'Speaker 3' => 7]);
        $room = ($this->recording)($this->room);
        expect(($this->names)($room))->toBe([])->and(($this->asks)($room))->toBe([['Speaker 1', 'Speaker 2'], ['Ahmed']])->and(($this->asks)(($this->recording)($this->call)))->toBeNull();

        // Nor does it stop anybody who gives a name or leaves a field empty, and it is gone with the first one that is kept.
        expect(($this->name)($room, ['Speaker 1' => 'Sara', 'Speaker 2' => ''], true))->toBe(['Speaker 1' => 'Sara'])
            ->and($this->project->fresh()->speaker_names)->toEqual(['Speaker 1' => 'Sara', 'Speaker 2' => 'Ahmed']);
    });

    it('are names, never the label of a voice', function () {
        ($this->name)(($this->recording)($this->room), ['Speaker 1' => 'Me', 'Speaker 2' => 'Speaker 1'], true);
        ($this->name)(($this->recording)($this->room), ['Speaker 1' => 'Ahmed', 'Speaker 2' => 'Sara'], true);

        expect(($this->asks)(($this->recording)($this->room))[1])->toBe(['Ahmed', 'Sara'])->and(($this->names)(($this->recording)($this->call)))->toBe([]);
    });

    it('are not more than somebody can look over, the newest first', function () {
        for ($i = 1; $i <= 15; $i++) {
            ($this->name)(($this->recording)($this->room), ['Speaker 1' => "Person {$i}"], true);
        }
        $names = ($this->asks)(($this->recording)($this->room))[1];

        expect($names)->toHaveCount(12)->and(array_slice($names, 0, 3))->toBe(['Person 15', 'Person 14', 'Person 13']);

        // And the project does not grow for ever: the newest has its place, the one it takes it from is not kept any more.
        $many = array_map(fn (int $i): string => "Somebody {$i}", range(1, 59));
        ($this->knows)(['Speaker 1' => 'Person 15', ...array_combine($many, $many)]);
        ($this->name)(($this->recording)($this->room), ['Speaker 1' => 'Ahmed'], true);
        expect($this->project->fresh()->speaker_names)->toHaveCount(60)->toMatchArray(['Speaker 1' => 'Ahmed', 'Somebody 1' => 'Somebody 1']);
    });

    it('are without the person who recorded it once they take their own name away', function (string $typed) {
        ($this->knows)(['Me' => 'Sam', 'Client' => 'Jane']);
        $call = ($this->recording)($this->call);

        expect(($this->name)($call, ['Me' => $typed], true))->toBe([])->and($this->project->fresh()->speaker_names)->toBe(['Client' => 'Jane']);
        ($this->name)($call, ['Me' => 'Samuel'], true);
        ($this->name)($call, ['Me' => 'Sam'], true);
        expect($this->project->fresh()->speaker_names)->toEqual(['Client' => 'Jane', 'Me' => 'Sam']);
    })->with(['an empty field' => '', 'the label itself' => 'Me']);

    it('do not lose the person\'s own name, or the one of the other side, when it was chosen for a voice by mistake', function (string $name) {
        ($this->knows)(['Me' => 'Sam', 'Client' => 'Jane']);
        $room = ($this->recording)($this->room);
        ($this->name)($room, ['Speaker 1' => $name], true);
        ($this->name)($room, ['Speaker 1' => 'Ahmed'], true);

        expect($this->project->fresh()->speaker_names)->toEqual(['Me' => 'Sam', 'Client' => 'Jane', 'Speaker 1' => 'Ahmed'])->and(($this->names)(($this->recording)($this->call)))->toBe(['Me' => 'Sam']);
    })->with(['Sam', 'Jane']);
});

describe('another version of a text in such a project', function () {
    beforeEach(function () {
        ($this->knows)(['Speaker 1' => 'Ahmed']);
        $this->next = ($this->recording)($this->room);
        $this->improve = function (array $lines): Transcript {
            $better = ($this->version)($this->next, $lines);
            expect(app(Retranscriber::class)->choose($better))->toBeTrue();
            app(TranscriptImprover::class)->keepReplaced($this->next->fresh());

            return $better;
        };
    });

    it('takes no name along that only the project knew, and asks as before', function () {
        ($this->improve)([['Speaker 2', 'The price is 4,000.'], ['Speaker 1', 'That is too much.']]);

        expect($this->next->fresh()->speaker_names)->toBeNull()->and(($this->names)($this->next))->toBe([])->and(($this->asks)($this->next))->toBe([['Speaker 2', 'Speaker 1'], ['Ahmed']]);
    });

    it('does not take it along either when there is one voice before and one now', function () {
        $this->next->finalTranscript->update(['segments' => [['channel' => 1, 'speaker' => 'Speaker 1', 'start_ms' => 0, 'end_ms' => 900, 'text' => 'Buy milk.']]]);
        ($this->improve)([['Speaker 1', 'Buy milk today.']]);

        expect(($this->names)($this->next))->toBe([])->and(($this->asks)($this->next))->toBe([['Speaker 1'], ['Ahmed']]);
    });

    it('is another question, also when a name was only taken away in the one before', function () {
        ($this->name)($this->next, ['Speaker 1' => 'Ahmd']);
        ($this->name)($this->next, ['Speaker 1' => '']);
        expect(($this->asks)($this->next))->toBe([['Speaker 2'], ['Ahmed']]);

        ($this->improve)([['Speaker 2', 'The price is 4,000.'], ['Speaker 1', 'That is too much.']]);
        expect(($this->names)($this->next))->toBe([])->and(($this->asks)($this->next))->toBe([['Speaker 2', 'Speaker 1'], ['Ahmed']]);
    });

    it('is not asked about when it does not tell two voices apart that had names, also in a voice note', function () {
        ($this->knows)(['Speaker' => 'Sam']);
        $this->next->update(['source_app' => SourceApp::VoiceNote]);
        ($this->name)($this->next, ['Speaker 1' => 'Sara', 'Speaker 2' => 'Omar']);
        ($this->improve)([['Speaker', 'The price is 4,000.'], ['Speaker', 'That is too much.']]);

        expect(($this->names)($this->next))->toBe([])->and(($this->asks)($this->next))->toBeNull();
    });

    it('offers the names of this recording first, then those of the project', function () {
        ($this->name)($this->next, ['Speaker 1' => 'Sara', 'Speaker 2' => 'Omar']);
        ($this->improve)([['Speaker 2', 'The price is 4,000.'], ['Speaker 1', 'That is too much.']]);

        expect(($this->asks)($this->next))->toBe([['Speaker 2', 'Speaker 1'], ['Sara', 'Omar', 'Ahmed']]);
    });
});

it('leaves in a recording what was saved in it, whoever gave the name', function () {
    ($this->knows)(['Speaker 1' => 'Ahmed']);
    $old = ($this->recording)($this->room, ['speaker_names' => ['Speaker 1' => 'Ahmed']]);

    expect(($this->names)($old))->toBe(['Speaker 1' => 'Ahmed'])->and(($this->asks)($old))->toBe([['Speaker 2'], ['Ahmed']]);
});
