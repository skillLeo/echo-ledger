<?php

declare(strict_types=1);

use App\Jobs\FileRequestSubmissionJob;
use App\Models\CaptureSession;
use App\Models\Client;
use App\Models\ClientFile;
use App\Models\RequestLink;
use App\Models\RequestSubmission;
use App\Models\RequestUpload;
use App\Services\InterfaceFlags;
use App\Services\SettingsRepository;
use App\Services\Sharing\RequestSends;
use App\Services\Sharing\RequestSubmissionFiling;
use App\Services\Storage\RecordingFiles;
use App\Stt\Audio\AudioPrep;
use App\Stt\Support\WavFile;
use Illuminate\Support\Facades\Queue;
use Tests\Feature\Api\Support\InteractsWithDeviceApi;

uses(InteractsWithDeviceApi::class);

/*
 * docs/API.md "Request messages" (since 2.0.0-cc), the owner's calls: list (a project's, the Library's Submissions or
 * all), one, and delete. Only the link's maker sees them, and only while the flag is on for them.
 */

beforeEach(function () {
    Queue::fake();
    config(['echoledger.max_chunk_bytes' => 256 * 1024]);
    [$this->device, $this->token] = $this->enroll(platform: 'android');
    app(InterfaceFlags::class)->set(InterfaceFlags::REQUEST_MESSAGES, false, 0, [], [$this->device->user_id]);
    app()->instance(AudioPrep::class, new AudioPrep(app(SettingsRepository::class), fn (array $args): array => [0, 'time=00:00:12.00']));
    $this->project = Client::factory()->create(['user_id' => $this->device->user_id, 'workspace_id' => $this->device->workspace_id, 'name' => 'Acme']);
});

/** A link (in the project or none) and a send on it. */
function ownerLink(object $test, bool $withProject): void
{
    app('auth')->forgetGuards();
    $test->path = parse_url($test->asToken($test->token)->postJson('/api/request-links', $withProject ? ['client_id' => $test->project->id] : ['title' => 'Papers'])
        ->assertCreated()->json('data.url'), PHP_URL_PATH);
}

function ownerUpload(object $test, string $send, string $bytes, string $name, array $extra = []): string
{
    app('auth')->forgetGuards();
    $page = $test->withHeaders(['Authorization' => '', RequestSends::HEADER => $send]);
    $start = $page->postJson($test->path.'/files', ['name' => $name, 'size' => strlen($bytes), 'sha256' => hash('sha256', $bytes), ...$extra])->assertCreated();
    foreach ($start->json('missing_chunks') as $index) {
        $chunk = substr($bytes, $index * $start->json('chunk_size'), $start->json('chunk_size'));
        $test->call('POST', $test->path.'/files/'.$start->json('upload_id').'/chunks/'.$index, [], [], [], ['CONTENT_TYPE' => 'application/octet-stream',
            'HTTP_ACCEPT' => 'application/json', 'HTTP_UPLOAD_CHUNK_SHA256' => hash('sha256', $chunk), 'HTTP_SEND_TOKEN' => $send], $chunk)->assertOk();
    }
    $page->postJson($test->path.'/files/'.$start->json('upload_id').'/complete')->assertOk();

    return (string) $start->json('upload_id');
}

/** A message with a voice note, a document and a screenshot from Ahmed on the current link; filed when [$file]. */
function ownerSend(object $test, bool $file = true): RequestSubmission
{
    app('auth')->forgetGuards();
    $send = $test->withHeaders(['Authorization' => '', RequestSends::HEADER => ''])->postJson($test->path.'/sends')->assertCreated()->json('data.send_token');
    $ids = [
        ownerUpload($test, $send, WavFile::header(1, 16000, 16, 300_000).random_bytes(300_000), 'note.wav', ['part' => 'voice_note']),
        ownerUpload($test, $send, 'Scope of work', 'scope.txt'),
        ownerUpload($test, $send, (string) base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg=='), 'shot.png', ['part' => 'screenshot']),
    ];
    app('auth')->forgetGuards();
    $id = $test->withHeaders(['Authorization' => '', RequestSends::HEADER => $send])->postJson($test->path.'/submissions', [
        'message_html' => '<p>Here are the <strong>files</strong>.</p>', 'sender_name' => 'Ahmed', 'sender_email' => 'ahmed@example.test', 'upload_ids' => $ids,
    ])->assertCreated()->json('data.id');
    $submission = RequestSubmission::acrossPeople()->findOrFail($id);
    if ($file) {
        (new FileRequestSubmissionJob($id))->handle(app(RequestSubmissionFiling::class));
    }

    return $submission->fresh();
}

function ownerApi(object $test): object
{
    app('auth')->forgetGuards();

    return $test->asToken($test->token);
}

it('shows a submission with its parts and where each one is, before and after it is filed', function () {
    ownerLink($this, withProject: true);
    $waiting = ownerSend($this, file: false);
    $parts = ownerApi($this)->getJson("/api/request-submissions/{$waiting->id}")->assertOk()->json('data.parts');
    expect(array_column($parts, 'kind'))->toBe(['message', 'voice_note', 'file', 'screenshot'])
        ->and(array_column($parts, 'client_id'))->toBe([null, null, null, null])
        ->and($parts[0])->toMatchArray(['id' => 'message', 'name' => 'Message from Ahmed.txt', 'mime' => 'text/plain', 'file_id' => null]);

    $filed = ownerSend($this);
    $data = ownerApi($this)->getJson("/api/request-submissions/{$filed->id}")->assertOk()->json('data');
    $session = CaptureSession::acrossPeople()->where('request_submission_id', $filed->id)->sole();
    expect($data)->toMatchArray(['id' => $filed->id, 'client_id' => $this->project->id, 'request_link_title' => 'Send me your files',
        'sender' => ['name' => 'Ahmed', 'email' => 'ahmed@example.test'], 'message_text' => 'Here are the files.', 'message_chars' => 19,
        'counts' => ['voice_notes' => 1, 'recordings' => 0, 'screenshots' => 1, 'files' => 1]])
        ->and(array_column($data['parts'], 'client_id'))->toBe(array_fill(0, 4, $this->project->id))
        ->and($data['parts'][0]['file_id'])->toBe($filed->message_file_id)
        ->and($data['parts'][1])->toMatchArray(['name' => 'Voice note 1', 'session_id' => $session->id, 'file_id' => null, 'removed_at' => null])
        ->and($data['parts'][2]['file_id'])->toBe(ClientFile::query()->withoutGlobalScopes()->where('name', 'scope.txt')->where('request_submission_id', $filed->id)->value('id'));

    // A recording in Trash is a removed part, and leaves the counts.
    $session->delete();
    $data = ownerApi($this)->getJson("/api/request-submissions/{$filed->id}")->assertOk()->json('data');
    expect($data['parts'][1]['removed_at'])->not->toBeNull()->and($data['counts']['voice_notes'])->toBe(0);
});

it('lists a project\'s submissions, the Library\'s (no project) or all, newest first, 30 a page', function () {
    ownerLink($this, withProject: true);
    $inProject = ownerSend($this, file: false);
    ownerLink($this, withProject: false);
    $loose = ownerSend($this, file: false);
    $link = RequestLink::query()->withoutGlobalScopes()->whereKey($loose->request_link_id)->sole();
    $this->travel(1)->minutes();
    foreach (range(1, 30) as $n) {
        RequestSubmission::acrossPeople()->create(['request_link_id' => $link->id, 'workspace_id' => $link->workspace_id, 'user_id' => $link->user_id,
            'message_html' => "<p>{$n}</p>", 'message_text' => (string) $n, 'message_chars' => strlen((string) $n)]);
    }

    expect(ownerApi($this)->getJson("/api/request-submissions?client_id={$this->project->id}")->assertOk()->json('data.*.id'))->toBe([$inProject->id]);
    $first = ownerApi($this)->getJson('/api/request-submissions?client_id=none')->assertOk();
    expect($first->json('data'))->toHaveCount(30)->and($first->json('data.0.request_link_title'))->toBe('Papers')
        ->and($first->json('next_cursor'))->toBeString();
    expect(ownerApi($this)->getJson('/api/request-submissions?client_id=none&cursor='.$first->json('next_cursor'))->assertOk()->json('data.*.id'))->toBe([$loose->id])
        ->and(ownerApi($this)->getJson('/api/request-submissions?request_link_id='.$inProject->request_link_id)->json('data.*.id'))->toBe([$inProject->id])
        ->and(ownerApi($this)->getJson('/api/request-submissions')->json('data'))->toHaveCount(30);
    ownerApi($this)->getJson('/api/request-submissions?cursor=not-a-cursor')->assertStatus(422)->assertJsonPath('code', 'invalid_cursor');
});

it('shows a submission only to its maker, and none while the flag is off for them', function () {
    ownerLink($this, withProject: false);
    $submission = ownerSend($this, file: false);
    [$other, $otherToken] = $this->enroll(platform: 'android');
    app(InterfaceFlags::class)->set(InterfaceFlags::REQUEST_MESSAGES, false, 0, [], [$this->device->user_id, $other->user_id]);

    app('auth')->forgetGuards();
    $this->asToken($otherToken)->getJson("/api/request-submissions/{$submission->id}")->assertNotFound()->assertJsonPath('code', 'not_found');
    app('auth')->forgetGuards();
    $this->asToken($otherToken)->deleteJson("/api/request-submissions/{$submission->id}")->assertNotFound();
    app('auth')->forgetGuards();
    expect($this->asToken($otherToken)->getJson('/api/request-submissions')->assertOk()->json('data'))->toBe([]);

    app(InterfaceFlags::class)->set(InterfaceFlags::REQUEST_MESSAGES, false, 0, [], []);
    ownerApi($this)->getJson('/api/request-submissions')->assertNotFound();
    ownerApi($this)->getJson("/api/request-submissions/{$submission->id}")->assertNotFound();
});

it('deletes a submission: recordings to Trash, its files erased, a part moved to another project stays there', function () {
    ownerLink($this, withProject: true);
    $submission = ownerSend($this);
    $elsewhere = Client::factory()->create(['user_id' => $this->device->user_id, 'workspace_id' => $this->device->workspace_id, 'name' => 'Other']);
    $moved = ClientFile::query()->withoutGlobalScopes()->where('request_submission_id', $submission->id)->where('name', 'scope.txt')->sole();
    $moved->forceFill(['client_id' => $elsewhere->id])->save();
    $gone = ClientFile::query()->withoutGlobalScopes()->where('request_submission_id', $submission->id)->whereKeyNot($moved->id)->get();
    // A send not filed yet keeps its files on the submission until then.
    $waiting = ownerSend($this, file: false);
    $held = RequestUpload::query()->where('request_submission_id', $waiting->id)->pluck('path')->filter()->all();

    ownerApi($this)->deleteJson("/api/request-submissions/{$submission->id}")->assertNoContent();
    ownerApi($this)->deleteJson("/api/request-submissions/{$waiting->id}")->assertNoContent();

    $session = CaptureSession::acrossPeople()->withTrashed()->where('client_id', $this->project->id)->sole();
    expect($session->trashed())->toBeTrue()->and($session->request_submission_id)->toBeNull()
        ->and(RequestSubmission::acrossPeople()->count())->toBe(0)
        ->and($moved->fresh())->client_id->toBe($elsewhere->id)->request_submission_id->toBeNull()
        ->and(ClientFile::query()->withoutGlobalScopes()->whereIn('id', $gone->pluck('id'))->count())->toBe(0)
        ->and(RequestUpload::query()->whereNotNull('path')->count())->toBe(0);
    foreach ([...$gone->pluck('path')->all(), ...$held] as $path) {
        expect(app(RecordingFiles::class)->exists((string) $path))->toBeFalse();
    }
    ownerApi($this)->getJson("/api/request-submissions/{$submission->id}")->assertNotFound();
});

it('files nothing more of a submission deleted while its parts are being filed', function () {
    ownerLink($this, withProject: true);
    $submission = ownerSend($this, file: false);
    // Deleted the moment its voice note became a recording, as a delete from the app would land mid-run.
    CaptureSession::created(function (CaptureSession $session) use ($submission): void {
        if ($session->request_submission_id === $submission->id) {
            RequestSubmission::acrossPeople()->whereKey($submission->id)->delete();
        }
    });

    (new FileRequestSubmissionJob($submission->id))->handle(app(RequestSubmissionFiling::class));

    expect(ClientFile::query()->withoutGlobalScopes()->count())->toBe(0)
        ->and(CaptureSession::acrossPeople()->count())->toBe(1);
});
