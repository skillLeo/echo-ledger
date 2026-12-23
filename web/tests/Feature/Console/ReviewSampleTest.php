<?php

declare(strict_types=1);

use App\Console\Commands\ReviewSample;
use App\Enums\UploadStatus;
use App\Jobs\ExtractClientFileJob;
use App\Models\CaptureSession;
use App\Models\Client;
use App\Models\ClientFile;
use App\Models\Recording;
use App\Models\ShareLink;
use App\Models\Transcript;
use App\Services\Storage\RecordingFiles;
use Illuminate\Support\Facades\Queue;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

/*
 * echoledger:review-sample: invented sample content for the store-review account (docs/LAUNCH.md §5.6). A dry run
 * without --apply; only an empty account, never staff; a second run finds its own sample and changes nothing.
 */

beforeEach(function () {
    Fx::fakeRecordingsDisk();
    Queue::fake();
});

afterEach(fn () => Fx::cleanupDisks());

/** @return array<string, int> what the account holds */
function reviewSampleCounts(int $userId): array
{
    $sessions = CaptureSession::query()->withoutGlobalScopes()->withTrashed()->where('user_id', $userId);

    return [
        'recordings' => (clone $sessions)->count(),
        'audio' => Recording::query()->withoutGlobalScopes()->whereIn('capture_session_id', (clone $sessions)->select('id'))->where('upload_status', UploadStatus::Ready)->count(),
        'transcripts' => Transcript::query()->withoutGlobalScopes()->whereIn('capture_session_id', (clone $sessions)->select('id'))->count(),
        'kept' => (clone $sessions)->where('keep_forever', true)->count(),
        'projects' => Client::query()->withoutGlobalScopes()->where('user_id', $userId)->count(),
        'files' => ClientFile::query()->withoutGlobalScopes()->where('user_id', $userId)->count(),
        'shares' => ShareLink::query()->withoutGlobalScopes()->whereIn('capture_session_id', (clone $sessions)->select('id'))->count(),
    ];
}

it('only says what it would add without --apply, then adds it once, and a second run changes nothing', function () {
    $user = Fx::user(['email' => 'review@example.test']);
    $none = ['recordings' => 0, 'audio' => 0, 'transcripts' => 0, 'kept' => 0, 'projects' => 0, 'files' => 0, 'shares' => 0];

    $this->artisan('echoledger:review-sample', ['email' => 'review@example.test'])
        ->expectsOutputToContain('3 recordings with audio and transcripts')
        ->expectsOutputToContain('Nothing changed')
        ->assertExitCode(0);
    expect(reviewSampleCounts($user->id))->toBe($none);

    $this->artisan('echoledger:review-sample', ['email' => 'Review@Example.test', '--apply' => true])->assertExitCode(0);
    $made = ['recordings' => 3, 'audio' => 3, 'transcripts' => 3, 'kept' => 3, 'projects' => 1, 'files' => 1, 'shares' => 1];
    expect(reviewSampleCounts($user->id))->toBe($made)
        ->and(Client::query()->withoutGlobalScopes()->where('user_id', $user->id)->value('name'))->toBe(ReviewSample::PROJECT)
        ->and(CaptureSession::query()->withoutGlobalScopes()->where('user_id', $user->id)->whereNotNull('client_id')->count())->toBe(2);
    Queue::assertPushed(ExtractClientFileJob::class);

    // The audio is stored encrypted like any upload and opens as the WAV it was made from.
    $recording = Recording::query()->withoutGlobalScopes()->whereIn('capture_session_id', CaptureSession::query()->withoutGlobalScopes()->where('user_id', $user->id)->select('id'))->first();
    $plain = tempnam(sys_get_temp_dir(), 'rs');
    app(RecordingFiles::class)->decryptToFile($recording->stored_path, $plain, $recording->id);
    expect(substr((string) file_get_contents($plain), 0, 4))->toBe('RIFF')
        ->and(hash_file('sha256', $plain))->toBe($recording->sha256);
    @unlink($plain);

    $this->artisan('echoledger:review-sample', ['email' => 'review@example.test', '--apply' => true])
        ->expectsOutputToContain('already there')
        ->assertExitCode(0);
    expect(reviewSampleCounts($user->id))->toBe($made);
});

it('refuses an account with content of its own, a staff account and an unknown address, and adds nothing', function () {
    $busy = Fx::user(['email' => 'busy@example.test']);
    Fx::session($busy, attributes: ['title' => 'A real call']);
    $staff = Fx::superAdmin(['email' => 'staff@example.test']);

    $this->artisan('echoledger:review-sample', ['email' => 'busy@example.test', '--apply' => true])
        ->expectsOutputToContain('already has content (1 recordings, 0 projects)')
        ->assertExitCode(1);
    $this->artisan('echoledger:review-sample', ['email' => 'staff@example.test', '--apply' => true])
        ->expectsOutputToContain('staff account')
        ->assertExitCode(1);
    $this->artisan('echoledger:review-sample', ['email' => 'nobody@example.test', '--apply' => true])
        ->expectsOutputToContain('No account has this email')
        ->assertExitCode(1);

    expect(reviewSampleCounts($busy->id)['recordings'])->toBe(1)
        ->and(reviewSampleCounts($busy->id)['projects'])->toBe(0)
        ->and(reviewSampleCounts($staff->id)['recordings'])->toBe(0);
});
