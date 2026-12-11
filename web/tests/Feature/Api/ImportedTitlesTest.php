<?php

declare(strict_types=1);

use App\Enums\TranscriptKind;
use App\Enums\TranscriptStatus;
use App\Filament\Support\V2RecordingRow;
use App\Http\Resources\LibraryItemResource;
use App\Models\CaptureSession;
use App\Models\RequestLink;
use App\Models\Transcript;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Sharing\Teammates;
use App\Services\Titles\AutoTitles;
use App\Services\Titles\ImportedFileNames;
use App\Services\Titles\TitleWriter;
use App\Services\TranscriptStore;
use App\Services\Views\TranscriptViews;
use App\Services\Workspaces\Workspaces;
use App\Stt\Data\NormalizedTranscript;
use App\Stt\Data\Segment;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Feature\Api\Support\Fixtures;
use Tests\Feature\Api\Support\InteractsWithDeviceApi;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

uses(InteractsWithDeviceApi::class);

/*
 * LIST-07: an imported file gets the automatic title like a recording (its file name is not a title anybody chose), and
 * the file name stays in `file_name` for Details. The Library's snippet says who spoke by name, and nobody when one did.
 */

beforeEach(function () {
    [$this->device, $this->token] = $this->enroll(platform: 'android');
    $this->asToken($this->token);
    // No key for the title writer: the title is the transcript's first words.
    app()->instance(TitleWriter::class, new class implements TitleWriter
    {
        public function title(string $transcript, string $language, bool $roman = false): array
        {
            throw new RuntimeException('not asked without a key');
        }
    });
});

/** Completes [$session]'s final transcript with one line per [speaker, words]. */
function importedTranscript(CaptureSession $session, array $lines): CaptureSession
{
    $transcript = $session->transcripts()->create(['kind' => TranscriptKind::Final, 'provider' => 'groq', 'status' => TranscriptStatus::Processing, 'language' => 'en']);
    $segments = [];
    $at = 0;
    foreach ($lines as [$speaker, $words]) {
        $segments[] = new Segment($speaker === 'Client' ? 2 : 1, $speaker, $at, $at + 2000, $words);
        $at += 2000;
    }
    $text = implode("\n", array_map(fn (array $l): string => $l[0].': '.$l[1], $lines));
    app(TranscriptStore::class)->complete($transcript, new NormalizedTranscript($text, $segments, 'en'));

    return $session->refresh();
}

const WHATSAPP_VIDEO = 'WhatsApp Video 2026-12-02 at 12.07.41 (1)';

it('gives an imported file the automatic title, and keeps its file name for Details', function () {
    $id = (string) $this->createSession(Fixtures::audio(3100), ['skip_duplicate' => true, 'source_app' => 'voice_note', 'title' => WHATSAPP_VIDEO])
        ->assertCreated()->json('session.id');
    $this->getJson("/api/sessions/{$id}")->assertOk()
        ->assertJsonPath('title', WHATSAPP_VIDEO)->assertJsonPath('title_source', 'app')->assertJsonPath('file_name', WHATSAPP_VIDEO);

    $session = CaptureSession::query()->findOrFail($id);
    expect(AutoTitles::wanted($session))->toBeTrue();
    importedTranscript($session, [['Speaker', 'Kal subah das baje meeting hai, report le kar aana please']]);

    $this->getJson("/api/sessions/{$id}")->assertOk()
        ->assertJsonPath('title', 'Kal subah das baje meeting hai, report le')
        ->assertJsonPath('title_auto', true)->assertJsonPath('title_source', 'auto')
        ->assertJsonPath('file_name', WHATSAPP_VIDEO);
    $item = collect($this->getJson('/api/library')->assertOk()->json('data'))->firstWhere('id', $id);
    expect($item['title'])->toBe('Kal subah das baje meeting hai, report le')->and($item['file_name'])->toBe(WHATSAPP_VIDEO);
});

it('keeps a name a person gives an import, even its own file name', function () {
    $id = (string) $this->createSession(Fixtures::audio(3101), ['skip_duplicate' => true, 'source_app' => 'voice_note', 'title' => 'Interview take 2'])
        ->assertCreated()->json('session.id');
    $this->patchJson("/api/sessions/{$id}", ['title' => 'Interview take 2'])->assertOk()->assertJsonPath('data.title_source', 'own');

    $session = importedTranscript(CaptureSession::query()->findOrFail($id), [['Speaker', 'Thanks for coming in today']]);

    expect($session->title)->toBe('Interview take 2')->and($session->title_auto)->toBeFalse()->and($session->file_name)->toBe('Interview take 2');
});

it('has no file name for a recording that was not imported, and keeps its given title', function () {
    $id = (string) $this->createSession(Fixtures::audio(3102), ['source_app' => 'voice_note', 'title' => 'Groceries'])->assertCreated()->json('session.id');
    $session = importedTranscript(CaptureSession::query()->findOrFail($id), [['Speaker', 'Milk, eggs and bread']]);

    expect($session->title)->toBe('Groceries')->and($session->file_name)->toBeNull();
    $this->getJson("/api/sessions/{$id}")->assertOk()->assertJsonPath('file_name', null)->assertJsonPath('title_source', 'own');
});

it('counts a console upload\'s title from its file name as nobody\'s', function () {
    $session = CaptureSession::factory()->create([
        'user_id' => $this->device->user_id, 'device_id' => null, 'origin' => CaptureSession::ORIGIN_IMPORTED,
        'title' => 'Client call 2026-10-30', 'file_name' => 'Client_call 2026-10-30.wav',
    ]);

    expect($session->titleSource())->toBe('app')->and(AutoTitles::wanted($session))->toBeTrue();
    $session->forceFill(['title_by_person' => true])->save();
    expect($session->refresh()->titleSource())->toBe('own')->and(AutoTitles::wanted($session))->toBeFalse();
});

it('starts the snippet with no speaker when one spoke, and with their names when more did', function () {
    $one = CaptureSession::factory()->create(['user_id' => $this->device->user_id, 'device_id' => $this->device->id, 'source_app' => 'voice_note', 'title' => 'One']);
    importedTranscript($one, [['Speaker', 'Remember to send the invoice.'], ['Speaker', 'And call the bank.']]);
    $two = CaptureSession::factory()->create([
        'user_id' => $this->device->user_id, 'device_id' => $this->device->id, 'source_app' => 'whatsapp', 'title' => 'Two',
        'speaker_names' => ['Client' => 'Omar Khan'],
    ]);
    importedTranscript($two, [['Me', 'Hello there.'], ['Client', 'Hi, thanks for calling.']]);

    $items = collect($this->getJson('/api/library')->assertOk()->json('data'))->keyBy('id');
    expect($items[$one->id]['transcript']['preview'])->toBe("Remember to send the invoice.\nAnd call the bank.")
        ->and($items[$two->id]['transcript']['preview'])->toBe("Me: Hello there.\nOmar Khan: Hi, thanks for calling.");
});

it('reads speakers only from the start of a line, and leaves other colons alone', function () {
    expect(Transcript::previewOf("Speaker 1: Note: the price is 5:30.\nSpeaker 2: OK.", []))->toBe("Speaker 1: Note: the price is 5:30.\nSpeaker 2: OK.")
        ->and(Transcript::previewOf("Speaker A: Note: bring the file.\nSpeaker A: Done.", []))->toBe("Note: bring the file.\nDone.")
        ->and(Transcript::previewOf('Time: 5:30 is fine', []))->toBe('Time: 5:30 is fine')
        ->and(Transcript::previewOf("Me: Hi.\nClient: Hello.", ['Me' => 'Sara', 'Client' => ' ']))->toBe("Sara: Hi.\nClient: Hello.")
        ->and(Transcript::previewOf('Speaker: '.str_repeat('word ', 40), [], 20))->toBe(mb_strimwidth(trim(str_repeat('word ', 40)), 0, 20, '…'));
});

it('names the speakers in the view a row opens in too, line by line, by the same rule', function () {
    $view = fn (string $text, array $roman, array $names = []): ?string => TranscriptViews::rowPreview((new Transcript)->forceFill([
        'status' => TranscriptStatus::Completed, 'language' => 'ur', 'text' => $text,
        'meta' => ['views' => ['status' => 'ready', 'made_at' => now()->toAtomString(), 'roman' => $roman]],
    ]), 160, $names)['text'] ?? null;

    expect($view("Me: آپ کیسے ہیں؟\nClient: میں ٹھیک ہوں۔", ['Aap kaise hain?', 'Main theek hoon.'], ['Client' => 'Omar Khan']))
        ->toBe("Me: Aap kaise hain?\nOmar Khan: Main theek hoon.")
        // One speaker: nobody named.
        ->and($view("Speaker: پہلی بات\nSpeaker: دوسری بات", ['Pehli baat', 'Doosri baat']))->toBe("Pehli baat\nDoosri baat")
        // A line that names nobody keeps its words alone; the views' keys as the console's heads give them.
        ->and($view("Me: ایک\nClient: دو\nتین", ['0' => 'Ek', '1' => 'Do', '2' => 'Teen']))->toBe("Me: Ek\nClient: Do\nTeen");
});

it('counts the speakers in the start a row reads (600 characters), as the console does', function () {
    $late = 'Speaker A: '.str_repeat('a', Transcript::PREVIEW_HEAD_CHARS)."\nSpeaker B: late";

    expect(Transcript::speakerLines($late)['speakers'])->toBe(1)
        ->and(Transcript::previewOf($late, [], 20))->toBe(mb_strimwidth(str_repeat('a', Transcript::PREVIEW_HEAD_CHARS), 0, 20, '…'))
        ->and(Transcript::speakerLines("Me: Hi.\nClient: Hello.")['speakers'])->toBe(2);
});

it('gives the file name to the person whose recording it is only, never to a teammate', function () {
    $session = CaptureSession::factory()->create([
        'user_id' => $this->device->user_id, 'workspace_id' => $this->device->workspace_id, 'device_id' => $this->device->id,
        'origin' => CaptureSession::ORIGIN_IMPORTED, 'title' => 'Site visit', 'file_name' => 'Site visit.m4a',
    ]);
    $item = LibraryItemResource::make($session->fresh());

    $owner = Request::create('/api/library');
    $owner->setUserResolver(fn () => $this->device);
    $teammate = Request::create('/api/shared-with-me');
    $teammate->setUserResolver(fn () => Fx::user());

    expect($item->toArray($owner)['file_name'])->toBe('Site visit.m4a')->and($item->toArray($teammate)['file_name'])->toBeNull();
});

it('tells a file\'s name from a title a person chose (the earlier imports\' backfill)', function (string $title, bool $fileName) {
    expect(ImportedFileNames::looksLikeFileName($title))->toBe($fileName);
})->with([
    'whatsapp video copy' => [WHATSAPP_VIDEO, true], 'whatsapp audio pm' => ['WhatsApp Audio 2026-11-08 at 10.15.32 PM', true],
    'whatsapp folder' => ['VID-20261108-WA0001', true], 'ptt' => ['PTT-20261108-WA0012', true],
    'camera' => ['VID_20261102_123456', true], 'recorder' => ['Recording 20261102-1234', true], 'call recorder' => ['call_recording_2026-12-01_10-11-12', true],
    'zoom' => ['GMT20261201-101112_Recording', true], 'zoom size' => ['GMT20261201-101112_Recording_1920x1080', true], 'zoom audio' => ['audio1234567890', true],
    'date and time' => ['2026-12-02 12.07.41', true], 'with an extension' => ['Client meeting.m4a', true],
    'a person\'s' => ['Site visit with Omar', false], 'a date in words' => ['Budget 2026-12-02 review', false],
    'a number in words' => ['Call with Omar 2', false], 'a word and a year' => ['Recording plan 2026', false], 'empty' => ['  ', false],
]);

it('keeps the file name of earlier imports only where it is safe, and changes no title (dry run counts)', function () {
    $user = ['user_id' => $this->device->user_id, 'workspace_id' => $this->device->workspace_id, 'device_id' => null];
    $video = CaptureSession::factory()->create([...$user, 'origin' => CaptureSession::ORIGIN_IMPORTED, 'title' => WHATSAPP_VIDEO]);
    $chosen = CaptureSession::factory()->create([...$user, 'origin' => CaptureSession::ORIGIN_IMPORTED, 'title' => 'Site visit with Omar']);
    $renamed = CaptureSession::factory()->create([...$user, 'origin' => CaptureSession::ORIGIN_IMPORTED, 'title' => 'VID_20261102_123456', 'title_by_person' => true]);
    $auto = CaptureSession::factory()->create([...$user, 'origin' => CaptureSession::ORIGIN_IMPORTED, 'title' => 'VID 20261102 123456', 'title_auto' => true]);
    $recorded = CaptureSession::factory()->create([...$user, 'origin' => null, 'title' => 'VID_20261102_123457']);
    $kept = CaptureSession::factory()->create([...$user, 'origin' => CaptureSession::ORIGIN_IMPORTED, 'title' => 'AUD-20261108-WA0003', 'file_name' => 'AUD-20261108-WA0003.opus']);
    $sent = CaptureSession::factory()->create([...$user, 'origin' => CaptureSession::ORIGIN_REQUESTED, 'title' => 'Ali voice note 3']);
    $sentRenamed = CaptureSession::factory()->create([...$user, 'origin' => CaptureSession::ORIGIN_REQUESTED, 'title' => 'Ali on the budget']);
    foreach ([[$sent, 'Ali_voice note 3.wav'], [$sentRenamed, 'Ali_voice note 4.wav']] as [$session, $name]) {
        $recording = Fx::readyRecording($session, 'sound of '.$name);
        $link = RequestLink::query()->create(['workspace_id' => $session->workspace_id, 'user_id' => $session->user_id, 'token_hash' => hash('sha256', Str::random(40)), 'title' => 'Files']);
        $link->uploads()->create(['kind' => 'recording', 'name' => $name, 'size_bytes' => 10, 'sha256' => str_repeat('a', 64), 'status' => 'ready', 'recording_id' => $recording->id]);
    }
    $titles = fn (): array => CaptureSession::query()->withoutGlobalScopes()->orderBy('id')->pluck('title', 'id')->all();
    $before = $titles();

    expect(ImportedFileNames::backfill(dryRun: true))->toBe(2)
        ->and(CaptureSession::query()->withoutGlobalScopes()->whereNotNull('file_name')->count())->toBe(1);
    expect(ImportedFileNames::backfill())->toBe(2)->and(ImportedFileNames::backfill())->toBe(0);

    $fileName = fn (CaptureSession $s): ?string => CaptureSession::query()->withoutGlobalScopes()->findOrFail($s->id)->file_name;
    expect($fileName($video))->toBe(WHATSAPP_VIDEO)->and($fileName($sent))->toBe('Ali_voice note 3.wav')
        ->and($fileName($kept))->toBe('AUD-20261108-WA0003.opus')
        ->and(array_map($fileName, [$chosen, $renamed, $auto, $recorded, $sentRenamed]))->toBe([null, null, null, null, null])
        ->and($titles())->toBe($before);
});

it('names the speakers in a Library item\'s Roman Urdu snippet, by the names the person gave', function () {
    $session = CaptureSession::factory()->create([
        'user_id' => $this->device->user_id, 'workspace_id' => $this->device->workspace_id, 'device_id' => $this->device->id,
        'source_app' => 'whatsapp', 'title' => 'Call', 'language' => 'ur', 'speaker_names' => ['Client' => 'Omar Khan'],
    ]);
    $session->transcripts()->create([
        'kind' => TranscriptKind::Final, 'provider' => 'groq', 'status' => TranscriptStatus::Completed, 'language' => 'ur', 'completed_at' => now(),
        'text' => "Me: آپ کیسے ہیں؟\nClient: میں ٹھیک ہوں۔", 'segments' => [
            ['channel' => 1, 'speaker' => 'Me', 'start_ms' => 0, 'end_ms' => 1000, 'text' => 'آپ کیسے ہیں؟'],
            ['channel' => 2, 'speaker' => 'Client', 'start_ms' => 1500, 'end_ms' => 3000, 'text' => 'میں ٹھیک ہوں۔'],
        ],
        'meta' => ['views' => ['status' => 'ready', 'made_at' => now()->addSecond()->toAtomString(), 'roman' => ['Aap kaise hain?', 'Main theek hoon.'], 'urdu' => [], 'english' => [], 'kept' => []]],
    ]);

    $item = collect($this->getJson('/api/library')->assertOk()->json('data'))->firstWhere('id', $session->id);
    expect($item['transcript']['preview_view'])->toBe('roman')
        ->and($item['transcript']['preview'])->toBe("Me: Aap kaise hain?\nOmar Khan: Main theek hoon.");
});

it('starts the console row\'s snippet with the speakers\' names when two spoke', function () {
    $session = CaptureSession::factory()->create([
        'user_id' => $this->device->user_id, 'workspace_id' => $this->device->workspace_id, 'device_id' => $this->device->id,
        'source_app' => 'whatsapp', 'title' => 'Two', 'speaker_names' => ['Client' => 'Omar Khan'],
    ]);
    importedTranscript($session, [['Me', 'Hello there.'], ['Client', 'Hi, thanks for calling.']]);

    expect(V2RecordingRow::snippet($session->fresh()->load('finalTranscript')))->toBe("Me: Hello there.\nOmar Khan: Hi, thanks for calling.");
});

it('never gives a teammate the file name of a recording sent to them', function () {
    Storage::fake('recordings');
    $mate = User::factory()->create();
    app(Workspaces::class)->addMember(Workspace::query()->findOrFail($this->device->workspace_id), $mate);
    $sent = CaptureSession::factory()->create(['user_id' => $mate->id, 'workspace_id' => $this->device->workspace_id,
        'origin' => CaptureSession::ORIGIN_IMPORTED, 'title' => 'Site visit', 'file_name' => 'Site visit with the landlord.m4a']);
    app(Teammates::class)->send($mate, $sent, [$this->device->user->email], null);
    app('auth')->forgetGuards();

    $shared = $this->getJson('/api/shared-with-me')->assertOk()->json('data.0.session');
    expect($shared['id'])->toBe($sent->id)->and($shared)->toHaveKey('file_name')->and($shared['file_name'])->toBeNull();
    // The recording itself, as the teammate reads it: there, without the sender's file name.
    $read = $this->getJson("/api/sessions/{$sent->id}")->assertOk()->assertJsonPath('id', $sent->id)->assertJsonPath('file_name', null);
    expect(json_encode([$shared, $read->json()]))->not->toContain('landlord');
});

it('runs its migration again without failing where the column is already there, and rolls back and forth', function () {
    $migration = require database_path('migrations/2027_01_05_000001_add_file_name_to_capture_sessions.php');
    CaptureSession::factory()->create(['user_id' => $this->device->user_id, 'workspace_id' => $this->device->workspace_id, 'origin' => CaptureSession::ORIGIN_IMPORTED, 'title' => 'VID_20261102_123456']);

    // A run that stopped after adding the column, before it was recorded, is run again: no "Duplicate column".
    $migration->up();
    expect(Schema::hasColumn('capture_sessions', 'file_name'))->toBeTrue()
        ->and(CaptureSession::query()->withoutGlobalScopes()->whereNotNull('file_name')->count())->toBe(1);
    $migration->down();
    expect(Schema::hasColumn('capture_sessions', 'file_name'))->toBeFalse();
    $migration->down();
    $migration->up();
    expect(Schema::hasColumn('capture_sessions', 'file_name'))->toBeTrue();
});
