<?php

declare(strict_types=1);

use App\Models\CaptureSession;
use App\Models\ClientFile;
use App\Models\User;
use App\Services\Screens\ScreenStore;
use App\Services\Storage\StorageAccount;
use App\Services\Storage\StorageMeter;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Tests\Feature\Api\Support\Fixtures;
use Tests\Feature\Security\Support\ApiClient;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;
use Tests\Feature\Storage\Support\StorageFixtures as St;

/*
| STO-B (docs/PLAN_STORAGE.md §2): each person's storage counter follows every upload and delete, Trash included, and
| always equals what the nightly recount finds.
*/

uses(ApiClient::class);

beforeEach(function () {
    Fx::fakeRecordingsDisk();
    Filament::setCurrentPanel('app');
    Mail::fake();
});
afterEach(fn () => Fx::cleanupDisks());

function stoCounter(User $user): int
{
    return (int) DB::table('users')->where('id', $user->id)->value('used_bytes');
}

function stoRecount(User $user): int
{
    return app(StorageMeter::class)->count($user->id)['total'];
}

it('keeps the counter equal to the recount through uploads, screens, files, Trash and erasing', function () {
    $user = Fx::user();
    expect(stoCounter($user))->toBe(0);

    // A real upload: assembled and encrypted, its stored size measured from the file.
    $session = Fx::session($user, Fx::device($user));
    $recording = Fx::readyRecording($session, random_bytes(5000));
    expect(stoCounter($user))->toBe((int) $recording->stored_size_bytes)->toBe(stoRecount($user))
        ->and($session->fresh()->size_bytes)->toBe((int) $recording->stored_size_bytes);

    $screen = St::screen($session, 3000);
    expect(stoCounter($user))->toBe((int) $recording->stored_size_bytes + 3000)->toBe(stoRecount($user));

    $client = Fx::client($user);
    $file = ClientFile::query()->withoutGlobalScopes()->create(['workspace_id' => $client->workspace_id, 'user_id' => $user->id, 'client_id' => $client->id,
        'name' => 'brief.pdf', 'mime' => 'application/pdf', 'size_bytes' => 7000, 'status' => 'ready']);
    $all = (int) $recording->stored_size_bytes + 3000 + 7000;
    expect(stoCounter($user))->toBe($all)->toBe(stoRecount($user));

    // Trash still counts, as Trash.
    $session->delete();
    $parts = app(StorageMeter::class)->count($user->id);
    expect(stoCounter($user))->toBe($all)->and($parts['trash'])->toBe((int) $recording->stored_size_bytes + 3000)->and($parts['audio'])->toBe(0);

    // Restored, then a screen taken off the timeline (a bulk delete, no model event).
    $session->restore();
    app(ScreenStore::class)->delete($screen);
    expect(stoCounter($user))->toBe((int) $recording->stored_size_bytes + 7000)->toBe(stoRecount($user));

    // Erased for good (the end of Trash): its audio goes.
    $session->delete();
    emptyUndoBin();
    $file->delete();
    expect(stoCounter($user))->toBe(0)->toBe(stoRecount($user))->and($session->fresh() ?? CaptureSession::withTrashed()->find($session->id))->not->toBeNull();
});

it('counts a recording for its maker only: sending it to someone adds nothing to theirs; a copy they save is theirs', function () {
    $sender = Fx::user();
    $receiver = Fx::user();
    $session = Fx::session($sender, $device = Fx::device($sender), ['title' => 'Sent']);
    $recording = Fx::readyRecording($session, Fixtures::audio(4000));

    $this->api(Fx::token($device))->postJson("/api/sessions/{$session->id}/send", ['to' => [$receiver->email]])->assertCreated();
    expect(stoCounter($receiver))->toBe(0)->and(stoCounter($sender))->toBe((int) $recording->stored_size_bytes);

    $token = Fx::token(Fx::device($receiver));
    $item = $this->api($token)->getJson('/api/shared-with-me')->assertOk()->json('data.0.id');
    $this->api($token)->postJson("/api/shared-with-me/{$item}/save")->assertSuccessful();
    expect(stoCounter($receiver))->toBeGreaterThan(0)->toBe(stoRecount($receiver))
        ->and(stoCounter($sender))->toBe((int) $recording->stored_size_bytes);
});

it('corrects drift at night and logs it with the person\'s id and the numbers only', function () {
    $user = Fx::user();
    $other = Fx::user();
    $session = St::recording($user, 10 * St::MB);
    St::screen($session, 1000);
    DB::table('users')->where('id', $user->id)->update(['used_bytes' => 123]);
    DB::table('capture_sessions')->where('id', $session->id)->update(['size_bytes' => 0]);
    Log::spy();

    $this->artisan('storage:recount')->assertSuccessful();

    expect(stoCounter($user))->toBe(10 * St::MB + 1000)->and(stoCounter($other))->toBe(0)
        ->and((int) DB::table('capture_sessions')->where('id', $session->id)->value('size_bytes'))->toBe(10 * St::MB + 1000);
    Log::shouldHaveReceived('warning')->once()->withArgs(fn (string $message, array $context): bool => $message === 'Storage counter drifted and was corrected'
        && $context === ['user_id' => $user->id, 'was' => 123, 'now' => 10 * St::MB + 1000]);
});

it('never lowers a counter an upload moved while the night\'s recount ran', function () {
    $user = Fx::user();
    St::recording($user, 10 * St::MB);
    DB::table('users')->where('id', $user->id)->update(['used_bytes' => 0]);
    // An upload lands after the recount read everyone's totals and counters, before it writes.
    $landed = false;
    DB::listen(function ($query) use ($user, &$landed): void {
        if (! $landed && str_contains(plainSql($query->sql), 'from users') && str_contains($query->sql, 'used_bytes') && str_starts_with(strtolower($query->sql), 'select')) {
            $landed = true;
            St::recording($user, 5 * St::MB);
        }
    });

    $report = app(StorageMeter::class)->recountAll();

    expect($landed)->toBeTrue()->and(stoCounter($user))->toBe(15 * St::MB)->and(stoCounter($user))->toBe(stoRecount($user))
        ->and($report['corrected'])->toBe(0);
});

it('logs no drift for the first count, when every counter is new', function () {
    $user = Fx::user();
    St::recording($user, 10 * St::MB);
    DB::table('users')->where('id', $user->id)->update(['used_bytes' => 0]);
    Log::spy();

    $report = app(StorageMeter::class)->recountAll(log: false);

    expect($report['corrected'])->toBe(1)->and(stoCounter($user))->toBe(10 * St::MB);
    Log::shouldNotHaveReceived('warning');
});

it('reads the counter for GET /api/v1/storage and writes nothing', function () {
    $user = Fx::user();
    St::recording($user, 10 * St::MB);
    DB::table('users')->where('id', $user->id)->update(['used_bytes' => 7 * St::MB, 'storage_counted_at' => null]);
    $token = Fx::token(Fx::device($user));
    $writes = [];
    DB::listen(function ($query) use (&$writes): void {
        if (preg_match('/^\s*(update|insert|delete)\b/i', $query->sql) === 1 && ! str_contains($query->sql, 'personal_access_tokens') && preg_match('/\bdevices\b/', $query->sql) !== 1) {
            $writes[] = $query->sql;
        }
    });

    $this->api($token)->getJson('/api/v1/storage')->assertOk()->assertJsonPath('data.used_bytes', 7 * St::MB)
        ->assertJsonPath('data.breakdown.audio', 10 * St::MB);

    expect($writes)->toBe([])->and(stoCounter($user))->toBe(7 * St::MB)
        ->and(DB::table('users')->where('id', $user->id)->value('storage_counted_at'))->toBeNull();
});

it('measures in GB of 1,024 MB', function () {
    $user = Fx::user();
    St::plan($user, 1024 ** 3);
    St::recording($user, 512 * St::MB);

    expect(app(StorageAccount::class)->totalBytes($user->id))->toBe(1_073_741_824)
        ->and(StorageAccount::percent(stoCounter($user), 1024 ** 3))->toBe(50.0)
        ->and(app(StorageAccount::class)->summary($user)['text'])->toBe('512 MB of 1 GB used');
});

it('works out hours left from the person\'s own bytes per hour', function () {
    $user = Fx::user();
    St::plan($user, 1024 ** 3);
    $account = app(StorageAccount::class);
    // No calls of their own yet: the 14 MB an hour guess.
    expect($account->bytesPerHour($user->id))->toBe(StorageAccount::DEFAULT_BYTES_PER_HOUR);

    // Two hours of calls in 200 MB: 100 MB an hour; 824 MB free hold 8 hours.
    St::recording($user, 100 * St::MB, ['duration_ms' => 3_600_000]);
    St::recording($user, 100 * St::MB, ['duration_ms' => 3_600_000]);
    expect($account->bytesPerHour($user->id))->toBe(100 * St::MB)
        ->and($account->summary($user)['hours_left'])->toBe(8);
});

it('sends the person\'s own Keep recordings for as retention_days, not the plan\'s default, and null when never deleted', function () {
    $user = Fx::user();
    St::plan($user, 10 * St::MB * 1024, ['retention_days' => 30]);
    $token = Fx::token(Fx::device($user));

    // The plan's default while they have not chosen; their own shorter choice once they have.
    $this->api($token)->getJson('/api/v1/storage')->assertOk()->assertJsonPath('data.retention_days', 30);
    $user->forceFill(['retention_days' => 7])->save();
    $this->api($token)->getJson('/api/v1/storage')->assertOk()->assertJsonPath('data.retention_days', 7);
    // The same days GET /api/storage sends (0 there for never).
    $this->api($token)->getJson('/api/storage')->assertOk()->assertJsonPath('retention_days', 7);

    // A plan that keeps recordings for good, and the person chose Never delete: null.
    St::plan($user, 10 * St::MB * 1024, ['retention_days' => null, 'never_delete_allowed' => true]);
    $user->forceFill(['retention_days' => 0])->save();
    $this->api($token)->getJson('/api/v1/storage')->assertOk()->assertJsonPath('data.retention_days', null);
    $this->api($token)->getJson('/api/storage')->assertOk()->assertJsonPath('retention_days', 0);
});
