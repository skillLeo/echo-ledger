<?php

declare(strict_types=1);

use App\Jobs\FileRequestSubmissionJob;
use App\Models\CaptureSession;
use App\Models\Client;
use App\Models\ClientFact;
use App\Models\ClientFile;
use App\Models\ClientTopic;
use App\Models\RequestSubmission;
use App\Models\RequestUpload;
use App\Services\CredentialVault;
use App\Services\InterfaceFlags;
use App\Services\Madad\ProjectFacts;
use App\Services\RecordingCipher;
use App\Services\SettingsRepository;
use App\Services\Sharing\RequestSubmissionChanges;
use App\Services\Sharing\RequestSubmissionFiling;
use App\Services\Storage\RecordingFiles;
use App\Services\TempFileSweeper;
use App\Stt\Audio\AudioPrep;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Feature\Api\Support\InteractsWithDeviceApi;

uses(InteractsWithDeviceApi::class);

require_once __DIR__.'/Support/request_submission_helpers.php';
require_once __DIR__.'/../Madad/Support/paper_world.php';

/*
 * docs/API.md "Request messages" (since 2.0.0-cc): DELETE /api/request-submissions/{id}/parts/{part} takes one part out
 * to Trash for its time (a recording as any recording; the message, a screenshot or a document out of the project's
 * Files, kept with the submission); POST …/restore puts it back where the submission is, `410 restore_expired` after.
 */

beforeEach(function () {
    Queue::fake();
    config(['echoledger.max_chunk_bytes' => 256 * 1024]);
    [$this->device, $this->token] = $this->enroll(platform: 'android');
    app(InterfaceFlags::class)->set(InterfaceFlags::REQUEST_MESSAGES, false, 0, [], [$this->device->user_id]);
    app()->instance(AudioPrep::class, new AudioPrep(app(SettingsRepository::class), fn (array $args): array => [0, 'time=00:00:12.00']));
    $this->project = Client::factory()->create(['user_id' => $this->device->user_id, 'workspace_id' => $this->device->workspace_id, 'name' => 'Acme']);
    ownerLink($this, withProject: true);
});

/** The part of [$kind] in the answer's submission. */
function partOf(array $submission, string $kind): array
{
    return collect($submission['parts'])->firstWhere('kind', $kind);
}

function partsUrl(RequestSubmission $submission, string $part, bool $restore = false): string
{
    return "/api/request-submissions/{$submission->id}/parts/{$part}".($restore ? '/restore' : '');
}

it('takes a document out of the project\'s Files to Trash, and puts it back', function () {
    $submission = ownerSend($this);
    $upload = RequestUpload::query()->where('request_submission_id', $submission->id)->where('name', 'scope.txt')->sole();
    $filed = $upload->client_file_id;

    $out = ownerApi($this)->deleteJson(partsUrl($submission, $upload->id))->assertOk()->json('data');
    expect(partOf($out, 'file'))->toMatchArray(['file_id' => null, 'client_id' => null])
        ->and(partOf($out, 'file')['removed_at'])->not->toBeNull()
        ->and($out['counts']['files'])->toBe(0)
        ->and(ClientFile::query()->withoutGlobalScopes()->find($filed))->toBeNull();
    $held = (string) $upload->fresh()->path;
    $plain = RecordingFiles::tempPath('test');
    app(RecordingFiles::class)->decryptToFile($held, $plain, $upload->id);
    expect(file_get_contents($plain))->toBe('Scope of work');
    @unlink($plain);
    // Taken out again: as it is.
    ownerApi($this)->deleteJson(partsUrl($submission, $upload->id))->assertOk();

    $back = ownerApi($this)->postJson(partsUrl($submission, $upload->id, restore: true))->assertOk()->json('data');
    expect(partOf($back, 'file'))->toMatchArray(['client_id' => $this->project->id, 'removed_at' => null])
        ->and(partOf($back, 'file')['file_id'])->not->toBeNull()
        ->and($back['counts']['files'])->toBe(1)
        ->and($upload->fresh()->path)->toBeNull()
        ->and(app(RecordingFiles::class)->exists($held))->toBeFalse();
    // Put back again: as it is.
    ownerApi($this)->postJson(partsUrl($submission, $upload->id, restore: true))->assertOk();
});

/** What a document of a request says about a price, found in it as the paper reader finds it. */
function partsRead(object $test, ClientFile $file): ProjectFacts
{
    config(['madad.open' => true]);
    app(InterfaceFlags::class)->set(InterfaceFlags::MD_PEOPLE, true, 0, [], [], 'everyone');
    app(CredentialVault::class)->put('anthropic', 'api_key', 'sk-ant-test-1234567890');
    $plain = RecordingFiles::tempPath('test');
    file_put_contents($plain, 'The website is 5,000 riyals.');
    app(RecordingFiles::class)->encryptInto($plain, (string) $file->path, $file->id);
    @unlink($plain);
    $w = ['client' => $test->project->refresh(), 'user' => $test->device->user];
    readPaper($w, $file, paperReader(new PaperModel));
    // Strict since 29 December: it was `ok`, now every price of a paper waits for the person's look. No screen offers that yet, so it is done here
    // by hand: what waits is shown nowhere, and then nobody could see here whether it was forgotten.
    expect(paperFacts($file))->toBe(['L1 website-price 5000 waiting']);
    ClientFact::query()->withoutGlobalScopes()->where('client_file_id', $file->id)->update(['proof_state' => 'ok']);

    return ProjectFacts::of($test->project->id, (int) $test->project->workspace_id, (int) $test->device->user_id);
}

it('takes along at once what a document said when it leaves the project', function (string $name, bool $isOpen, Closure $leave) {
    $submission = ownerSend($this);
    $file = ClientFile::query()->withoutGlobalScopes()->where('request_submission_id', $submission->id)->where('name', $name)->sole();
    $door = partsRead($this, $file);
    expect($door->facts())->toHaveCount(1);
    config(['madad.open' => $isOpen]);

    $leave($this, $submission->fresh(), $file);

    expect(ClientFile::query()->withoutGlobalScopes()->whereKey($file->id)->exists())->toBeFalse()
        ->and($door->facts())->toBe([])->and(paperState($file))->toBeNull()
        ->and(ClientTopic::query()->withoutGlobalScopes()->where('client_id', $this->project->id)->count())->toBe(0);
})->with([
    'the document, to Trash' => ['scope.txt', true],
    'the document, while Madad is shut' => ['scope.txt', false],
    'the message' => ['Message from Ahmed.txt', true],
])->with([
    'one part' => [fn (object $test, RequestSubmission $submission, ClientFile $file) => app(RequestSubmissionChanges::class)
        ->removePart($submission, RequestUpload::query()->where('client_file_id', $file->id)->value('id') ?? 'message', $test->device->user)],
    'all of it, back to its message' => [fn (object $test, RequestSubmission $submission) => app(RequestSubmissionChanges::class)->move($submission, null, null, $test->device->user)],
]);

it('forgets nothing of a document that stays in the project after all', function () {
    $submission = ownerSend($this);
    $file = ClientFile::query()->withoutGlobalScopes()->where('request_submission_id', $submission->id)->where('name', 'Message from Ahmed.txt')->sole();
    $door = partsRead($this, $file);

    expect(fn () => DB::transaction(function () use ($submission): void {
        app(RequestSubmissionChanges::class)->removePart($submission, 'message', $this->device->user);
        throw new RuntimeException('not saved');
    }))->toThrow(RuntimeException::class, 'not saved');

    expect($door->facts())->toHaveCount(1)->and(paperState($file)['state'])->toBe('read');
});

it('takes a document out for good when its stored original is gone', function () {
    $submission = ownerSend($this);
    $upload = RequestUpload::query()->where('request_submission_id', $submission->id)->where('name', 'scope.txt')->sole();
    $filed = ClientFile::query()->withoutGlobalScopes()->findOrFail($upload->client_file_id);
    $disk = app(RecordingFiles::class)->disk();
    $disk->delete((string) $filed->path);

    $out = ownerApi($this)->deleteJson(partsUrl($submission, $upload->id))->assertOk()->json('data');
    expect(partOf($out, 'file'))->toMatchArray(['file_id' => null, 'client_id' => null])
        ->and(partOf($out, 'file')['removed_at'])->not->toBeNull()
        ->and($out['counts']['files'])->toBe(0)
        ->and(ClientFile::query()->withoutGlobalScopes()->find($filed->id))->toBeNull()
        ->and($upload->fresh()->path)->toBeNull();
    ownerApi($this)->postJson(partsUrl($submission, $upload->id, restore: true))->assertStatus(410)->assertJsonPath('code', 'restore_expired');
});

it('erases nothing of a document it cannot read, and puts it back once it can', function () {
    $submission = ownerSend($this);
    $upload = RequestUpload::query()->where('request_submission_id', $submission->id)->where('name', 'scope.txt')->sole();
    $filed = ClientFile::query()->withoutGlobalScopes()->findOrFail($upload->client_file_id);
    $stored = (string) $filed->path;
    $disk = app(RecordingFiles::class)->disk();
    $sealed = (string) $disk->get($stored);

    // The server runs with another key for a while: every file looks broken.
    $right = config('echoledger.recordings_key');
    config(['echoledger.recordings_key' => RecordingCipher::generateKey()]);
    $out = ownerApi($this)->deleteJson(partsUrl($submission, $upload->id))->assertOk()->json('data');
    expect(partOf($out, 'file'))->toMatchArray(['file_id' => null, 'client_id' => null])
        ->and(partOf($out, 'file')['removed_at'])->not->toBeNull()
        ->and($out['counts']['files'])->toBe(0)
        ->and(ClientFile::query()->withoutGlobalScopes()->find($filed->id))->toBeNull()
        ->and($disk->get($stored))->toBe($sealed);
    ownerApi($this)->postJson(partsUrl($submission, $upload->id, restore: true))->assertStatus(410)->assertJsonPath('code', 'restore_expired');
    expect($upload->fresh()->removed_at)->not->toBeNull()->and($disk->get($stored))->toBe($sealed);

    config(['echoledger.recordings_key' => $right]);
    $back = ownerApi($this)->postJson(partsUrl($submission, $upload->id, restore: true))->assertOk()->json('data');
    $again = ClientFile::query()->withoutGlobalScopes()->findOrFail($upload->fresh()->client_file_id);
    $plain = RecordingFiles::tempPath('test');
    app(RecordingFiles::class)->decryptToFile((string) $again->path, $plain, $again->id);
    expect(partOf($back, 'file'))->toMatchArray(['client_id' => $this->project->id, 'removed_at' => null])
        ->and(hash_file('sha256', $plain))->toBe($upload->sha256)
        ->and($disk->exists($stored))->toBeFalse();
    @unlink($plain);
});

it('erases a document it cannot read once Trash\'s time is over', function () {
    $submission = ownerSend($this);
    $upload = RequestUpload::query()->where('request_submission_id', $submission->id)->where('name', 'scope.txt')->sole();
    $stored = (string) ClientFile::query()->withoutGlobalScopes()->findOrFail($upload->client_file_id)->path;
    $disk = app(RecordingFiles::class)->disk();
    $disk->put($stored, substr((string) $disk->get($stored), 0, -4));
    ownerApi($this)->deleteJson(partsUrl($submission, $upload->id))->assertOk();
    app(TempFileSweeper::class)->sweep();
    expect($disk->exists($stored))->toBeTrue();

    $this->travel(CaptureSession::binHours() + 1)->hours();
    app(TempFileSweeper::class)->sweep();
    expect($disk->exists($stored))->toBeFalse()->and($upload->fresh()->path)->toBeNull();
});

it('takes the message and a voice note out and puts them back', function () {
    $submission = ownerSend($this);
    $voice = RequestUpload::query()->where('request_submission_id', $submission->id)->where('part', 'voice_note')->sole();
    $session = CaptureSession::acrossPeople()->where('request_submission_id', $submission->id)->sole();

    $out = ownerApi($this)->deleteJson(partsUrl($submission, 'message'))->assertOk()->json('data');
    expect(partOf($out, 'message'))->toMatchArray(['file_id' => null, 'client_id' => null])
        ->and(ClientFile::query()->withoutGlobalScopes()->whereKey($submission->message_file_id)->exists())->toBeFalse();
    $out = ownerApi($this)->deleteJson(partsUrl($submission, $voice->id))->assertOk()->json('data');
    expect($session->fresh()->trashed())->toBeTrue()->and(partOf($out, 'voice_note')['removed_at'])->not->toBeNull()
        ->and($out['counts']['voice_notes'])->toBe(0);

    $back = ownerApi($this)->postJson(partsUrl($submission, 'message', restore: true))->assertOk()->json('data');
    expect(partOf($back, 'message'))->toMatchArray(['client_id' => $this->project->id, 'removed_at' => null]);
    $back = ownerApi($this)->postJson(partsUrl($submission, $voice->id, restore: true))->assertOk()->json('data');
    expect($session->fresh()->trashed())->toBeFalse()->and(partOf($back, 'voice_note')['removed_at'])->toBeNull();
});

it('cannot put a part back once Trash\'s time is over, and then erases it', function () {
    $submission = ownerSend($this);
    $upload = RequestUpload::query()->where('request_submission_id', $submission->id)->where('name', 'scope.txt')->sole();
    ownerApi($this)->deleteJson(partsUrl($submission, $upload->id))->assertOk();
    ownerApi($this)->deleteJson(partsUrl($submission, 'message'))->assertOk();
    $held = (string) $upload->fresh()->path;

    $this->travel(CaptureSession::binHours() + 1)->hours();
    ownerApi($this)->postJson(partsUrl($submission, $upload->id, restore: true))->assertStatus(410)->assertJsonPath('code', 'restore_expired');
    ownerApi($this)->postJson(partsUrl($submission, 'message', restore: true))->assertStatus(410)->assertJsonPath('code', 'restore_expired');

    app(TempFileSweeper::class)->sweep();
    expect($upload->fresh()->path)->toBeNull()->and(app(RecordingFiles::class)->exists($held))->toBeFalse()
        ->and($submission->fresh())->message_text->toBeNull()->message_html->toBeNull();
});

it('cannot put a voice note back once Trash has purged its recording', function () {
    $submission = ownerSend($this);
    $voice = RequestUpload::query()->where('request_submission_id', $submission->id)->where('part', 'voice_note')->sole();
    ownerApi($this)->deleteJson(partsUrl($submission, $voice->id))->assertOk();
    CaptureSession::acrossPeople()->withTrashed()->where('request_submission_id', $submission->id)->sole()->forceDelete();

    ownerApi($this)->postJson(partsUrl($submission, $voice->id, restore: true))->assertStatus(410)->assertJsonPath('code', 'restore_expired');
});

it('answers 404 for a part not in the submission, and never files a part taken out before its turn', function () {
    $submission = ownerSend($this, file: false);
    ownerApi($this)->deleteJson(partsUrl($submission, '01ARZ3NDEKTSV4RRFFQ69G5FAV'))->assertNotFound()->assertJsonPath('code', 'not_found');
    $other = RequestSubmission::acrossPeople()->create(['request_link_id' => $submission->request_link_id, 'workspace_id' => $submission->workspace_id,
        'user_id' => $submission->user_id, 'message_chars' => 0]);
    ownerApi($this)->deleteJson(partsUrl($other, 'message'))->assertNotFound();
    $document = RequestUpload::query()->where('request_submission_id', $submission->id)->where('name', 'scope.txt')->sole();
    ownerApi($this)->deleteJson(partsUrl($submission, $document->id))->assertOk();

    (new FileRequestSubmissionJob($submission->id))->handle(app(RequestSubmissionFiling::class));

    expect(ClientFile::query()->withoutGlobalScopes()->where('request_submission_id', $submission->id)->pluck('name')->sort()->values()->all())
        ->toBe(['Message from Ahmed.txt', 'shot.png'])
        ->and($document->fresh()->path)->not->toBeNull();
});

it('never files a part taken out while the submission\'s parts are being filed', function () {
    $submission = ownerSend($this, file: false);
    $document = RequestUpload::query()->where('request_submission_id', $submission->id)->where('name', 'scope.txt')->sole();
    // Taken out the moment its voice note became a recording, as the maker's tap would land mid-run.
    CaptureSession::created(function (CaptureSession $session) use ($submission, $document): void {
        if ($session->request_submission_id === $submission->id) {
            app(RequestSubmissionChanges::class)->removePart($submission, $document->id, $this->device->user);
            app(RequestSubmissionChanges::class)->removePart($submission, 'message', $this->device->user);
        }
    });

    (new FileRequestSubmissionJob($submission->id))->handle(app(RequestSubmissionFiling::class));

    expect(ClientFile::query()->withoutGlobalScopes()->pluck('name')->all())->toBe(['shot.png'])
        ->and($document->fresh())->client_file_id->toBeNull()->path->not->toBeNull()->removed_at->not->toBeNull()
        ->and($submission->fresh())->message_file_id->toBeNull()->message_removed_at->not->toBeNull();
});
