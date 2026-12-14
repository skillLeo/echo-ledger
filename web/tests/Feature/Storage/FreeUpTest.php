<?php

declare(strict_types=1);

use App\Models\CaptureSession;
use App\Models\User;
use App\Services\Storage\AudioBin;
use App\Services\Storage\FreeUp;
use App\Services\Storage\StorageMeter;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Tests\Feature\Security\Support\ApiClient;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;
use Tests\Feature\Storage\Support\StorageFixtures as St;

/*
| STO-B (docs/PLAN_STORAGE.md §2, POST /api/v1/storage/free-up): each choice is counted first, and doing it does exactly
| what was counted. Audio goes to Trash (the transcript stays); Empty Trash is for good.
*/

uses(ApiClient::class);

beforeEach(function () {
    Fx::fakeRecordingsDisk();
    Filament::setCurrentPanel('app');
    Mail::fake();
});
afterEach(fn () => Fx::cleanupDisks());

/** @return array{user: User, token: string, old: CaptureSession, young: CaptureSession, kept: CaptureSession, untranscribed: CaptureSession, import: CaptureSession, smallImport: CaptureSession, binned: CaptureSession} */
function stoLibrary(): array
{
    $user = Fx::user();
    $token = Fx::token(Fx::device($user));
    $old = St::transcribed($user, 10 * St::MB, ['started_at' => now()->subDays(40)]);
    $young = St::transcribed($user, 11 * St::MB, ['started_at' => now()->subDays(5)]);
    $kept = St::transcribed($user, 12 * St::MB, ['started_at' => now()->subDays(60), 'keep_forever' => true]);
    $untranscribed = St::recording($user, 13 * St::MB, ['started_at' => now()->subDays(60)]);
    $import = St::transcribed($user, 25 * St::MB, ['started_at' => now()->subDays(2), 'origin' => CaptureSession::ORIGIN_IMPORTED]);
    $smallImport = St::transcribed($user, 5 * St::MB, ['started_at' => now()->subDays(2), 'origin' => CaptureSession::ORIGIN_IMPORTED]);
    $binned = St::recording($user, 7 * St::MB);
    St::screen($binned, St::MB);
    $binned->delete();

    return compact('user', 'token', 'old', 'young', 'kept', 'untranscribed', 'import', 'smallImport', 'binned');
}

it('counts each choice first, and doing it does exactly what was counted', function () {
    $lib = stoLibrary();
    $body = ['old_audio_days' => 30, 'large_imports' => true, 'large_min_mb' => 20, 'empty_trash' => true];

    $preview = $this->api($lib['token'])->postJson('/api/v1/storage/free-up', [...$body, 'preview' => true])->assertOk()->json('data');
    expect($preview['preview'])->toBeTrue()
        ->and($preview['items']['old_audio'])->toBe(['count' => 1, 'bytes' => 10 * St::MB, 'frees_now' => false, 'permanent' => false])
        ->and($preview['items']['large_imports'])->toBe(['count' => 1, 'bytes' => 25 * St::MB, 'frees_now' => false, 'permanent' => false])
        ->and($preview['items']['empty_trash'])->toBe(['count' => 1, 'bytes' => 8 * St::MB, 'frees_now' => true, 'permanent' => true])
        ->and($preview['total'])->toBe(['count' => 3, 'bytes' => 43 * St::MB]);
    // A preview changes nothing.
    expect(CaptureSession::acrossPeople()->whereNotNull('audio_deleted_at')->count())->toBe(0)
        ->and(CaptureSession::acrossPeople()->onlyTrashed()->whereNull('media_erased_at')->count())->toBe(1);

    $applied = $this->api($lib['token'])->postJson('/api/v1/storage/free-up', [...$body, 'preview' => false])->assertOk()->json('data');
    expect($applied['preview'])->toBeFalse()
        ->and($applied['items'])->toBe($preview['items'])
        ->and($applied['total'])->toBe($preview['total']);

    // The audio of the old recording and the big import is in Trash, their transcripts stay; Trash was emptied for good.
    $trashed = CaptureSession::acrossPeople()->whereNotNull('audio_deleted_at')->pluck('id')->sort()->values()->all();
    expect($trashed)->toBe(collect([$lib['old']->id, $lib['import']->id])->sort()->values()->all())
        ->and($lib['old']->fresh()->finalTranscript()->exists())->toBeTrue()
        ->and(CaptureSession::acrossPeople()->withTrashed()->find($lib['binned']->id)->media_erased_at)->not->toBeNull()
        ->and($applied['storage']['breakdown']['trash'])->toBe(35 * St::MB)
        ->and($applied['storage']['used_bytes'])->toBe((10 + 11 + 12 + 13 + 25 + 5) * St::MB);
});

it('leaves recordings kept forever, not transcribed, still recording or younger than the days alone', function () {
    $lib = stoLibrary();
    $recording = St::transcribed($lib['user'], St::MB, ['started_at' => now()->subDays(90), 'status' => 'recording']);

    $preview = app(FreeUp::class)->preview($lib['user'], ['old_audio_days' => 30]);
    expect($preview['items']['old_audio']['count'])->toBe(1);
    app(FreeUp::class)->apply($lib['user'], ['old_audio_days' => 30]);

    foreach ([$lib['young'], $lib['kept'], $lib['untranscribed'], $recording] as $untouched) {
        expect($untouched->fresh()->audio_deleted_at)->toBeNull();
    }
});

it('frees the audio once Trash\'s hours are over, and it can come back until then', function () {
    $lib = stoLibrary();
    app(FreeUp::class)->apply($lib['user'], ['old_audio_days' => 30]);
    $before = app(StorageMeter::class)->count($lib['user']->id);
    expect($before['trash'])->toBe(18 * St::MB);

    expect(app(AudioBin::class)->restore($lib['old']->fresh()))->toBeTrue();
    expect($lib['old']->fresh()->audio_deleted_at)->toBeNull();
    app(FreeUp::class)->apply($lib['user'], ['old_audio_days' => 30]);

    $this->travel(CaptureSession::binHours() + 1)->hours();
    $this->artisan('recordings:retention')->assertSuccessful();

    // The deleted recording's hours are over too: Trash is empty.
    $after = app(StorageMeter::class)->count($lib['user']->id);
    expect($after['trash'])->toBe(0)
        ->and((int) DB::table('users')->where('id', $lib['user']->id)->value('used_bytes'))->toBe($after['total'])
        ->and(DB::table('recordings')->where('capture_session_id', $lib['old']->id)->count())->toBe(0)
        ->and(app(AudioBin::class)->restore($lib['old']->fresh()))->toBeFalse();
});

it('validates the choices and refuses a viewer', function () {
    $lib = stoLibrary();
    $this->api($lib['token'])->postJson('/api/v1/storage/free-up', ['old_audio_days' => 30])->assertUnprocessable();
    $this->api($lib['token'])->postJson('/api/v1/storage/free-up', ['preview' => true, 'old_audio_days' => -1])->assertUnprocessable();
    $this->api($lib['token'])->postJson('/api/v1/storage/free-up', ['preview' => true, 'large_min_mb' => 0, 'large_imports' => true])->assertUnprocessable();
    $this->api(Fx::token(Fx::device($lib['user']), ['library:read']))->postJson('/api/v1/storage/free-up', ['preview' => true])->assertForbidden();
});
