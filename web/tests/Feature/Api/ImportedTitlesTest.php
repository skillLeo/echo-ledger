<?php

declare(strict_types=1);

use App\Enums\TranscriptKind;
use App\Enums\TranscriptStatus;
use App\Models\CaptureSession;
use App\Models\Transcript;
use App\Services\Titles\AutoTitles;
use App\Services\Titles\TitleWriter;
use App\Services\TranscriptStore;
use App\Stt\Data\NormalizedTranscript;
use App\Stt\Data\Segment;
use Tests\Feature\Api\Support\Fixtures;
use Tests\Feature\Api\Support\InteractsWithDeviceApi;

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
