<?php

declare(strict_types=1);

use App\Jobs\FileRequestSubmissionJob;
use App\Models\Client;
use App\Models\ClientFile;
use App\Models\RequestUpload;
use App\Models\StorageDeletion;
use App\Services\InterfaceFlags;
use App\Services\SettingsRepository;
use App\Services\Sharing\RequestSubmissionFiling;
use App\Services\Storage\RecordingFiles;
use App\Services\TempFileSweeper;
use App\Stt\Audio\AudioPrep;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Sleep;
use Tests\Feature\Api\Support\InteractsWithDeviceApi;
use Tests\Feature\Storage\Support\FakeS3Server;

uses(InteractsWithDeviceApi::class);

require_once __DIR__.'/../Api/Support/request_submission_helpers.php';

/*
 * Request messages (docs/API.md, since 2.0.0-cc) with the files in a bucket (RECORDINGS_DRIVER=s3): a delete the bucket
 * refused waits for its retry (storage_deletions), and that retry must never take a copy written since.
 */

beforeEach(function () {
    Sleep::fake();
    Queue::fake();
    config(['echoledger.max_chunk_bytes' => 256 * 1024]);
    $this->bucket = FakeS3Server::install();
    [$this->device, $this->token] = $this->enroll(platform: 'android');
    app(InterfaceFlags::class)->set(InterfaceFlags::REQUEST_MESSAGES, false, 0, [], [$this->device->user_id]);
    app()->instance(AudioPrep::class, new AudioPrep(app(SettingsRepository::class), fn (array $args): array => [0, 'time=00:00:12.00']));
    $mine = ['user_id' => $this->device->user_id, 'workspace_id' => $this->device->workspace_id];
    $this->project = Client::factory()->create([...$mine, 'name' => 'Acme']);
    $this->other = Client::factory()->create([...$mine, 'name' => 'Beta']);
});

/** The words of the stored file at [$path], bound to [$aad]. */
function s3SubmissionPlain(string $path, string $aad): string
{
    $plain = RecordingFiles::tempPath('test');
    try {
        app(RecordingFiles::class)->decryptToFile($path, $plain, $aad);

        return (string) file_get_contents($plain);
    } finally {
        @unlink($plain);
    }
}

/** One part of the submission moved to [$to] (a project's id, or null: back to the submission). */
function s3SubmissionMove(object $test, string $submission, ?string $to, string $part): void
{
    ownerApi($test)->postJson("/api/request-submissions/{$submission}/move", ['client_id' => $to, 'part_ids' => [$part]])->assertOk();
}

it('keeps a file written again under a key whose earlier delete the bucket refused', function () {
    $files = app(RecordingFiles::class);
    $plain = RecordingFiles::tempPath('test');
    file_put_contents($plain, 'First words');
    $files->encryptInto($plain, 'client-files/p/f.elr', 'f');
    $this->bucket->failNext('DELETE', 503, 3);
    $files->erase('client-files/p/f.elr');
    expect(StorageDeletion::query()->sole()->path)->toBe('client-files/p/f.elr');

    file_put_contents($plain, 'Second words');
    $files->encryptInto($plain, 'client-files/p/f.elr', 'f');
    @unlink($plain);
    $this->travel(RecordingFiles::FIRST_RETRY_MINUTES + 1)->minutes();
    $files->retryErasures();

    expect(StorageDeletion::query()->count())->toBe(0)
        ->and(s3SubmissionPlain('client-files/p/f.elr', 'f'))->toBe('Second words');
});

it('leaves a file written again while a retry run is under way', function () {
    $files = app(RecordingFiles::class);
    $plain = RecordingFiles::tempPath('test');
    file_put_contents($plain, 'Kept words');
    StorageDeletion::query()->create(['path' => 'client-files/p/a.elr', 'next_attempt_at' => now()->subMinutes(2)]);
    StorageDeletion::query()->create(['path' => 'client-files/p/b.elr', 'next_attempt_at' => now()->subMinute()]);
    // As the first delete goes through, another request writes the second key again (a file moved back).
    StorageDeletion::deleted(function (StorageDeletion $deletion) use ($files, $plain): void {
        if ($deletion->path === 'client-files/p/a.elr') {
            $files->encryptInto($plain, 'client-files/p/b.elr', 'b');
        }
    });

    expect($files->retryErasures())->toBe(1);
    @unlink($plain);

    expect(StorageDeletion::query()->count())->toBe(0)
        ->and(s3SubmissionPlain('client-files/p/b.elr', 'b'))->toBe('Kept words');
});

it('keeps a file moved back to a project after the bucket refused to delete the copy it had there', function () {
    ownerLink($this, withProject: true);
    $submission = ownerSend($this);
    $document = RequestUpload::query()->where('request_submission_id', $submission->id)->where('name', 'scope.txt')->sole();
    $file = ClientFile::query()->withoutGlobalScopes()->findOrFail($document->client_file_id);
    $first = (string) $file->path;

    // To Beta while the bucket refuses to delete the copy in Acme: that delete waits for its retry.
    $this->bucket->failNext('DELETE', 503, 3, $first);
    s3SubmissionMove($this, $submission->id, $this->other->id, $document->id);
    expect(StorageDeletion::query()->pluck('path')->all())->toBe([$first]);

    // Back to Acme, then the retry runs.
    s3SubmissionMove($this, $submission->id, $this->project->id, $document->id);
    $this->travel(RecordingFiles::FIRST_RETRY_MINUTES + 1)->minutes();
    app(RecordingFiles::class)->retryErasures();

    $file->refresh();
    expect($file->client_id)->toBe($this->project->id)
        ->and(s3SubmissionPlain((string) $file->path, $file->id))->toBe('Scope of work')
        ->and($file->path)->not->toBe($first)->toStartWith('client-files/'.$this->project->id.'/')
        ->and($this->bucket->keys('client-files/'.$this->project->id.'/'))->toContain($file->path)->not->toContain($first)
        ->and($this->bucket->keys('client-files/'.$this->other->id.'/'))->toBe([])
        ->and(StorageDeletion::query()->count())->toBe(0);
});

it('keeps a file moved back to its submission after the bucket refused to delete the copy the submission held', function () {
    ownerLink($this, withProject: true);
    $submission = ownerSend($this, file: false);
    $document = RequestUpload::query()->where('request_submission_id', $submission->id)->where('name', 'scope.txt')->sole();
    $held = (string) $document->path;

    // Filed while the bucket refuses to delete the copy the submission held: that delete waits for its retry.
    $this->bucket->failNext('DELETE', 503, 3, $held);
    (new FileRequestSubmissionJob($submission->id))->handle(app(RequestSubmissionFiling::class));
    expect($document->fresh()->client_file_id)->not->toBeNull()
        ->and(StorageDeletion::query()->pluck('path')->all())->toBe([$held]);

    // Back with the submission; hours later the sweep runs the retry and looks at the held files.
    s3SubmissionMove($this, $submission->id, null, $document->id);
    $this->travel(2)->hours();
    app(TempFileSweeper::class)->sweep();

    $document->refresh();
    expect($document->client_file_id)->toBeNull()
        ->and(s3SubmissionPlain((string) $document->path, $document->id))->toBe('Scope of work')
        ->and($document->path)->not->toBe($held)->toStartWith(dirname($held).'/')
        ->and($this->bucket->keys('request-held/'))->toBe([$document->path])
        ->and(StorageDeletion::query()->count())->toBe(0);
});
