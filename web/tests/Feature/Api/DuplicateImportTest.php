<?php

declare(strict_types=1);

use App\Enums\SessionStatus;
use App\Enums\UploadStatus;
use App\Enums\WorkspaceRole;
use App\Models\CaptureSession;
use App\Models\Recording;
use App\Models\User;
use App\Models\Workspace;
use App\Services\ChunkedUploadService;
use App\Services\Storage\AudioBin;
use App\Services\Workspaces\Workspaces;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Api\Support\Fixtures;
use Tests\Feature\Api\Support\InteractsWithDeviceApi;

uses(InteractsWithDeviceApi::class);

// Imports (since v1.4): "skip_duplicate" skips a file whose audio is already in the workspace's Library.
beforeEach(function () {
    [$this->device, $this->token] = $this->enroll();
    $this->asToken($this->token);
    $this->bytes = Fixtures::audio(3000);
    // Sent to the end: only a recording the server has whole can be "already in your Library".
    $sent = $this->uploadRecording($this->bytes);
    $this->first = $sent['session'];
    expect(Recording::query()->findOrFail($sent['recording'])->isReady())->toBeTrue();
});

it('refuses the same file again with duplicate_recording and the recording it matches', function () {
    $this->createSession($this->bytes, ['skip_duplicate' => true, 'title' => 'Again'])
        ->assertStatus(409)
        ->assertJsonPath('code', 'duplicate_recording')
        ->assertJsonPath('message', 'This file is already in your Library.')
        ->assertJsonPath('session_id', $this->first);

    expect(CaptureSession::query()->count())->toBe(1);
});

it('stores the same file twice when the device does not ask to skip duplicates', function () {
    $this->createSession($this->bytes)->assertCreated();

    expect(CaptureSession::query()->count())->toBe(2);
});

it('accepts a different file', function () {
    $this->createSession(Fixtures::audio(3001), ['skip_duplicate' => true])->assertCreated();
});

it('answers a repeated create with the same client_ref as before, not as a duplicate', function () {
    $body = Fixtures::sessionBody(Fixtures::audio(2999), ['skip_duplicate' => true]);
    $id = $this->postJson('/api/sessions', $body)->assertCreated()->json('session.id');

    $this->postJson('/api/sessions', $body)->assertOk()->assertJsonPath('session.id', $id);
});

it('does not count a deleted recording', function () {
    $this->deleteJson("/api/sessions/{$this->first}")->assertNoContent();

    $this->createSession($this->bytes, ['skip_duplicate' => true])->assertCreated();
});

it('does not count the same file in another workspace', function () {
    [, $other] = $this->enroll();
    $this->asToken($other);

    $this->createSession($this->bytes, ['skip_duplicate' => true])->assertCreated();
});

it('rejects a skip_duplicate that is not a boolean', function () {
    $this->createSession(Fixtures::audio(3002), ['skip_duplicate' => 'sometimes'])->assertUnprocessable();
});

/*
| The apps let go of their own copy of an imported file once the server answers duplicate_recording, so the answer must
| be true: the matching recording is this person's, in this workspace, in use, and its sound is stored whole.
*/
describe('a recording the server does not have whole', function () {
    beforeEach(function () {
        $this->sound = Fixtures::audio(3000);
        $this->again = fn () => $this->createSession($this->sound, ['skip_duplicate' => true]);
    });

    it('does not count an upload of which nothing has arrived', function () {
        $this->createSession($this->sound)->assertCreated();

        ($this->again)()->assertCreated();
    });

    it('does not count a half-sent upload', function () {
        $create = $this->createSession($this->sound)->assertCreated();
        $recording = Recording::query()->findOrFail($create->json('recordings.0.id'));
        $recording->update(['chunk_size_bytes' => 1024, 'total_chunks' => 3]);
        $this->postChunk($recording->id, 0, substr($this->sound, 0, 1024))->assertOk();
        expect($recording->refresh()->upload_status)->toBe(UploadStatus::Uploading)->and($recording->received_chunks)->toBe([0]);

        ($this->again)()->assertCreated();
    });

    it('does not count a sound that is still being put together and checked', function () {
        $session = $this->makeReadySession($this->device, $this->sound);
        $session->primaryRecording->update(['upload_status' => UploadStatus::Assembling, 'stored_path' => null, 'stored_size_bytes' => null]);

        ($this->again)()->assertCreated();
    });

    it('does not count an upload that failed its check', function () {
        // Declared as this sound, but other bytes of the same length arrive.
        $create = $this->createSession($this->sound)->assertCreated();
        $id = (string) $create->json('recordings.0.id');
        $this->uploadAll($id, Fixtures::audio(3000), (int) $create->json('recordings.0.upload.chunk_size_bytes'));
        $this->postJson("/api/recordings/{$id}/complete");
        expect(Recording::query()->findOrFail($id)->upload_status)->toBe(UploadStatus::Failed);

        ($this->again)()->assertCreated();
    });

    it('does not count a recording in Trash, and counts it again once it is restored', function () {
        $session = $this->makeReadySession($this->device, $this->sound);
        $session->delete();
        expect($session->fresh()->restorable())->toBeTrue()->and($session->primaryRecording()->first()?->isReady())->toBeTrue();
        ($this->again)()->assertCreated();

        $session->restore();
        ($this->again)()->assertStatus(409)->assertJsonPath('session_id', $session->id);
    });

    it('does not count a recording whose sound alone is in Trash, and counts it again once it is restored', function () {
        $session = $this->makeReadySession($this->device, $this->sound);
        app(AudioBin::class)->trash($session);
        expect($session->primaryRecording()->first()?->isReady())->toBeTrue();
        ($this->again)()->assertCreated();

        app(AudioBin::class)->restore($session);
        ($this->again)()->assertStatus(409)->assertJsonPath('session_id', $session->id);
    });

    it('does not count an erased recording', function () {
        $session = $this->makeReadySession($this->device, $this->sound);
        $session->delete();
        $session->purgeMedia();
        expect($session->fresh()->media_erased_at)->not->toBeNull();

        ($this->again)()->assertCreated();
    });

    it('does not count a recording whose sound alone was erased', function () {
        $session = $this->makeReadySession($this->device, $this->sound);
        app(AudioBin::class)->trash($session);
        app(AudioBin::class)->purge($session);

        ($this->again)()->assertCreated();
    });

    it('does not count a recording whose stored file is gone', function () {
        $session = $this->makeReadySession($this->device, $this->sound);
        Storage::disk('recordings')->delete((string) $session->primaryRecording->stored_path);

        ($this->again)()->assertCreated();
    });

    it('does not count a recording whose stored file is damaged, and what is sent again plays whole', function (Closure $damage) {
        $damaged = $this->makeReadySession($this->device, $this->sound)->primaryRecording()->first();
        $disk = Storage::disk('recordings');
        $disk->put($damaged->stored_path, $left = $damage($disk->get($damaged->stored_path)));

        $create = ($this->again)()->assertCreated();
        $id = (string) $create->json('recordings.0.id');
        $this->uploadAll($id, $this->sound, (int) $create->json('recordings.0.upload.chunk_size_bytes'));
        $this->postJson("/api/recordings/{$id}/complete")->assertStatus(202)->assertJsonPath('status', 'ready');

        $kept = Recording::query()->findOrFail($id);
        $plain = app(ChunkedUploadService::class)->decryptToTemp($kept);
        expect(file_get_contents($plain))->toBe($this->sound);
        @unlink($plain);
        // The damaged file and its recording stay as they were, and from now on the whole one is the duplicate.
        expect($disk->get($damaged->stored_path))->toBe($left)
            ->and($damaged->fresh()->getAttributes())->toBe($damaged->getAttributes());
        ($this->again)()->assertStatus(409)->assertJsonPath('session_id', $create->json('session.id'));
    })->with([
        'emptied' => [fn (string $stored): string => ''],
        'cut to 1000 bytes' => [fn (string $stored): string => substr($stored, 0, 1000)],
        'one byte short' => [fn (string $stored): string => substr($stored, 0, -1)],
        'with bytes added' => [fn (string $stored): string => $stored.'x'],
    ]);

    describe('that shares its file with another one', function () {
        beforeEach(function () {
            $first = $this->uploadRecording($this->sound);
            $this->travel(1)->minutes();
            $second = Recording::query()->findOrFail($this->uploadRecording($this->sound)['recording']);
            $this->earliest = $first['session'];
            $this->file = Recording::query()->findOrFail($first['recording']);
            expect($second->stored_path)->toBe($this->file->stored_path);
            // The later one carries the size, the one that is matched has 0.
            $second->update(['stored_size_bytes' => $this->file->stored_size_bytes]);
            $this->file->update(['stored_size_bytes' => 0]);
        });

        it('counts it while the file is whole', function () {
            ($this->again)()->assertStatus(409)->assertJsonPath('session_id', $this->earliest);
        });

        it('does not count it once the file is cut short', function () {
            $disk = Storage::disk('recordings');
            $disk->put($this->file->stored_path, substr($disk->get($this->file->stored_path), 0, 1000));

            ($this->again)()->assertCreated();
        });
    });

    it('does not count an old recording of which no size was written down', function (?int $size) {
        $this->makeReadySession($this->device, $this->sound)->primaryRecording()->update(['stored_size_bytes' => $size]);

        ($this->again)()->assertCreated();
    })->with(['none' => [null], 'zero' => [0]]);

    it('does not count a damaged file whose size was written down after the damage', function () {
        // As the nightly count does for a shared file whose size no recording carries any more (StorageMeter).
        $recording = $this->makeReadySession($this->device, $this->sound)->primaryRecording()->first();
        $disk = Storage::disk('recordings');
        $disk->put($recording->stored_path, substr($disk->get($recording->stored_path), 0, -10));
        $recording->update(['stored_size_bytes' => $disk->size($recording->stored_path)]);

        ($this->again)()->assertCreated();
    });

    it('takes the file in when the storage does not answer whether it still has the sound', function () {
        $this->makeReadySession($this->device, $this->sound);
        $disk = Mockery::mock(Storage::disk('recordings'))->makePartial();
        $disk->shouldReceive('getDriver')->once()->andThrow(new RuntimeException('storage unreachable'));
        Storage::set('recordings', $disk);

        ($this->again)()->assertCreated();
    });
});

it('names the recording that is whole when an older one of the same sound is only half-sent', function () {
    $sound = Fixtures::audio(3000);
    $this->createSession($sound)->assertCreated();
    $whole = $this->makeReadySession($this->device, $sound);

    $this->createSession($sound, ['skip_duplicate' => true])->assertStatus(409)->assertJsonPath('session_id', $whole->id);
});

it('counts a whole recording whatever became of its transcript', function (SessionStatus $status) {
    $sound = Fixtures::audio(3000);
    $whole = $this->makeReadySession($this->device, $sound, ['status' => $status]);

    $this->createSession($sound, ['skip_duplicate' => true])->assertStatus(409)->assertJsonPath('session_id', $whole->id);
})->with([
    'being transcribed' => [SessionStatus::Processing],
    'transcribed' => [SessionStatus::Completed],
    'transcript failed' => [SessionStatus::Failed],
    'kept as audio only' => [SessionStatus::AudioOnly],
]);

it('does not count another person\'s whole recording in the same workspace', function () {
    $member = User::factory()->create();
    $workspace = Workspace::query()->findOrFail($this->device->workspace_id);
    app(Workspaces::class)->addMember($workspace, $member, WorkspaceRole::Admin);
    app(Workspaces::class)->switchTo($member, $workspace);
    [$theirs, $token] = $this->enroll($member->fresh());
    expect($theirs->workspace_id)->toBe($this->device->workspace_id);
    $this->asToken($token);

    $this->createSession($this->bytes, ['skip_duplicate' => true])->assertCreated();
});

it('does not count the person\'s own whole recording in another of their workspaces', function () {
    $user = User::query()->findOrFail($this->device->user_id);
    $second = app(Workspaces::class)->createFor($user, 'Second');
    app(Workspaces::class)->switchTo($user, $second);
    [$device, $token] = $this->enroll($user->fresh());
    expect($device->workspace_id)->toBe($second->id)->and($device->workspace_id)->not->toBe($this->device->workspace_id);
    $this->asToken($token);

    $this->createSession($this->bytes, ['skip_duplicate' => true])->assertCreated();
});
