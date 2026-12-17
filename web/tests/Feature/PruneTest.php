<?php

declare(strict_types=1);

use App\Enums\RecordingRole;
use App\Enums\SessionStatus;
use App\Enums\TranscriptKind;
use App\Enums\TranscriptStatus;
use App\Enums\UploadStatus;
use App\Models\CaptureSession;
use App\Models\Recording;
use App\Models\Transcript;
use App\Services\SettingsRepository;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Storage;

/**
 * The daily model:prune only lets go of what the person already erased, once its retention window is over. A recording
 * in the library, however old, is never removed by age: retention of library recordings is recordings:retention's job
 * (dry run until an admin turns it on), which moves them to Trash first.
 */
beforeEach(function () {
    Storage::fake('recordings');
});

/** A session with one ready recording and one finished transcript, all created $days days ago. */
function pruneSessionAged(int $days, array $attributes = [], UploadStatus $upload = UploadStatus::Ready): CaptureSession
{
    $session = CaptureSession::factory()->create($attributes);
    $session->recordings()->create([
        'role' => RecordingRole::Primary,
        'mime' => 'audio/ogg',
        'channels' => 2,
        'declared_size_bytes' => 10,
        'sha256' => str_repeat('a', 64),
        'chunk_size_bytes' => 10,
        'total_chunks' => 1,
        'received_chunks' => $upload === UploadStatus::Ready ? [0] : [],
        'upload_status' => $upload,
    ]);
    $session->allTranscripts()->create([
        'kind' => TranscriptKind::Final,
        'provider' => 'assemblyai',
        'status' => TranscriptStatus::Completed,
        'text' => 'The quarterly figures were agreed.',
    ]);
    $at = now()->subDays($days);
    CaptureSession::withTrashed()->withoutGlobalScopes()->whereKey($session->id)->update(['created_at' => $at, 'updated_at' => $at]);
    Recording::query()->where('capture_session_id', $session->id)->update(['created_at' => $at, 'updated_at' => $at]);
    Transcript::query()->where('capture_session_id', $session->id)->update(['created_at' => $at, 'updated_at' => $at]);

    return $session;
}

/** Marks the session deleted $deletedDaysAgo days ago and, when asked, its media erased then (the end of Trash). */
function pruneTrashSession(CaptureSession $session, int $deletedDaysAgo, bool $erased): void
{
    $at = now()->subDays($deletedDaysAgo);
    CaptureSession::withTrashed()->withoutGlobalScopes()->whereKey($session->id)
        ->update(['deleted_at' => $at, 'media_erased_at' => $erased ? $at : null]);
}

function pruneRecordingsOf(CaptureSession $session): int
{
    return Recording::query()->where('capture_session_id', $session->id)->count();
}

function pruneTranscriptsOf(CaptureSession $session): int
{
    return Transcript::query()->where('capture_session_id', $session->id)->count();
}

it('keeps a library recording and its transcript however old they are', function () {
    $old = pruneSessionAged(400);
    $recent = pruneSessionAged(5);

    Artisan::call('model:prune');

    expect(pruneRecordingsOf($old))->toBe(1)->and(pruneTranscriptsOf($old))->toBe(1)
        ->and(CaptureSession::withoutGlobalScopes()->find($old->id))->not->toBeNull()
        ->and(pruneRecordingsOf($recent))->toBe(1)->and(pruneTranscriptsOf($recent))->toBe(1);
});

it('keeps old library recordings under every retention setting', function (int $setting) {
    app(SettingsRepository::class)->set('retention_days', $setting);
    $old = pruneSessionAged(400);

    Artisan::call('model:prune', ['--model' => [Recording::class, Transcript::class]]);

    expect(pruneRecordingsOf($old))->toBe(1)->and(pruneTranscriptsOf($old))->toBe(1);
})->with([1, 7, 30, 365]);

it('keeps an old recording kept forever, still processing or whose transcription failed', function (array $attributes) {
    $old = pruneSessionAged(400, $attributes);

    Artisan::call('model:prune', ['--model' => [Recording::class, Transcript::class]]);

    expect(pruneRecordingsOf($old))->toBe(1)->and(pruneTranscriptsOf($old))->toBe(1);
})->with([
    'kept forever' => [['keep_forever' => true]],
    'still processing' => [['status' => SessionStatus::Processing]],
    'failed transcription' => [['status' => SessionStatus::Failed]],
]);

it('keeps a recording in Trash that can still be restored', function () {
    $session = pruneSessionAged(400);
    pruneTrashSession($session, 1, erased: false);

    Artisan::call('model:prune', ['--model' => [Recording::class, Transcript::class]]);

    expect(pruneRecordingsOf($session))->toBe(1)->and(pruneTranscriptsOf($session))->toBe(1);
});

it('keeps a recording deleted long ago whose media was never erased', function () {
    $session = pruneSessionAged(400);
    pruneTrashSession($session, 40, erased: false);

    Artisan::call('model:prune', ['--model' => [Recording::class, Transcript::class]]);

    expect(pruneRecordingsOf($session))->toBe(1)->and(pruneTranscriptsOf($session))->toBe(1);
});

it('removes what is left of an erased recording once its retention window is over', function () {
    $erased = pruneSessionAged(400);
    pruneTrashSession($erased, 40, erased: true);

    Artisan::call('model:prune', ['--model' => [Recording::class, Transcript::class]]);

    expect(pruneRecordingsOf($erased))->toBe(0)->and(pruneTranscriptsOf($erased))->toBe(0);
});

it('waits for the retention window before removing what is left of an erased recording', function () {
    $erased = pruneSessionAged(400);
    pruneTrashSession($erased, 5, erased: true);

    Artisan::call('model:prune', ['--model' => [Recording::class, Transcript::class]]);

    expect(pruneRecordingsOf($erased))->toBe(1)->and(pruneTranscriptsOf($erased))->toBe(1);
});

it('removes an upload that was abandoned and never finished, and marks its recording failed', function () {
    $abandoned = pruneSessionAged(40, ['status' => SessionStatus::Uploading], UploadStatus::Uploading);
    $finished = pruneSessionAged(40, [], UploadStatus::Ready);

    Artisan::call('model:prune', ['--model' => [Recording::class]]);

    expect(pruneRecordingsOf($abandoned))->toBe(0)->and(pruneRecordingsOf($finished))->toBe(1)
        ->and(CaptureSession::withoutGlobalScopes()->find($abandoned->id)->status)->toBe(SessionStatus::Failed)
        ->and(CaptureSession::withoutGlobalScopes()->find($finished->id)->status)->toBe(SessionStatus::Completed);
});

it('keeps an old upload that received a chunk recently', function () {
    $session = pruneSessionAged(40, ['status' => SessionStatus::Uploading], UploadStatus::Uploading);
    Recording::query()->where('capture_session_id', $session->id)->update(['updated_at' => now()->subDay()]);

    Artisan::call('model:prune', ['--model' => [Recording::class]]);

    expect(pruneRecordingsOf($session))->toBe(1)
        ->and(CaptureSession::withoutGlobalScopes()->find($session->id)->status)->toBe(SessionStatus::Uploading);
});

it('gives an unfinished upload at least 7 days without a chunk, whatever the retention setting', function (int $idleDays, int $left) {
    app(SettingsRepository::class)->set('retention_days', 1);
    $session = pruneSessionAged($idleDays, ['status' => SessionStatus::Uploading], UploadStatus::Uploading);

    Artisan::call('model:prune', ['--model' => [Recording::class]]);

    expect(pruneRecordingsOf($session))->toBe($left);
})->with([
    'idle 3 days: kept' => [3, 1],
    'idle 6 days: kept' => [6, 1],
    'idle 8 days: removed' => [8, 0],
]);

it('keeps an unfinished upload of a finished session', function () {
    $session = pruneSessionAged(400, [], UploadStatus::Failed);

    Artisan::call('model:prune', ['--model' => [Recording::class]]);

    expect(pruneRecordingsOf($session))->toBe(1);
});
