<?php

declare(strict_types=1);

use App\Models\CaptureSession;
use App\Models\Client;
use App\Models\ClientFile;
use App\Models\Recording;
use App\Models\RequestUpload;
use App\Services\InterfaceFlags;
use App\Services\SettingsRepository;
use App\Services\Sharing\RequestSends;
use App\Services\Storage\RecordingFiles;
use App\Services\TempFileSweeper;
use App\Stt\Audio\AudioPrep;
use App\Stt\Support\WavFile;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Api\Support\InteractsWithDeviceApi;

uses(InteractsWithDeviceApi::class);

/*
 * docs/API.md "Request messages" (since 2.0.0-cc): on a message page nothing is filed before its submission is sent.
 * Sound, video, documents and images are checked whole and kept on their upload (a voice note's length read by the
 * server), documents need no project, and a finished file whose send was never sent is erased once the token ends.
 */

beforeEach(function () {
    Queue::fake();
    config(['echoledger.max_chunk_bytes' => 256 * 1024]);
    [$this->device, $this->token] = $this->enroll(platform: 'android');
    app(InterfaceFlags::class)->set(InterfaceFlags::REQUEST_MESSAGES, false, 0, [], [$this->device->user_id]);
    // No project: a message page takes documents anyway.
    $this->path = parse_url($this->asToken($this->token)->postJson('/api/request-links', ['voice_note_max_minutes' => 2])->assertCreated()->json('data.url'), PHP_URL_PATH);
    app('auth')->forgetGuards();
    $this->sendToken = $this->withHeaders(['Authorization' => ''])->postJson($this->path.'/sends')->assertCreated()->json('data.send_token');
});

/** ffmpeg as the server would run it, answering [$log] (null: it cannot read the file). */
function heldFfmpeg(?string $log): void
{
    app()->instance(AudioPrep::class, new AudioPrep(app(SettingsRepository::class), fn (array $args): array => $log === null
        ? throw new RuntimeException('ffmpeg failed') : [0, $log]));
}

function heldStart(object $test, string $bytes, string $name, array $extra = []): TestResponse
{
    app('auth')->forgetGuards();

    return $test->withHeaders(['Authorization' => '', RequestSends::HEADER => $test->sendToken])
        ->postJson($test->path.'/files', ['name' => $name, 'size' => strlen($bytes), 'sha256' => hash('sha256', $bytes), ...$extra]);
}

/** The whole file through the page with the send's token; the answer of `complete`. */
function heldSend(object $test, string $bytes, string $name, array $extra = []): TestResponse
{
    $start = heldStart($test, $bytes, $name, $extra)->assertCreated();
    foreach ($start->json('missing_chunks') as $index) {
        $chunk = substr($bytes, $index * $start->json('chunk_size'), $start->json('chunk_size'));
        $test->call('POST', $test->path.'/files/'.$start->json('upload_id').'/chunks/'.$index, [], [], [], ['CONTENT_TYPE' => 'application/octet-stream',
            'HTTP_ACCEPT' => 'application/json', 'HTTP_UPLOAD_CHUNK_SHA256' => hash('sha256', $chunk), 'HTTP_SEND_TOKEN' => $test->sendToken], $chunk)->assertOk();
    }

    return $test->withHeaders([RequestSends::HEADER => $test->sendToken])->postJson($test->path.'/files/'.$start->json('upload_id').'/complete');
}

function heldWav(int $bytes = 300_000): string
{
    return WavFile::header(1, 16000, 16, $bytes - 44).random_bytes($bytes - 44);
}

function heldPng(): string
{
    return (string) base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==');
}

it('keeps a document on its upload, without a project and without filing it', function () {
    heldSend($this, 'Scope of work', 'scope.txt')->assertOk()->assertJsonPath('status', 'ready');
    $upload = RequestUpload::query()->sole();

    expect($upload)->status->toBe('ready')->kind->toBe('file')->mime->toBe('text/plain')->path->toStartWith('request-held/')
        ->and(ClientFile::query()->withoutGlobalScopes()->count())->toBe(0)
        ->and(app(RecordingFiles::class)->namesIn($upload->partsDirectory()))->toBe([]);
    $copy = tempnam(sys_get_temp_dir(), 'el-test-held-');
    app(RecordingFiles::class)->decryptToFile($upload->path, $copy, $upload->id);
    expect(file_get_contents($copy))->toBe('Scope of work');
    @unlink($copy);
});

it('keeps sound on its upload: no recording until the send is sent', function () {
    heldSend($this, heldWav(), 'Ali.wav')->assertOk();

    expect(RequestUpload::query()->sole())->kind->toBe('recording')->recording_id->toBeNull()->path->not->toBeNull()
        ->and(CaptureSession::acrossPeople()->count())->toBe(0)->and(Recording::query()->count())->toBe(0);
});

it('reads a voice note\'s length itself and keeps it within the link\'s minutes and 5 seconds', function () {
    heldFfmpeg('size=N/A time=00:02:04.50 bitrate=N/A speed=900x');
    heldSend($this, heldWav(), 'note.wav', ['part' => 'voice_note'])->assertOk();
    expect(RequestUpload::query()->sole()->part)->toBe('voice_note');

    heldFfmpeg('size=N/A time=00:02:05.60 bitrate=N/A');
    heldSend($this, heldWav(200_000), 'long.wav', ['part' => 'voice_note'])->assertStatus(422)
        ->assertJsonPath('code', 'voice_note_too_long')->assertJsonPath('limit_minutes', 2);

    heldFfmpeg(null);
    heldSend($this, heldWav(100_000), 'broken.wav', ['part' => 'voice_note'])->assertStatus(422)->assertJsonPath('code', 'voice_unreadable');
    expect(RequestUpload::query()->where('status', 'refused')->pluck('path')->all())->toBe([null, null]);
});

it('never believes a voice note\'s own length, but refuses one that says it is too long at once', function () {
    heldFfmpeg('time=00:00:01.00');
    heldStart($this, heldWav(), 'note.wav', ['part' => 'voice_note', 'duration_ms' => 125_001])->assertStatus(422)->assertJsonPath('code', 'voice_note_too_long');
    expect(RequestUpload::query()->count())->toBe(0);

    heldFfmpeg('time=00:03:00.00');
    heldSend($this, heldWav(), 'note.wav', ['part' => 'voice_note', 'duration_ms' => 1000])->assertStatus(422)->assertJsonPath('code', 'voice_note_too_long');
});

it('takes no voice notes while the server cannot read their length', function () {
    app()->instance(AudioPrep::class, new class(app(SettingsRepository::class)) extends AudioPrep
    {
        public function available(): bool
        {
            return false;
        }
    });

    heldStart($this, heldWav(), 'note.wav', ['part' => 'voice_note'])->assertStatus(422)->assertJsonPath('code', 'voice_unreadable');
});

it('takes a screenshot only as a picture, and a voice note only as sound', function () {
    heldStart($this, '%PDF-1.4 not a picture', 'shot.pdf', ['part' => 'screenshot'])->assertStatus(422)->assertJsonPath('code', 'unsupported_type');
    heldStart($this, 'Scope', 'note.txt', ['part' => 'voice_note'])->assertStatus(422)->assertJsonPath('code', 'unsupported_type');
    heldSend($this, 'Scope of work', 'shot.png', ['part' => 'screenshot'])->assertStatus(422)->assertJsonPath('code', 'unsupported_type');

    heldSend($this, heldPng(), 'shot.png', ['part' => 'screenshot'])->assertOk();
    expect(RequestUpload::query()->where('status', 'ready')->sole())->part->toBe('screenshot')->mime->toBe('image/png');
});

it('erases a finished file whose send was never sent once the send token ends', function () {
    heldSend($this, 'Scope of work', 'scope.txt')->assertOk();
    $path = RequestUpload::query()->sole()->path;

    app(TempFileSweeper::class)->sweep();
    expect(RequestUpload::query()->sole()->status)->toBe('ready');

    $this->travel(RequestSends::HOURS)->hours();
    $this->travel(1)->minutes();
    app(TempFileSweeper::class)->sweep();
    expect(RequestUpload::query()->sole())->status->toBe('failed')->path->toBeNull()
        ->and(app(RecordingFiles::class)->exists($path))->toBeFalse();
});

it('counts a held file in the link\'s files and leaves the files page of a link without the flag as it was', function () {
    heldSend($this, 'Scope of work', 'scope.txt')->assertOk();
    expect(RequestUpload::query()->where('status', 'ready')->count())->toBe(1);

    app(InterfaceFlags::class)->set(InterfaceFlags::REQUEST_MESSAGES, false, 0, [], []);
    app('auth')->forgetGuards();
    $this->withHeaders(['Authorization' => '', RequestSends::HEADER => ''])->postJson($this->path.'/files', ['name' => 'more.txt', 'size' => 4, 'sha256' => hash('sha256', 'more')])
        ->assertStatus(422)->assertJsonPath('code', 'unsupported_type');
    expect(Client::query()->withoutGlobalScopes()->count())->toBe(0);
});
