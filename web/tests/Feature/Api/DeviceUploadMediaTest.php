<?php

declare(strict_types=1);

use App\Enums\UploadStatus;
use App\Models\Recording;
use App\Services\ChunkedUploadService;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Api\Support\Fixtures;
use Tests\Feature\Api\Support\InteractsWithDeviceApi;

/*
| An app's upload is looked at as the website's is. Chunk 0 must be a sound or video container; anything else
| (a document, a ZIP, random bytes declared as audio) is discarded at once, so it takes no storage and never reaches a
| paid speech engine.
*/

uses(InteractsWithDeviceApi::class);

beforeEach(function () {
    Queue::fake();
    [$this->device, $token] = $this->enroll();
    $this->asToken($token);
});

/** [$start] and then the same bytes on every run, with the mark of a disk's boot sector (55 AA) at byte 510. */
function deviceMediaBootMarked(string $start): string
{
    return substr_replace(substr($start.deviceMediaJunk(), 0, 4096), "\x55\xAA", 510, 2);
}

/** Creates a session whose one recording is [$bytes] (declared as [$mime]) and sends its chunk 0. */
function deviceMediaFirstChunk(object $test, string $bytes, string $mime = 'audio/ogg'): array
{
    $create = $test->createSession($bytes, [], ['mime' => $mime])->assertSuccessful();
    $id = (string) $create->json('recordings.0.id');
    $size = (int) $create->json('recordings.0.upload.chunk_size_bytes');

    return [$id, $test->postChunk($id, 0, Fixtures::chunks($bytes, $size)[0])];
}

/**
 * [$length] bytes that are no sound or video file, the same on every run: random bytes start like an MP3 or AAC frame
 * about once in 3,000 buffers, and the check rightly takes those.
 */
function deviceMediaJunk(int $length = 4096): string
{
    $bytes = '';
    for ($i = 0; strlen($bytes) < $length; $i++) {
        $bytes .= hash('sha256', 'no sound or video file '.$i, true);
    }

    return "\x00".substr($bytes, 0, $length - 1);
}

it('refuses a first chunk that is no sound or video file, and keeps none of it', function (string $bytes) {
    [$id, $response] = deviceMediaFirstChunk($this, $bytes);

    $response->assertStatus(422)->assertJsonPath('code', 'not_audio')
        ->assertJsonPath('message', 'This is not a sound or video file EchoLedger can read.');
    $recording = Recording::query()->withoutGlobalScopes()->findOrFail($id);
    expect($recording->upload_status)->toBe(UploadStatus::Failed)
        ->and($recording->received_chunks)->toBe([])
        ->and(Storage::disk('recordings')->exists($recording->partsDirectory().'/0.part'))->toBeFalse();

    // Finishing it changes nothing: it is not ready, and nothing is assembled or transcribed.
    $this->postJson("/api/recordings/{$id}/complete")->assertStatus(422);
    expect($recording->fresh()->upload_status)->not->toBe(UploadStatus::Ready);
})->with([
    'binary bytes' => [deviceMediaJunk()],
    'a PDF' => ['%PDF-1.7'."\n".str_repeat('stream data ', 400)],
    'a ZIP' => ["PK\x03\x04".deviceMediaJunk(4092)],
    'plain text' => [str_repeat('not audio at all ', 300)],
    'a disk\'s boot sector' => [deviceMediaBootMarked("\xEB\x3C\x90MSDOS5.0")],
]);

it('takes the sound files the apps send', function (string $bytes, string $mime) {
    [, $response] = deviceMediaFirstChunk($this, $bytes, $mime);

    $response->assertOk();
})->with([
    'Ogg (the apps\' recordings)' => [Fixtures::audio(4000), 'audio/ogg'],
    'FLAC' => ['fLaC'."\x00\x00\x00\x22".random_bytes(4088), 'audio/flac'],
    'WAV' => ['RIFF'.pack('V', 4088).'WAVEfmt '.pack('VvvVVvv', 16, 1, 1, 16000, 32000, 2, 16).'data'.pack('V', 4044).random_bytes(4044), 'audio/wav'],
    'M4A' => [pack('N', 32).'ftypM4A '.pack('N', 0).'M4A mp42isom'.pack('N', 8).'free'.random_bytes(4052), 'audio/mp4'],
]);

it('takes a sound or video file whose bytes happen to hold the mark of a disk\'s boot sector', function (string $start, string $mime) {
    [$id, $response] = deviceMediaFirstChunk($this, deviceMediaBootMarked($start), $mime);

    $response->assertOk();
    // The finish looks at the assembled bytes once more.
    $this->postJson("/api/recordings/{$id}/complete")->assertStatus(202);
    expect(Recording::query()->withoutGlobalScopes()->findOrFail($id)->error)->toBeNull();
})->with([
    'Ogg' => [substr(Fixtures::audio(4000), 0, 64), 'audio/ogg'],
    'FLAC' => ["fLaC\x00\x00\x00\x22\x10\x00\x10\x00", 'audio/flac'],
    'WAV' => ['RIFF'.pack('V', 4088).'WAVEfmt '.pack('VvvVVvv', 16, 1, 1, 16000, 32000, 2, 16).'data'.pack('V', 4044), 'audio/wav'],
    'M4A' => [pack('N', 32).'ftypM4A '.pack('N', 0).'M4A mp42isom'.pack('N', 8).'free', 'audio/mp4'],
    'MP3 with a tag' => ["ID3\x04\x00\x00\x00\x00\x00\x0ATSSE\x00\x00\x00\x00\x00\x00\xFF\xFB\x90\x64", 'audio/mpeg'],
    'WebM' => ["\x1A\x45\xDF\xA3\x9F\x42\x86\x81\x01\x42\xF7\x81\x01\x42\xF2\x81\x04\x42\xF3\x81\x08\x42\x82\x84webm\x42\x87\x81\x04\x42\x85\x81\x02", 'audio/webm'],
    'AMR' => ["#!AMR\n", 'audio/amr'],
]);

it('looks at chunk 0 only: the later chunks of a sound file may come first and hold any bytes', function () {
    $probe = $this->createSession('x', ['client_ref' => 'probe-media'], ['size_bytes' => 10, 'sha256' => str_repeat('a', 64)])->assertCreated();
    $chunk = (int) $probe->json('recordings.0.upload.chunk_size_bytes');
    $bytes = Fixtures::audio($chunk * 2 + 500);
    $id = (string) $this->createSession($bytes)->assertCreated()->json('recordings.0.id');

    $this->uploadAll($id, $bytes, $chunk, [2, 1, 0])->assertOk();
    $this->postJson("/api/recordings/{$id}/complete")->assertStatus(202);
});

it('gives the same answer when the same file is sent again', function () {
    $junk = deviceMediaJunk();
    [$id] = deviceMediaFirstChunk($this, $junk);

    $this->postChunk($id, 0, $junk)->assertStatus(422)->assertJsonPath('code', 'not_audio');
});

it('catches at the finish a chunk 0 stored while its own check still ran', function () {
    $junk = deviceMediaJunk();
    $create = $this->createSession($junk)->assertSuccessful();
    $id = (string) $create->json('recordings.0.id');
    // Stored without the chunk request's check, as when a finish arrives while that check is still running.
    app(ChunkedUploadService::class)->storeChunk(Recording::query()->withoutGlobalScopes()->findOrFail($id), 0, hash('sha256', $junk), fopen('data://text/plain;base64,'.base64_encode($junk), 'rb'));

    $this->postJson("/api/recordings/{$id}/complete")->assertStatus(422)->assertJsonPath('code', 'not_audio');
    expect(Recording::query()->withoutGlobalScopes()->findOrFail($id)->upload_status)->toBe(UploadStatus::Failed);
});

it('keeps no file whose assembled bytes are no sound or video file, whatever path its parts came by', function () {
    $junk = deviceMediaJunk();
    $id = (string) $this->createSession($junk)->assertSuccessful()->json('recordings.0.id');
    $uploads = app(ChunkedUploadService::class);
    $recording = Recording::query()->withoutGlobalScopes()->findOrFail($id);
    // Parts stored without any check, then assembled as the queue's job does.
    $uploads->storeChunk($recording, 0, hash('sha256', $junk), fopen('data://text/plain;base64,'.base64_encode($junk), 'rb'));
    $uploads->markComplete($recording->refresh());

    $recording->refresh();
    expect($recording->upload_status)->toBe(UploadStatus::Failed)
        ->and($recording->error)->toBe('This is not a sound or video file EchoLedger can read.')
        ->and($recording->isReady())->toBeFalse();
    $this->postJson("/api/recordings/{$id}/complete")->assertStatus(422)->assertJsonPath('code', 'not_audio');
});
