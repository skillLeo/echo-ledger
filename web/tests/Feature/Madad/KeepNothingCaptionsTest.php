<?php

declare(strict_types=1);

use App\Models\CaptureSession;
use App\Services\InterfaceFlags;
use App\Services\UnsavedCalls;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Api\Support\InteractsWithDeviceApi;

uses(InteractsWithDeviceApi::class);

/*
 * GT-17: the captions of a call read without saving start as in any call (POST /api/stt/token), on the device that
 * opened it, for four hours at most, and store nothing.
 */

beforeEach(function () {
    [$this->device, $this->token] = $this->enroll(platform: 'windows');
    $this->asToken($this->token);
    $this->configureAssemblyAi();
    Http::fake(['streaming.assemblyai.com/v3/token*' => Http::response(['token' => 'tmp_stream_token'], 200)]);
    app(InterfaceFlags::class)->set(UnsavedCalls::FLAG, true, 0, [], [], 'everyone');
    $this->id = (string) $this->postJson('/api/sessions', ['client_ref' => 'read-only-1', 'keep' => 'nothing', 'language' => 'en'])->assertCreated()->json('session.id');
});

it('starts captions on both channels and stores no recording', function () {
    $this->postJson('/api/stt/token', ['use_case' => 'live_captions', 'session_id' => $this->id])->assertOk()->assertJsonCount(2, 'grants');

    expect(CaptureSession::withTrashed()->count())->toBe(0);
});

it('starts none on another device, after four hours, or once the call ended', function (string $case) {
    if ($case === 'another device') {
        [, $other] = $this->enroll($this->device->user);
        $this->asToken($other);
    }
    if ($case === 'four hours') {
        $this->travel(UnsavedCalls::MAX_HOURS)->hours();
    }
    if ($case === 'ended') {
        $this->deleteJson("/api/sessions/{$this->id}?forever=1")->assertNoContent();
    }

    $answer = $this->postJson('/api/stt/token', ['use_case' => 'live_captions', 'session_id' => $this->id]);

    expect($answer->status())->toBeIn([404, 409]);
    Http::assertNothingSent();
})->with(['another device', 'four hours', 'ended']);
