<?php

declare(strict_types=1);

use App\Jobs\HoldRequestUploadJob;
use App\Models\CaptureSession;
use App\Models\Client;
use App\Models\ClientFile;
use App\Models\Plan;
use App\Models\Recording;
use App\Models\RequestLink;
use App\Models\RequestSend;
use App\Models\RequestSubmission;
use App\Models\RequestUpload;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Accounts\AccountEraser;
use App\Services\InterfaceFlags;
use App\Services\SettingsRepository;
use App\Services\Sharing\RequestLinks;
use App\Services\Sharing\RequestSends;
use App\Services\Storage\RecordingFiles;
use App\Services\TempFileSweeper;
use App\Services\Workspaces\WorkspaceEraser;
use App\Services\Workspaces\Workspaces;
use App\Stt\Audio\AudioPrep;
use App\Stt\Support\WavFile;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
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

/** ffmpeg as the server would run it, answering [$log] (null: it cannot read the file); [$calls] gets each call's arguments. */
function heldFfmpeg(?string $log, ?ArrayObject $calls = null): void
{
    app()->instance(AudioPrep::class, new AudioPrep(app(SettingsRepository::class), function (array $args) use ($log, $calls): array {
        $calls?->append($args);

        return $log === null ? throw new RuntimeException('ffmpeg failed') : [0, $log];
    }));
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

/** One chunk of [$bytes] for the upload [$start] began. */
function heldChunk(object $test, TestResponse $start, string $bytes, int $index): TestResponse
{
    $chunk = substr($bytes, $index * $start->json('chunk_size'), $start->json('chunk_size'));

    return $test->call('POST', $test->path.'/files/'.$start->json('upload_id').'/chunks/'.$index, [], [], [], ['CONTENT_TYPE' => 'application/octet-stream',
        'HTTP_ACCEPT' => 'application/json', 'HTTP_UPLOAD_CHUNK_SHA256' => hash('sha256', $chunk), 'HTTP_SEND_TOKEN' => $test->sendToken], $chunk);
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

it('takes a sound file and a picture whose bytes happen to hold the mark of a disk\'s boot sector', function () {
    $webp = 'RIFF'.pack('V', 3992).'WEBPVP8 '.str_repeat("\x9D", 3984);
    foreach (['Ali.wav' => heldWav(), 'screen.webp' => $webp] as $name => $bytes) {
        heldSend($this, substr_replace($bytes, "\x55\xAA", 510, 2), $name)->assertOk()->assertJsonPath('status', 'ready');
    }

    expect(RequestUpload::query()->orderBy('id')->pluck('kind')->sort()->values()->all())->toBe(['file', 'recording'])
        ->and(RequestUpload::query()->where('kind', 'file')->sole()->mime)->toBe('image/webp');
});

it('reads a voice note\'s length itself and keeps it within the link\'s minutes and 5 seconds', function () {
    heldFfmpeg('size=N/A time=00:02:04.50 bitrate=N/A speed=900x', $calls = new ArrayObject);
    heldSend($this, heldWav(), 'note.wav', ['part' => 'voice_note'])->assertOk();
    expect(RequestUpload::query()->sole()->part)->toBe('voice_note');
    // Only sound and video containers, from local files: a playlist cannot make ffmpeg read other files.
    $args = $calls[0];
    expect($args[array_search('-format_whitelist', $args, true) + 1])->toBe('ogg,flac,wav,mp3,mov,aac,matroska,amr')
        ->and($args[array_search('-protocol_whitelist', $args, true) + 1])->toBe('file')
        ->and(array_search('-format_whitelist', $args, true))->toBeLessThan(array_search('-i', $args, true));

    heldFfmpeg('size=N/A time=00:02:05.60 bitrate=N/A');
    heldSend($this, heldWav(200_000), 'long.wav', ['part' => 'voice_note'])->assertStatus(422)
        ->assertJsonPath('code', 'voice_note_too_long')->assertJsonPath('limit_minutes', 2);

    heldFfmpeg(null);
    heldSend($this, heldWav(100_000), 'broken.wav', ['part' => 'voice_note'])->assertStatus(422)->assertJsonPath('code', 'voice_unreadable');
    expect(RequestUpload::query()->where('status', 'refused')->pluck('path')->all())->toBe([null, null]);
});

it('counts a refused voice note among its send\'s files, so one send cannot have notes read again and again', function () {
    RequestLink::acrossPeople()->sole()->update(['max_files' => 2]);
    heldFfmpeg('size=N/A time=00:03:00.00 bitrate=N/A', $calls = new ArrayObject);
    foreach ([1, 2] as $i) {
        heldSend($this, heldWav(), 'note.wav', ['part' => 'voice_note'])->assertStatus(422)->assertJsonPath('code', 'voice_note_too_long');
    }

    // The send has started all the files its link takes: the next start is refused before anything is kept or read.
    heldStart($this, heldWav(), 'note.wav', ['part' => 'voice_note'])->assertStatus(422)->assertJsonPath('code', 'too_many_files');
    expect(RequestUpload::query()->count())->toBe(2)->and($calls)->toHaveCount(2);

    // A new send has the link's places, as nothing was taken.
    $this->sendToken = $this->withHeaders(['Authorization' => '', RequestSends::HEADER => ''])->postJson($this->path.'/sends')->assertCreated()->json('data.send_token');
    heldStart($this, heldWav(), 'note.wav', ['part' => 'voice_note'])->assertCreated();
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

it('erases a file still coming once its send token ends, even one sent to a moment before', function () {
    $doc = str_repeat('Scope of work. ', 40_000);
    $start = heldStart($this, $doc, 'scope.txt')->assertCreated();
    $this->travel(RequestSends::HOURS - 1)->hours();
    heldChunk($this, $start, $doc, 0)->assertOk();
    $upload = RequestUpload::query()->sole();
    expect(app(RecordingFiles::class)->namesIn($upload->partsDirectory()))->toHaveCount(1);

    $this->travel(61)->minutes();
    app(TempFileSweeper::class)->sweep();
    expect($upload->refresh())->status->toBe('failed')->error->toBe(RequestLinks::ABANDONED)
        ->and(app(RecordingFiles::class)->namesIn($upload->partsDirectory()))->toBe([]);
});

it('holds room for a file still coming only as its bytes come, and checks each chunk against what is left', function () {
    $doc = str_repeat('Scope of work. ', 40_000);
    Plan::personal()->update(['storage_bytes' => strlen($doc) + 1000]);
    // Starts alone hold no room: a second file as large is still started.
    $first = heldStart($this, $doc, 'scope.txt')->assertCreated();
    $second = heldStart($this, $doc.'!', 'scope-2.txt')->assertCreated();

    foreach ($first->json('missing_chunks') as $index) {
        heldChunk($this, $first, $doc, $index)->assertOk();
    }
    $this->withHeaders([RequestSends::HEADER => $this->sendToken])->postJson($this->path.'/files/'.$first->json('upload_id').'/complete')
        ->assertOk()->assertJsonPath('status', 'ready');

    // The first file now holds its room: the second one's bytes no longer fit, and none of them is kept.
    heldChunk($this, $second, $doc.'!', 0)->assertStatus(507)->assertJsonPath('code', 'storage_full');
    expect(RequestUpload::query()->findOrFail($second->json('upload_id')))->received_chunks->toBe([])
        ->and(app(RecordingFiles::class)->namesIn(RequestUpload::query()->findOrFail($second->json('upload_id'))->partsDirectory()))->toBe([]);
});

it('keeps a finished file only while the storage still has room for it as it is kept', function () {
    $doc = str_repeat('Scope of work. ', 40_000);
    Plan::personal()->update(['storage_bytes' => strlen($doc) + 1000]);
    $start = heldStart($this, $doc, 'scope.txt')->assertCreated();
    foreach ($start->json('missing_chunks') as $index) {
        heldChunk($this, $start, $doc, $index)->assertOk();
    }

    // The room went meanwhile (another file kept at the same moment, say): this one is refused and nothing is kept.
    Plan::personal()->update(['storage_bytes' => strlen($doc) - 1]);
    $this->withHeaders([RequestSends::HEADER => $this->sendToken])->postJson($this->path.'/files/'.$start->json('upload_id').'/complete')
        ->assertStatus(507)->assertJsonPath('code', 'storage_full');
    $upload = RequestUpload::query()->sole();
    expect($upload)->status->toBe('refused')->path->toBeNull()
        ->and(app(RecordingFiles::class)->namesIn($upload->partsDirectory()))->toBe([])
        ->and(app(RecordingFiles::class)->disk()->allFiles('request-held'))->toBe([]);
});

it('counts what is still coming to the owner\'s storage through their links in every workspace', function () {
    $doc = str_repeat('Scope of work. ', 40_000);
    Plan::personal()->update(['storage_bytes' => 2 * strlen($doc)]);
    $user = User::query()->findOrFail($this->device->user_id);
    $other = app(Workspaces::class)->createFor($user, 'Another workspace');
    $there = RequestLink::acrossPeople()->create(['workspace_id' => $other->id, 'user_id' => $user->id, 'token_hash' => hash('sha256', Str::random(40)), 'title' => 'Files']);
    $there->uploads()->create(['kind' => 'file', 'name' => 'held.txt', 'size_bytes' => strlen($doc) + 1, 'sha256' => str_repeat('a', 64),
        'status' => 'ready', 'path' => 'request-held/'.$there->id.'/held.elr', 'chunk_size_bytes' => 1024, 'total_chunks' => 1]);

    heldStart($this, $doc, 'scope.txt')->assertStatus(507)->assertJsonPath('code', 'storage_full');
});

it('deletes an ended send once nothing of it is left to clear, never one that made its submission', function () {
    heldSend($this, 'Scope of work', 'scope.txt')->assertOk();
    $unsent = RequestSend::query()->sole();
    $this->sendToken = $this->withHeaders(['Authorization' => '', RequestSends::HEADER => ''])->postJson($this->path.'/sends')->assertCreated()->json('data.send_token');
    $this->withHeaders([RequestSends::HEADER => $this->sendToken])->postJson($this->path.'/submissions', ['message_html' => '<p>Hi</p>'])->assertCreated();
    $sent = RequestSend::query()->whereKeyNot($unsent->id)->sole();

    app(TempFileSweeper::class)->sweep();
    expect(RequestSend::query()->count())->toBe(2);

    // Its token ended: its file is cleared at once, and a day later the send goes too.
    $this->travel(RequestSends::HOURS)->hours();
    $this->travel(1)->minutes();
    app(TempFileSweeper::class)->sweep();
    expect(RequestSend::query()->count())->toBe(2)->and(RequestUpload::query()->sole()->status)->toBe('failed');
    $this->travel(1)->days();
    app(TempFileSweeper::class)->sweep();
    expect(RequestSend::query()->pluck('id')->all())->toBe([$sent->id])
        ->and(RequestUpload::query()->count())->toBe(0)
        ->and(RequestSubmission::acrossPeople()->sole()->request_send_id)->toBe($sent->id);
});

it('finishes a large file in the queue: complete answers assembling until it is kept, and it holds its room meanwhile', function () {
    config(['echoledger.request_hold_inline_max_bytes' => 100_000]);
    $doc = str_repeat('Scope of work. ', 40_000);
    $start = heldStart($this, $doc, 'scope.txt')->assertCreated();
    foreach ($start->json('missing_chunks') as $index) {
        heldChunk($this, $start, $doc, $index)->assertOk();
    }
    $first = $this->sendToken;
    $complete = fn () => $this->withHeaders([RequestSends::HEADER => $first])->postJson($this->path.'/files/'.$start->json('upload_id').'/complete');
    $complete()->assertOk()->assertExactJson(['status' => 'assembling']);
    $complete()->assertOk()->assertExactJson(['status' => 'assembling']);
    Queue::assertPushed(HoldRequestUploadJob::class, 1);

    Plan::personal()->update(['storage_bytes' => strlen($doc) + 1000]);
    $this->sendToken = $this->withHeaders(['Authorization' => '', RequestSends::HEADER => ''])->postJson($this->path.'/sends')->assertCreated()->json('data.send_token');
    heldStart($this, $doc.'!', 'other.txt')->assertStatus(507)->assertJsonPath('code', 'storage_full');

    (new HoldRequestUploadJob($start->json('upload_id')))->handle(app(RequestLinks::class));
    $complete()->assertOk()->assertExactJson(['status' => 'ready']);
    expect(RequestUpload::query()->findOrFail($start->json('upload_id')))->status->toBe('ready')->path->toStartWith('request-held/');
});

it('tells a refusal made in the queue when complete is asked again, with its own code', function () {
    config(['echoledger.request_hold_inline_max_bytes' => 1000]);
    heldFfmpeg('time=00:03:00.00');
    heldSend($this, heldWav(), 'note.wav', ['part' => 'voice_note'])->assertOk()->assertExactJson(['status' => 'assembling']);
    $upload = RequestUpload::query()->sole();

    (new HoldRequestUploadJob($upload->id))->handle(app(RequestLinks::class));
    expect($upload->refresh()->status)->toBe('refused');
    $this->withHeaders([RequestSends::HEADER => $this->sendToken])->postJson($this->path.'/files/'.$upload->id.'/complete')
        ->assertStatus(422)->assertJsonPath('code', 'voice_note_too_long')->assertJsonPath('limit_minutes', 2);
});

it('asks for a large file again when the queue could not finish it, and clears one the queue lost', function () {
    config(['echoledger.request_hold_inline_max_bytes' => 1000]);
    heldSend($this, 'Scope of work. '.str_repeat('x', 2000), 'scope.txt')->assertOk()->assertExactJson(['status' => 'assembling']);
    $upload = RequestUpload::query()->sole();

    (new HoldRequestUploadJob($upload->id))->failed(new RuntimeException('The bucket did not answer.'));
    expect($upload->refresh()->status)->toBe('refused')->and(app(RecordingFiles::class)->namesIn($upload->partsDirectory()))->toBe([]);
    $this->withHeaders([RequestSends::HEADER => $this->sendToken])->postJson($this->path.'/files/'.$upload->id.'/complete')
        ->assertStatus(422)->assertJsonPath('code', 'upload_not_finished');

    heldSend($this, 'Invoice. '.str_repeat('y', 2000), 'invoice.txt')->assertOk()->assertExactJson(['status' => 'assembling']);
    $lost = RequestUpload::query()->where('status', 'assembling')->sole();
    $this->travel(RequestLinks::ABANDONED_HOURS + 1)->hours();
    app(TempFileSweeper::class)->sweep();
    expect($lost->refresh()->status)->toBe('failed')->and(app(RecordingFiles::class)->namesIn($lost->partsDirectory()))->toBe([]);
});

it('counts a voice note still being finished in the queue among the owner\'s recordings a day', function () {
    config(['echoledger.request_hold_inline_max_bytes' => 1000]);
    $plan = Plan::query()->create(['key' => 'held-queue-one-a-day', 'name' => 'One a day', 'badge' => 'ONE', 'color' => '#7c3aed', 'on_offer' => true,
        'sort_order' => 0, 'features' => array_fill_keys(Plan::FEATURES, true), 'uploads_per_day' => 1]);
    Workspace::query()->findOrFail($this->device->workspace_id)->forceFill(['plan_id' => $plan->id])->save();
    heldFfmpeg('time=00:00:10.00');

    heldSend($this, heldWav(), 'note.wav', ['part' => 'voice_note'])->assertOk()->assertExactJson(['status' => 'assembling']);
    heldStart($this, heldWav(200_000), 'second.wav', ['part' => 'voice_note'])->assertForbidden()
        ->assertJsonPath('code', 'storage_limit_reached')->assertJsonPath('limit', 'uploads_per_day');
});

it('finishes a queued file once: a second run or a late failure leaves the kept file as it is', function () {
    config(['echoledger.request_hold_inline_max_bytes' => 1000]);
    heldSend($this, 'Scope of work. '.str_repeat('x', 2000), 'scope.txt')->assertOk()->assertExactJson(['status' => 'assembling']);
    $upload = RequestUpload::query()->sole();

    $job = new HoldRequestUploadJob($upload->id);
    $job->handle(app(RequestLinks::class));
    $path = $upload->refresh()->path;
    $job->handle(app(RequestLinks::class));
    $job->failed(new RuntimeException('A second worker gave up.'));
    expect($upload->refresh())->status->toBe('ready')->path->toBe($path)
        ->and($job->timeout)->toBeLessThanOrEqual(900);
    $this->withHeaders([RequestSends::HEADER => $this->sendToken])->postJson($this->path.'/files/'.$upload->id.'/complete')
        ->assertOk()->assertExactJson(['status' => 'ready']);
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

it('erases the files held on a link with the account or the workspace it belongs to', function (string $by) {
    heldSend($this, 'Scope of work', 'scope.txt')->assertOk();
    $path = RequestUpload::query()->sole()->path;
    $files = app(RecordingFiles::class);
    expect($files->exists($path))->toBeTrue();

    $user = User::query()->findOrFail($this->device->user_id);
    if ($by === 'account') {
        app(AccountEraser::class)->erase($user);
    } else {
        app(Workspaces::class)->createFor($user, 'Another workspace');
        app(WorkspaceEraser::class)->erase(Workspace::query()->findOrFail($this->device->workspace_id), $user->fresh());
    }

    expect(RequestLink::query()->withoutGlobalScopes()->count())->toBe(0)
        ->and($files->exists($path))->toBeFalse()
        ->and($files->disk()->directoryExists(dirname($path)))->toBeFalse();
})->with(['account', 'workspace']);

it('sweeps a held file no upload points to once it is older than a day, never one still held', function () {
    heldSend($this, 'Scope of work', 'scope.txt')->assertOk();
    $kept = RequestUpload::query()->sole()->path;
    $files = app(RecordingFiles::class);
    $stray = dirname($kept).'/'.Str::ulid()->toBase32().'.elr';
    $files->disk()->put($stray, 'left behind');

    app(TempFileSweeper::class)->sweep();
    expect($files->exists($stray))->toBeTrue();

    // Both files two days old; the held one's send is still open.
    touch($files->disk()->path($stray), now()->subDays(2)->getTimestamp());
    touch($files->disk()->path($kept), now()->subDays(2)->getTimestamp());
    app(TempFileSweeper::class)->sweep();
    expect($files->exists($stray))->toBeFalse()->and($files->exists($kept))->toBeTrue();
});

it('counts a held voice note in the link owner\'s recordings a day, before the message is sent', function () {
    $plan = Plan::query()->create(['key' => 'held-one-a-day', 'name' => 'One a day', 'badge' => 'ONE', 'color' => '#7c3aed', 'on_offer' => true,
        'sort_order' => 0, 'features' => array_fill_keys(Plan::FEATURES, true), 'uploads_per_day' => 1]);
    Workspace::query()->findOrFail($this->device->workspace_id)->forceFill(['plan_id' => $plan->id])->save();
    heldFfmpeg('time=00:00:10.00');

    heldSend($this, heldWav(), 'note.wav', ['part' => 'voice_note'])->assertOk();
    heldStart($this, heldWav(200_000), 'second.wav', ['part' => 'voice_note'])->assertForbidden()
        ->assertJsonPath('code', 'storage_limit_reached')->assertJsonPath('limit', 'uploads_per_day');
    expect(RequestUpload::query()->count())->toBe(1)->and(CaptureSession::acrossPeople()->count())->toBe(0);
    // Files and screenshots are not recordings.
    heldSend($this, heldPng(), 'shot.png', ['part' => 'screenshot'])->assertOk();
});
