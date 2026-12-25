<?php

declare(strict_types=1);

use App\Enums\SessionStatus;
use App\Enums\UploadStatus;
use App\Jobs\FileRequestSubmissionJob;
use App\Models\CaptureSession;
use App\Models\Client;
use App\Models\ClientFile;
use App\Models\Plan;
use App\Models\RequestSubmission;
use App\Models\RequestUpload;
use App\Services\Accounts\AccountEraser;
use App\Services\ClientAi\ClientWorkspace;
use App\Services\InterfaceFlags;
use App\Services\SettingsRepository;
use App\Services\Sharing\RequestSends;
use App\Services\Sharing\RequestSubmissionFiling;
use App\Services\Storage\RecordingFiles;
use App\Services\Storage\StorageMeter;
use App\Services\TempFileSweeper;
use App\Stt\Audio\AudioPrep;
use App\Stt\Support\WavFile;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use League\Flysystem\Filesystem;
use League\Flysystem\Local\LocalFilesystemAdapter;
use League\Flysystem\UnableToCheckFileExistence;
use Tests\Feature\Api\Support\InteractsWithDeviceApi;

uses(InteractsWithDeviceApi::class);

/*
 * docs/API.md "Request messages" (since 2.0.0-cc), "Where the parts go": once a submission is sent, sound and video
 * become recordings (the link's project, else the Inbox); with a project the message (a text file named from the
 * sender), screenshots and documents go to its Files; without one they stay with the submission and count in the
 * maker's storage.
 */

beforeEach(function () {
    Queue::fake();
    config(['echoledger.max_chunk_bytes' => 256 * 1024]);
    [$this->device, $this->token] = $this->enroll(platform: 'android');
    app(InterfaceFlags::class)->set(InterfaceFlags::REQUEST_MESSAGES, false, 0, [], [$this->device->user_id]);
    app()->instance(AudioPrep::class, new AudioPrep(app(SettingsRepository::class), fn (array $args): array => [0, 'time=00:00:12.00']));
    $this->project = Client::factory()->create(['user_id' => $this->device->user_id, 'workspace_id' => $this->device->workspace_id, 'name' => 'Acme']);
});

/** A link (with the project, or without one) and a send on it. */
function filingLink(object $test, bool $withProject): void
{
    $test->path = parse_url($test->asToken($test->token)->postJson('/api/request-links', $withProject ? ['client_id' => $test->project->id] : [])
        ->assertCreated()->json('data.url'), PHP_URL_PATH);
    app('auth')->forgetGuards();
    $test->sendToken = $test->withHeaders(['Authorization' => '', RequestSends::HEADER => ''])->postJson($test->path.'/sends')->assertCreated()->json('data.send_token');
}

function filingUpload(object $test, string $bytes, string $name, array $extra = []): string
{
    app('auth')->forgetGuards();
    $page = $test->withHeaders(['Authorization' => '', RequestSends::HEADER => $test->sendToken]);
    $start = $page->postJson($test->path.'/files', ['name' => $name, 'size' => strlen($bytes), 'sha256' => hash('sha256', $bytes), ...$extra])->assertCreated();
    foreach ($start->json('missing_chunks') as $index) {
        $chunk = substr($bytes, $index * $start->json('chunk_size'), $start->json('chunk_size'));
        $test->call('POST', $test->path.'/files/'.$start->json('upload_id').'/chunks/'.$index, [], [], [], ['CONTENT_TYPE' => 'application/octet-stream',
            'HTTP_ACCEPT' => 'application/json', 'HTTP_UPLOAD_CHUNK_SHA256' => hash('sha256', $chunk), 'HTTP_SEND_TOKEN' => $test->sendToken], $chunk)->assertOk();
    }
    $page->postJson($test->path.'/files/'.$start->json('upload_id').'/complete')->assertOk();

    return (string) $start->json('upload_id');
}

/** A voice note, a document and a screenshot, sent with a message from [$sender]; the submission, not filed yet. */
function filingSend(object $test, ?string $sender = 'Ahmed'): RequestSubmission
{
    $ids = [
        filingUpload($test, WavFile::header(1, 16000, 16, 300_000).random_bytes(300_000), 'note.wav', ['part' => 'voice_note']),
        filingUpload($test, 'Scope of work', 'scope.txt'),
        filingUpload($test, (string) base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg=='), 'shot.png', ['part' => 'screenshot']),
    ];
    app('auth')->forgetGuards();
    $id = $test->withHeaders(['Authorization' => '', RequestSends::HEADER => $test->sendToken])->postJson($test->path.'/submissions', [
        'message_html' => '<p>Here are the <strong>files</strong>.</p>', 'sender_name' => $sender, 'upload_ids' => $ids,
    ])->assertCreated()->json('data.id');
    Queue::assertPushed(FileRequestSubmissionJob::class, fn (FileRequestSubmissionJob $job): bool => $job->submissionId === $id);

    return RequestSubmission::acrossPeople()->findOrFail($id);
}

function filingRun(RequestSubmission $submission): void
{
    (new FileRequestSubmissionJob($submission->id))->handle(app(RequestSubmissionFiling::class));
}

it('files a sent message\'s parts in the link\'s project, once', function () {
    filingLink($this, withProject: true);
    $submission = filingSend($this, 'Ahmed/../x');
    $held = RequestUpload::query()->pluck('path')->all();

    filingRun($submission);
    filingRun($submission->fresh());

    $session = CaptureSession::acrossPeople()->where('request_submission_id', $submission->id)->sole();
    expect($session)->client_id->toBe($this->project->id)->title->toBe('Voice note 1')->origin->toBe(CaptureSession::ORIGIN_REQUESTED)
        ->and($session->status)->not->toBe(SessionStatus::Uploading)
        ->and($session->recordings()->sole()->upload_status)->toBe(UploadStatus::Ready);
    $files = ClientFile::query()->withoutGlobalScopes()->where('request_submission_id', $submission->id)->orderBy('name')->get();
    expect($files->pluck('name')->all())->toBe(['Message from Ahmed .. x.txt', 'scope.txt', 'shot.png'])
        ->and($files->pluck('client_id')->unique()->all())->toBe([$this->project->id])
        ->and($submission->fresh()->message_file_id)->toBe($files->firstWhere('mime', 'text/plain')->id)
        ->and(RequestUpload::query()->whereNotNull('path')->count())->toBe(0);
    foreach ($held as $path) {
        expect(app(RecordingFiles::class)->exists($path))->toBeFalse();
    }
});

it('never files a message again once its maker deleted its file from the project', function () {
    filingLink($this, withProject: true);
    $submission = filingSend($this);
    $job = (new FileRequestSubmissionJob($submission->id))->withFakeQueueInteractions();
    $job->handle(app(RequestSubmissionFiling::class));
    $message = ClientFile::query()->withoutGlobalScopes()->findOrFail($submission->fresh()->message_file_id);

    $this->travel(1)->minutes();
    app(ClientWorkspace::class)->deleteFile($message);
    // The queue's retry; and later the failed job started again by hand (queue:retry), whose tries count from one.
    $job->job->attempts = 2;
    $job->handle(app(RequestSubmissionFiling::class));
    $this->travel(RequestSubmissionFiling::FILING_MINUTES)->minutes();
    $job->job->attempts = 1;
    $job->handle(app(RequestSubmissionFiling::class));

    expect(ClientFile::query()->withoutGlobalScopes()->where('name', 'Message from Ahmed.txt')->count())->toBe(0)
        // Only the project's copy went: the message stays, not taken out.
        ->and($submission->fresh())->message_file_id->toBeNull()->message_removed_at->toBeNull()->message_text->toBe('Here are the files.');
});

it('keeps a message and its files when the project\'s copies are deleted, past Trash\'s time too', function () {
    filingLink($this, withProject: true);
    $submission = filingSend($this);
    filingRun($submission);
    $queued = now();
    $this->travel(1)->minutes();
    $mine = fn () => $this->asToken($this->token);
    $files = '/api/clients/'.$this->project->id.'/files/';
    $upload = RequestUpload::query()->where('name', 'scope.txt')->sole();
    $copy = ClientFile::query()->withoutGlobalScopes()->findOrFail($upload->client_file_id);

    $mine()->deleteJson($files.$submission->fresh()->message_file_id)->assertNoContent();
    $mine()->deleteJson($files.$copy->id)->assertNoContent();
    // Neither comes back into the project by itself, when the queue runs the filing again.
    app(RequestSubmissionFiling::class)->file($submission->fresh(), since: $queued);
    $this->travel(8)->days();
    app(TempFileSweeper::class)->sweep();

    $now = $mine()->getJson('/api/request-submissions/'.$submission->id)->assertOk()->json('data');
    $parts = collect($now['parts'])->keyBy('name');
    expect($now['message_html'])->toBe('<p>Here are the <strong>files</strong>.</p>')->and($now['counts']['files'])->toBe(1)
        ->and($parts['Message from Ahmed.txt'])->toMatchArray(['client_id' => null, 'file_id' => null, 'removed_at' => null])
        ->and($parts['scope.txt'])->toMatchArray(['client_id' => null, 'file_id' => null, 'removed_at' => null])
        ->and($parts['shot.png']['client_id'])->toBe($this->project->id)
        ->and(ClientFile::query()->withoutGlobalScopes()->pluck('name')->all())->toBe(['shot.png']);
    // The document is whole with its message, the project's copy is erased, and the storage counts it once.
    $upload->refresh();
    app(RecordingFiles::class)->decryptToFile((string) $upload->path, $plain = RecordingFiles::tempPath('test'), $upload->id);
    expect(file_get_contents($plain))->toBe('Scope of work')->and(app(RecordingFiles::class)->exists((string) $copy->path))->toBeFalse()
        ->and(app(StorageMeter::class)->count($this->device->user_id)['files'])->toBeGreaterThanOrEqual((int) RequestUpload::query()->where('kind', 'file')->sum('size_bytes'));
    unlink($plain);
    // Its maker can still put it into the project again.
    $mine()->postJson('/api/request-submissions/'.$submission->id.'/move', ['client_id' => $this->project->id, 'part_ids' => [$upload->id]])->assertOk();
    expect(ClientFile::query()->withoutGlobalScopes()->findOrFail($upload->fresh()->client_file_id))->client_id->toBe($this->project->id)->name->toBe('scope.txt');
});

it('gives a message its files back when its project is deleted, and leaves none when the account goes', function () {
    filingLink($this, withProject: true);
    $submission = filingSend($this);
    filingRun($submission);
    $copies = ClientFile::query()->withoutGlobalScopes()->whereNotNull('path')->pluck('path')->all();

    $this->asToken($this->token)->deleteJson('/api/clients/'.$this->project->id)->assertOk();

    $kept = RequestUpload::query()->where('kind', 'file')->pluck('path')->all();
    expect($kept)->toHaveCount(2)->each->toStartWith('request-held/')
        ->and(ClientFile::query()->withoutGlobalScopes()->count())->toBe(0)
        ->and($submission->fresh())->client_id->toBeNull()->message_text->toBe('Here are the files.')->message_removed_at->toBeNull();
    foreach ($copies as $path) {
        expect(app(RecordingFiles::class)->exists((string) $path))->toBeFalse();
    }

    app(AccountEraser::class)->erase($this->device->user);
    foreach ($kept as $path) {
        expect(app(RecordingFiles::class)->exists((string) $path))->toBeFalse();
    }
});

it('deletes a sent file, and a project with one, when its original is gone, and gives one it cannot read back as it is', function (string $harm, string $delete) {
    filingLink($this, withProject: true);
    $submission = filingSend($this);
    filingRun($submission);
    $upload = RequestUpload::query()->where('name', 'scope.txt')->sole();
    $copy = ClientFile::query()->withoutGlobalScopes()->findOrFail($upload->client_file_id);
    $disk = app(RecordingFiles::class)->disk();
    match ($harm) {
        'gone' => $disk->delete((string) $copy->path),
        'broken' => $disk->put((string) $copy->path, substr((string) $disk->get((string) $copy->path), 0, -4)),
        'another file' => $disk->put((string) $copy->path, 'not one of ours'),
    };
    $stored = $harm === 'gone' ? null : $disk->get((string) $copy->path);
    $project = '/api/clients/'.$this->project->id;

    $delete === 'the file'
        ? $this->asToken($this->token)->deleteJson($project.'/files/'.$copy->id)->assertNoContent()
        : $this->asToken($this->token)->deleteJson($project)->assertOk();

    // What is gone cannot go back to its message; anything else goes back, and what is stored is never erased unread.
    expect(ClientFile::query()->withoutGlobalScopes()->whereKey($copy->id)->exists())->toBeFalse()
        ->and($disk->exists((string) $copy->path) ? $disk->get((string) $copy->path) : null)->toBe($stored)
        ->and($upload->fresh())->client_file_id->toBeNull()->path->toBe($harm === 'gone' ? null : $copy->path)
        ->and($submission->fresh()->message_text)->toBe('Here are the files.')
        ->and(RequestUpload::query()->where('name', 'shot.png')->sole()->path !== null)->toBe($delete === 'the project')
        ->and(Client::query()->withoutGlobalScopes()->whereKey($this->project->id)->exists())->toBe($delete === 'the file');
    $this->asToken($this->token)->getJson('/api/request-submissions/'.$submission->id)->assertOk();
})->with(['gone', 'broken', 'another file'])->with(['the file', 'the project']);

it('deletes nothing while the storage does not answer', function () {
    filingLink($this, withProject: true);
    filingRun(filingSend($this));
    $upload = RequestUpload::query()->where('name', 'scope.txt')->sole();
    $silent = new class(app(RecordingFiles::class)->disk()->path('')) extends LocalFilesystemAdapter
    {
        public function fileExists(string $path): bool
        {
            throw UnableToCheckFileExistence::forLocation($path);
        }
    };
    Storage::set('recordings', new FilesystemAdapter(new Filesystem($silent), $silent, ['throw' => true]));

    $this->asToken($this->token)->deleteJson('/api/clients/'.$this->project->id.'/files/'.$upload->client_file_id)->assertServerError();

    expect(ClientFile::query()->withoutGlobalScopes()->whereKey($upload->client_file_id)->exists())->toBeTrue()->and($upload->fresh()->client_file_id)->toBe($upload->client_file_id);
});

it('erases a project\'s sent files with the account, giving none back first', function () {
    filingLink($this, withProject: true);
    filingRun(filingSend($this));

    app(AccountEraser::class)->erase($this->device->user);

    expect(app(RecordingFiles::class)->disk()->allFiles('request-held'))->toBe([])->and(app(RecordingFiles::class)->disk()->allFiles('client-files'))->toBe([]);
});

it('sends recordings to the Inbox and keeps the rest with the submission when the link has no project', function () {
    filingLink($this, withProject: false);
    $submission = filingSend($this, null);
    $kept = RequestUpload::query()->where('kind', 'file')->get();
    // The maker's storage counts what the submission keeps from the moment it is sent.
    expect((int) DB::table('users')->where('id', $this->device->user_id)->value('used_bytes'))->toBe((int) RequestUpload::query()->sum('size_bytes'));

    filingRun($submission);

    expect(CaptureSession::acrossPeople()->where('request_submission_id', $submission->id)->sole()->client_id)->toBeNull()
        ->and(ClientFile::query()->withoutGlobalScopes()->count())->toBe(0)
        ->and($submission->fresh()->message_file_id)->toBeNull()
        ->and(RequestUpload::query()->where('kind', 'file')->whereNotNull('path')->count())->toBe(2)
        ->and(app(StorageMeter::class)->count($this->device->user_id)['files'])->toBe((int) $kept->sum('size_bytes'));
    foreach ($kept as $upload) {
        expect(app(RecordingFiles::class)->exists((string) $upload->path))->toBeTrue();
    }
});

it('names the message\'s file safely from the sender\'s words', function () {
    expect(RequestSubmissionFiling::messageName(null))->toBe('Message.txt')
        ->and(RequestSubmissionFiling::messageName("a\u{202E}b\\c/d\ne"))->toBe('Message from a b c d e.txt')
        ->and(mb_strlen(RequestSubmissionFiling::messageName(str_repeat('ب', 300))))->toBe(100);
});

it('still counts a filed message\'s words kept with its submission when the next message asks for room', function () {
    filingLink($this, withProject: true);
    $message = ['message_html' => '<p><strong>Signed</strong> <em>and</em> <a href="https://example.com/a">sent</a>.</p>'];
    app('auth')->forgetGuards();
    $page = $this->withHeaders(['Authorization' => '', RequestSends::HEADER => $this->sendToken]);
    filingRun($first = RequestSubmission::acrossPeople()->findOrFail($page->postJson($this->path.'/submissions', $message)->assertCreated()->json('data.id')));
    expect($first->fresh()->message_file_id)->not->toBeNull();
    $used = app(StorageMeter::class)->refresh($this->device->user_id);
    $row = (int) DB::table('request_submissions')->selectRaw('LENGTH(message_html) + LENGTH(message_text) AS bytes')->value('bytes');

    // Room for the text file and one message row: the filed one's row still holds its words, so the next has none.
    Plan::personal()->update(['storage_bytes' => $used + $row + 10]);
    $this->sendToken = $this->withHeaders(['Authorization' => '', RequestSends::HEADER => ''])->postJson($this->path.'/sends')->assertCreated()->json('data.send_token');
    $this->withHeaders([RequestSends::HEADER => $this->sendToken])->postJson($this->path.'/submissions', $message)->assertStatus(507)->assertJsonPath('code', 'storage_full');
});

it('files a held document at the storage limit, as its bytes are counted already, but takes no room for new bytes', function () {
    filingLink($this, true);
    $doc = str_repeat('Scope of work. ', 200);
    $id = filingUpload($this, $doc, 'scope.txt');
    app('auth')->forgetGuards();
    $sid = $this->withHeaders(['Authorization' => '', RequestSends::HEADER => $this->sendToken])->postJson($this->path.'/submissions', [
        'message_html' => '<p>Signed.</p>', 'sender_name' => 'Ahmed', 'upload_ids' => [$id],
    ])->assertCreated()->json('data.id');
    // Exactly full with the held document: filing it moves its bytes, the message's file would be new ones.
    Plan::personal()->update(['storage_bytes' => strlen($doc)]);
    app(StorageMeter::class)->refresh($this->device->user_id);

    filingRun($submission = RequestSubmission::acrossPeople()->findOrFail($sid));
    expect(RequestUpload::query()->findOrFail($id)->client_file_id)->not->toBeNull()
        ->and(ClientFile::query()->withoutGlobalScopes()->where('client_id', $this->project->id)->pluck('name')->all())->toBe(['scope.txt'])
        ->and($submission->fresh()->message_file_id)->toBeNull();

    // With room for the message's few bytes, it is filed too.
    Plan::personal()->update(['storage_bytes' => strlen($doc) + 500]);
    filingRun($submission);
    expect($submission->fresh()->message_file_id)->not->toBeNull();
});
