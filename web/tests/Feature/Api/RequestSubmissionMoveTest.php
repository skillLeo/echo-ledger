<?php

declare(strict_types=1);

use App\Jobs\FileRequestSubmissionJob;
use App\Models\CaptureSession;
use App\Models\Client;
use App\Models\ClientFile;
use App\Models\RequestSubmission;
use App\Models\RequestUpload;
use App\Services\InterfaceFlags;
use App\Services\SettingsRepository;
use App\Services\Sharing\RequestSubmissionFiling;
use App\Services\Storage\RecordingFiles;
use App\Services\TempFileSweeper;
use App\Stt\Audio\AudioPrep;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Api\Support\InteractsWithDeviceApi;

uses(InteractsWithDeviceApi::class);

require_once __DIR__.'/Support/request_submission_helpers.php';

/*
 * docs/API.md "Request messages" (since 2.0.0-cc): POST /api/request-submissions/{id}/move takes the whole submission
 * (its project and every part that is where it is) or only the parts named to one of the maker's projects, or none.
 */

beforeEach(function () {
    Queue::fake();
    config(['echoledger.max_chunk_bytes' => 256 * 1024]);
    [$this->device, $this->token] = $this->enroll(platform: 'android');
    app(InterfaceFlags::class)->set(InterfaceFlags::REQUEST_MESSAGES, false, 0, [], [$this->device->user_id]);
    app()->instance(AudioPrep::class, new AudioPrep(app(SettingsRepository::class), fn (array $args): array => [0, 'time=00:00:12.00']));
    $mine = ['user_id' => $this->device->user_id, 'workspace_id' => $this->device->workspace_id];
    $this->project = Client::factory()->create([...$mine, 'name' => 'Acme']);
    $this->other = Client::factory()->create([...$mine, 'name' => 'Beta']);
    ownerLink($this, withProject: true);
});

/** Where each part of the answer's submission is, by kind: its project's id, or null. */
function partPlaces(array $submission): array
{
    return collect($submission['parts'])->mapWithKeys(fn (array $part): array => [$part['kind'] => $part['client_id']])->all();
}

function moveSubmission(object $test, RequestSubmission $submission, ?string $to, ?array $parts = null): TestResponse
{
    return ownerApi($test)->postJson("/api/request-submissions/{$submission->id}/move", ['client_id' => $to, ...($parts !== null ? ['part_ids' => $parts] : [])]);
}

/** Each part in [$where], by kind. */
function allIn(?string $where): array
{
    return ['message' => $where, 'voice_note' => $where, 'file' => $where, 'screenshot' => $where];
}

it('moves a whole submission to another project, then to none, then back', function () {
    $submission = ownerSend($this);
    $before = ClientFile::query()->withoutGlobalScopes()->pluck('path', 'id')->all();

    $moved = moveSubmission($this, $submission, $this->other->id)->assertOk()->json('data');
    expect($moved['client_id'])->toBe($this->other->id)
        ->and(partPlaces($moved))->toBe(allIn($this->other->id))
        ->and(CaptureSession::acrossPeople()->sole())->client_id->toBe($this->other->id)->filed_by->toBe(CaptureSession::FILED_BY_USER);
    // The same files, stored again under the project; their old copies gone.
    $files = app(RecordingFiles::class);
    foreach (ClientFile::query()->withoutGlobalScopes()->get() as $file) {
        expect($before)->toHaveKey($file->id)
            ->and($file->path)->toStartWith('client-files/'.$this->other->id.'/')
            ->and($files->exists((string) $file->path))->toBeTrue()
            ->and($files->exists($before[$file->id]))->toBeFalse();
    }
    $scope = ClientFile::query()->withoutGlobalScopes()->where('name', 'scope.txt')->sole();
    $plain = RecordingFiles::tempPath('test');
    $files->decryptToFile((string) $scope->path, $plain, $scope->id);
    expect(file_get_contents($plain))->toBe('Scope of work');
    @unlink($plain);

    $none = moveSubmission($this, $submission, null)->assertOk()->json('data');
    expect($none['client_id'])->toBeNull()
        ->and(partPlaces($none))->toBe(allIn(null))
        ->and($none['counts'])->toBe(['voice_notes' => 1, 'recordings' => 0, 'screenshots' => 1, 'files' => 1])
        ->and(ClientFile::query()->withoutGlobalScopes()->count())->toBe(0)
        ->and(RequestUpload::query()->where('kind', 'file')->whereNotNull('path')->whereNull('removed_at')->count())->toBe(2);

    $back = moveSubmission($this, $submission, $this->project->id)->assertOk()->json('data');
    expect(partPlaces($back))->toBe(allIn($this->project->id))
        ->and(ClientFile::query()->withoutGlobalScopes()->where('client_id', $this->project->id)->count())->toBe(3)
        ->and(RequestUpload::query()->whereNotNull('path')->count())->toBe(0);
});

it('moves only the parts named, and a whole move later takes along only what is where the submission is', function () {
    $submission = ownerSend($this);
    $document = RequestUpload::query()->where('request_submission_id', $submission->id)->where('name', 'scope.txt')->sole();

    $some = moveSubmission($this, $submission, $this->other->id, [$document->id, 'message'])->assertOk()->json('data');
    expect($some['client_id'])->toBe($this->project->id)
        ->and(partPlaces($some))->toBe(['message' => $this->other->id, 'voice_note' => $this->project->id, 'file' => $this->other->id, 'screenshot' => $this->project->id]);

    $third = Client::factory()->create(['user_id' => $this->device->user_id, 'workspace_id' => $this->device->workspace_id]);
    $whole = moveSubmission($this, $submission, $third->id)->assertOk()->json('data');
    expect($whole['client_id'])->toBe($third->id)
        ->and(partPlaces($whole))->toBe(['message' => $this->other->id, 'voice_note' => $third->id, 'file' => $this->other->id, 'screenshot' => $third->id]);
});

it('keeps a part moved back to the submission there when a voice note is put back', function () {
    $submission = ownerSend($this, file: false);
    $voice = RequestUpload::query()->where('request_submission_id', $submission->id)->where('part', 'voice_note')->sole();
    $document = RequestUpload::query()->where('request_submission_id', $submission->id)->where('name', 'scope.txt')->sole();
    ownerApi($this)->deleteJson("/api/request-submissions/{$submission->id}/parts/{$voice->id}")->assertOk();
    (new FileRequestSubmissionJob($submission->id))->handle(app(RequestSubmissionFiling::class));
    moveSubmission($this, $submission, null, [$document->id])->assertOk();

    ownerApi($this)->postJson("/api/request-submissions/{$submission->id}/parts/{$voice->id}/restore")->assertOk();
    Queue::pushed(FileRequestSubmissionJob::class)->last()->handle(app(RequestSubmissionFiling::class));

    $now = ownerApi($this)->getJson("/api/request-submissions/{$submission->id}")->assertOk()->json('data');
    expect(partPlaces($now))->toBe(['message' => $this->project->id, 'voice_note' => $this->project->id, 'file' => null, 'screenshot' => $this->project->id]);
});

it('gives a part moved back to the submission a copy under a key of its own, which the sweep keeps', function () {
    $submission = ownerSend($this, file: false);
    $document = RequestUpload::query()->where('request_submission_id', $submission->id)->where('name', 'scope.txt')->sole();
    $first = (string) $document->path;
    (new FileRequestSubmissionJob($submission->id))->handle(app(RequestSubmissionFiling::class));
    moveSubmission($this, $submission, null, [$document->id])->assertOk();

    $held = (string) $document->fresh()->path;
    $files = app(RecordingFiles::class);
    // Two days old: the sweep erases a held file no upload points to, never one still held.
    touch($files->disk()->path($held), now()->subDays(2)->getTimestamp());
    app(TempFileSweeper::class)->sweep();

    expect($held)->not->toBe($first)->toStartWith(dirname($first).'/')
        ->and($files->exists($first))->toBeFalse()
        ->and($files->exists($held))->toBeTrue();
    $plain = RecordingFiles::tempPath('test');
    $files->decryptToFile($held, $plain, $document->id);
    expect(file_get_contents($plain))->toBe('Scope of work');
    @unlink($plain);
});

it('moves the rest when a file\'s stored original is gone or cannot be read', function (string $harm) {
    $submission = ownerSend($this);
    $scope = ClientFile::query()->withoutGlobalScopes()->where('name', 'scope.txt')->sole();
    $kept = (string) $scope->path;
    $disk = app(RecordingFiles::class)->disk();
    $harm === 'gone' ? $disk->delete($kept) : $disk->put($kept, substr((string) $disk->get($kept), 0, -4));

    // To a project: the file goes along as it is, and what is stored of it is neither copied nor erased.
    $moved = moveSubmission($this, $submission, $this->other->id)->assertOk()->json('data');
    expect(partPlaces($moved))->toBe(allIn($this->other->id))
        ->and($scope->fresh())->client_id->toBe($this->other->id)->path->toBe($kept)
        ->and($disk->exists($kept))->toBe($harm === 'broken')
        ->and($disk->allFiles('client-files/'.$this->other->id))->toHaveCount(2);

    // Back to the submission alone: one that is gone stays in its project; one that cannot be read goes back as it is.
    $none = moveSubmission($this, $submission, null)->assertOk()->json('data');
    expect(partPlaces($none))->toBe($harm === 'gone' ? [...allIn(null), 'file' => $this->other->id] : allIn(null))
        ->and($scope->fresh()?->path)->toBe($harm === 'gone' ? $kept : null)
        ->and($disk->exists($kept))->toBe($harm === 'broken');

    // And once more to a project: what cannot be read stays with the submission, and the others are filed.
    $again = moveSubmission($this, $submission, $this->project->id)->assertOk()->json('data');
    expect(partPlaces($again))->toBe([...allIn($this->project->id), 'file' => $harm === 'gone' ? $this->other->id : null])->and($disk->exists($kept))->toBe($harm === 'broken');
})->with(['gone', 'broken']);

it('refuses a project not the maker\'s, an archived one, a part not in the submission and one in Trash, moving nothing', function () {
    $submission = ownerSend($this);
    $document = RequestUpload::query()->where('request_submission_id', $submission->id)->where('name', 'scope.txt')->sole();

    moveSubmission($this, $submission, Client::factory()->create()->id)->assertNotFound()->assertJsonPath('code', 'client_not_found');
    moveSubmission($this, $submission, (string) Str::ulid())->assertNotFound()->assertJsonPath('code', 'client_not_found');
    $archived = Client::factory()->create(['user_id' => $this->device->user_id, 'workspace_id' => $this->device->workspace_id, 'archived_at' => now()]);
    moveSubmission($this, $submission, $archived->id)->assertStatus(409)->assertJsonPath('code', 'project_archived');
    moveSubmission($this, $submission, $this->other->id, ['message', (string) Str::ulid()])->assertNotFound()->assertJsonPath('code', 'not_found');
    ownerApi($this)->deleteJson("/api/request-submissions/{$submission->id}/parts/{$document->id}")->assertOk();
    moveSubmission($this, $submission, $this->other->id, ['message', $document->id])->assertStatus(409)->assertJsonPath('code', 'part_removed');
    ownerApi($this)->postJson("/api/request-submissions/{$submission->id}/move", ['part_ids' => ['message']])->assertUnprocessable();

    $now = ownerApi($this)->getJson("/api/request-submissions/{$submission->id}")->assertOk()->json('data');
    expect($now['client_id'])->toBe($this->project->id)
        ->and(partPlaces($now))->toBe(['message' => $this->project->id, 'voice_note' => $this->project->id, 'file' => null, 'screenshot' => $this->project->id]);
    // A whole move leaves the part in Trash with the submission.
    $whole = moveSubmission($this, $submission, $this->other->id)->assertOk()->json('data');
    expect(partPlaces($whole))->toBe(['message' => $this->other->id, 'voice_note' => $this->other->id, 'file' => null, 'screenshot' => $this->other->id]);
});

it('leaves parts its maker moved back to the submission there when the queue runs the filing again', function () {
    $submission = ownerSend($this, file: false);
    $run = (new FileRequestSubmissionJob($submission->id))->withFakeQueueInteractions();
    $run->handle(app(RequestSubmissionFiling::class));
    $doc = RequestUpload::query()->where('request_submission_id', $submission->id)->where('name', 'scope.txt')->sole();
    $this->travel(5)->seconds();
    moveSubmission($this, $submission, null, [$doc->id, 'message'])->assertOk();

    // The queue's retry of that run (as after a part that failed) files only what has not changed since it was queued.
    $run->job->attempts = 2;
    $run->handle(app(RequestSubmissionFiling::class));
    expect($doc->fresh())->client_file_id->toBeNull()->path->not->toBeNull()
        ->and($submission->fresh()->message_file_id)->toBeNull();
});

it('files what a run started before a move still holds where the submission is now', function (bool $toNone) {
    $submission = ownerSend($this, file: false);
    $started = $submission->fresh();
    moveSubmission($this, $submission, $toNone ? null : $this->other->id)->assertOk();

    app(RequestSubmissionFiling::class)->file($started);
    // Moved to none: the voice note is in the Inbox, the rest stays with the submission.
    expect(partPlaces(ownerApi($this)->getJson("/api/request-submissions/{$submission->id}")->assertOk()->json('data')))
        ->toBe(allIn($toNone ? null : $this->other->id));
})->with(['to another project' => false, 'to none' => true]);
