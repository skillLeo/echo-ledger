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
use App\Services\CredentialVault;
use App\Services\Retranscriber;
use App\Services\Sharing\WhatsAppMessage;
use App\Services\TranscriptExporter;
use App\Services\TranscriptImprover;
use App\Services\VoiceNames;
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

it('is not sure of one voice and one known name either: one press', function (string $voice) {
    ($this->knows)([$voice => 'Ahmed']);
    $note = ($this->recording)([[$voice, 'Buy milk.']], ['source_app' => SourceApp::VoiceNote]);

    expect(($this->names)($note))->toBe([])->and(($this->asks)($note))->toBe([[$voice], ['Ahmed']]);
})->with(['Speaker', 'Speaker 1']);

it('does not ask who speaks where nobody told the voices apart: one name would stand at everybody\'s words', function (SourceApp $app, ?string $origin) {
    ($this->knows)(['Me' => 'Sam', 'Client' => 'Jane', 'Speaker' => 'Ahmed', 'Speaker 1' => 'Sara']);
    $both = ($this->recording)([['Speaker', 'The price is 4,000.'], ['Speaker', 'That is too much.']], ['source_app' => $app, 'origin' => $origin]);

    expect(($this->names)($both))->toBe($origin === CaptureSession::ORIGIN_REQUESTED ? [] : ['Me' => 'Sam'])->and(($this->asks)($both))->toBeNull();
})->with([
    'a phone call on one track' => [SourceApp::PhoneCall, null],
    'a file that was imported' => [SourceApp::Other, CaptureSession::ORIGIN_IMPORTED],
    'a file that came through a link' => [SourceApp::Other, CaptureSession::ORIGIN_REQUESTED],
]);

it('asks about a voice note only when the project remembers who spoke in one', function () {
    $note = ($this->recording)([['Speaker', 'Buy milk.']], ['source_app' => SourceApp::VoiceNote]);
    ($this->knows)(['Me' => 'Sam', 'Client' => 'Jane', 'Speaker 1' => 'Sara']);
    expect(($this->asks)($note))->toBeNull();

    ($this->knows)(['Me' => 'Sam', 'Client' => 'Jane', 'Speaker' => 'Sam']);
    expect(($this->asks)($note))->toBe([['Speaker'], ['Jane', 'Sam']]);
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
        'a file of their own' => [CaptureSession::ORIGIN_IMPORTED, ['Me' => 'Sam']],
    ]);

    it('never takes the name of somebody else\'s microphone for the person\'s own, and knows them as another person', function (string $origin) {
        $theirs = ($this->recording)($this->call, ['origin' => $origin, 'speaker_names' => ['Me' => 'Bilal']]);
        ($this->name)($theirs, ['Client' => 'Omar'], true);

        expect(($this->names)(($this->recording)($this->call)))->toBe(['Me' => 'Sam'])->and(($this->asks)(($this->recording)($this->call))[1])->toEqualCanonicalizing(['Omar', 'Jane', 'Bilal']);
        ($this->name)($theirs, ['Me' => ''], true);
        expect(($this->names)(($this->recording)($this->call)))->toBe(['Me' => 'Sam']);
    })->with([CaptureSession::ORIGIN_SAVED, CaptureSession::ORIGIN_REQUESTED]);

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

    it('have the name as it was corrected, and not the mistake too', function () {
        $first = ($this->recording)($this->room);
        ($this->name)($first, ['Speaker 1' => 'Ahmd'], true);
        ($this->name)($first, ['Speaker 1' => 'Ahmed'], true);

        expect(($this->asks)(($this->recording)($this->room))[1])->toBe(['Ahmed']);
    });

    it('are not forgotten because a field was left empty, only when somebody takes the name away', function () {
        ($this->name)(($this->recording)($this->room), ['Speaker 1' => 'Ahmed', 'Speaker 2' => 'Sara'], true);
        $next = ($this->recording)($this->room);

        ($this->name)($next, ['Speaker 1' => 'Omar', 'Speaker 2' => ''], true);
        expect(($this->asks)(($this->recording)($this->room))[1])->toEqualCanonicalizing(['Ahmed', 'Sara', 'Omar']);

        ($this->name)($next, ['Speaker 1' => ''], true);
        expect(($this->asks)(($this->recording)($this->room))[1])->toEqualCanonicalizing(['Ahmed', 'Sara']);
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

    it('are without the person who recorded it once they take their own name away', function () {
        ($this->knows)(['Me' => 'Sam', 'Client' => 'Jane']);
        $call = ($this->recording)($this->call);

        expect(($this->name)($call, ['Me' => ''], true))->toBe([])->and($this->project->fresh()->speaker_names)->toBe(['Client' => 'Jane']);
        ($this->name)($call, ['Me' => 'Samuel'], true);
        ($this->name)($call, ['Me' => 'Sam'], true);
        expect($this->project->fresh()->speaker_names)->toEqual(['Client' => 'Jane', 'Me' => 'Sam']);
    });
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
