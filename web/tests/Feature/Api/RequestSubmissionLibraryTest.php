<?php

declare(strict_types=1);

use App\Models\CaptureSession;
use App\Models\Client;
use App\Services\InterfaceFlags;
use App\Services\SettingsRepository;
use App\Stt\Audio\AudioPrep;
use Illuminate\Support\Facades\Queue;
use Tests\Feature\Api\Support\InteractsWithDeviceApi;

uses(InteractsWithDeviceApi::class);

require_once __DIR__.'/Support/request_submission_helpers.php';

/*
 * docs/API.md "Request messages" (since 2.0.0-cc): Library items and a project's files carry the request_submission_id
 * they came with; GET /api/library/views counts the submissions in no project as the folder `submissions`.
 */

beforeEach(function () {
    Queue::fake();
    config(['echoledger.max_chunk_bytes' => 256 * 1024]);
    [$this->device, $this->token] = $this->enroll(platform: 'android');
    app(InterfaceFlags::class)->set(InterfaceFlags::REQUEST_MESSAGES, false, 0, [], [$this->device->user_id]);
    app()->instance(AudioPrep::class, new AudioPrep(app(SettingsRepository::class), fn (array $args): array => [0, 'time=00:00:12.00']));
    $this->project = Client::factory()->create(['user_id' => $this->device->user_id, 'workspace_id' => $this->device->workspace_id, 'name' => 'Acme']);
});

it('gives a submission\'s recording and project files the submission they came with', function () {
    ownerLink($this, withProject: true);
    $submission = ownerSend($this);
    $voice = CaptureSession::acrossPeople()->where('request_submission_id', $submission->id)->sole();
    $other = CaptureSession::factory()->create(['user_id' => $this->device->user_id, 'workspace_id' => $this->device->workspace_id]);

    expect(ownerApi($this)->getJson("/api/sessions/{$voice->id}")->assertOk()->json('request_submission_id'))->toBe($submission->id)
        ->and(ownerApi($this)->getJson("/api/sessions/{$other->id}")->assertOk()->json('request_submission_id'))->toBeNull();
    $items = collect(ownerApi($this)->getJson('/api/library')->assertOk()->json('data'))->keyBy('id');
    expect($items[$voice->id]['request_submission_id'])->toBe($submission->id)
        ->and($items[$other->id]['request_submission_id'])->toBeNull();
    $files = ownerApi($this)->getJson("/api/clients/{$this->project->id}/workspace")->assertOk()->json('data.files');
    expect($files)->toHaveCount(3)
        ->and(array_unique(array_column($files, 'request_submission_id')))->toBe([$submission->id]);
});

it('counts the submissions in no project as the Library\'s Submissions while the flag is on', function () {
    ownerLink($this, withProject: false);
    $submission = ownerSend($this);
    ownerLink($this, withProject: true);
    ownerSend($this);
    $count = fn (): int => ownerApi($this)->getJson('/api/library/views')->assertOk()->json('folders.submissions');

    expect($count())->toBe(1);
    ownerApi($this)->postJson("/api/request-submissions/{$submission->id}/move", ['client_id' => $this->project->id])->assertOk();
    expect($count())->toBe(0);
    ownerApi($this)->postJson("/api/request-submissions/{$submission->id}/move", ['client_id' => null])->assertOk();
    expect($count())->toBe(1);
    // Off, the folder is not there at all (the apps list a folder the server names), as `shared` is not where the server lacks it.
    app(InterfaceFlags::class)->set(InterfaceFlags::REQUEST_MESSAGES, false, 0, [], []);
    expect(ownerApi($this)->getJson('/api/library/views')->assertOk()->json('folders'))->not->toHaveKey('submissions')->toHaveKey('shared');
});
