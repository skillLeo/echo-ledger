<?php

declare(strict_types=1);

use App\Enums\RecordingRole;
use App\Enums\SessionStatus;
use App\Enums\SourceDevice;
use App\Enums\UploadStatus;
use App\Filament\Support\FailedUpload;
use App\Filament\Support\V2RecordingRow;
use App\Models\CaptureSession;
use App\Models\Recording;
use Illuminate\Support\Facades\Artisan;

/*
| An upload abandoned for a week is removed with its parts and its recording shows as Failed (Recording::pruning). Its
| audio is gone from the server, so nothing here can retry it: no Retry button, only "Not uploaded", and words that say
| what happened and what helps.
*/

function abandonedUpload(SourceDevice $device): CaptureSession
{
    $session = CaptureSession::factory()->create(['status' => SessionStatus::Uploading, 'source_device' => $device]);
    $session->recordings()->create(['role' => RecordingRole::Primary, 'mime' => 'audio/ogg', 'channels' => 1, 'declared_size_bytes' => 10,
        'sha256' => str_repeat('a', 64), 'chunk_size_bytes' => 10, 'total_chunks' => 2, 'received_chunks' => [0], 'upload_status' => UploadStatus::Uploading]);
    Recording::query()->where('capture_session_id', $session->id)->update(['updated_at' => now()->subDays(40)]);
    Artisan::call('model:prune', ['--model' => [Recording::class]]);

    return CaptureSession::withoutGlobalScopes()->findOrFail($session->id);
}

it('offers no Retry for an abandoned upload whose parts were removed, from this browser or a device', function (SourceDevice $device) {
    $session = abandonedUpload($device);
    expect($session->status)->toBe(SessionStatus::Failed)->and($session->recordings()->count())->toBe(0);

    $problem = FailedUpload::for($session);
    expect($problem['retry'])->toBeNull()
        ->and($problem['title'])->toBe('The upload did not finish')
        ->and($problem['detail'])->toStartWith('Nothing more arrived for a week')
        ->and(str_contains($problem['detail'], 'Upload the file again'))->toBe($device === SourceDevice::Web)
        ->and(V2RecordingRow::status($session))->toMatchArray(['label' => 'Not uploaded', 'tone' => 'danger', 'state' => 'failed']);
})->with([
    'from this browser' => [SourceDevice::Web],
    'from a phone' => [SourceDevice::Phone],
]);

it('still offers Retry for an upload from this browser that failed with its parts kept', function () {
    $session = CaptureSession::factory()->create(['status' => SessionStatus::Failed, 'source_device' => SourceDevice::Web]);
    $session->recordings()->create(['role' => RecordingRole::Primary, 'mime' => 'audio/ogg', 'channels' => 1, 'declared_size_bytes' => 10,
        'sha256' => str_repeat('a', 64), 'chunk_size_bytes' => 10, 'total_chunks' => 2, 'received_chunks' => [0], 'upload_status' => UploadStatus::Failed]);

    expect(FailedUpload::for($session)['retry'])->toBe(FailedUpload::RETRY_UPLOAD)
        ->and(V2RecordingRow::status($session)['label'])->toBe('Upload interrupted');
});
