<?php

declare(strict_types=1);

use App\Enums\WorkspaceRole;
use App\Models\CaptureSession;
use App\Models\Plan;
use App\Models\StorageBonus;
use App\Services\Entitlements\Entitlements;
use App\Services\Storage\StorageAccount;
use App\Services\Workspaces\Workspaces;
use Filament\Facades\Filament;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Tests\Feature\Security\Support\ApiClient;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;
use Tests\Feature\Storage\Support\StorageFixtures as St;

/*
| STO-B (docs/PLAN_STORAGE.md §2, §4): the total is the plan + bonus storage + add-ons; at 100 % (or when an upload does
| not fit) uploads answer 507 storage_full, while reading, playing, searching, exporting, deleting and transcribing stored
| audio go on. A smaller plan never deletes anything.
*/

uses(ApiClient::class);

beforeEach(function () {
    Fx::fakeRecordingsDisk();
    Filament::setCurrentPanel('app');
    Mail::fake();
});
afterEach(fn () => Fx::cleanupDisks());

it('adds up plan, running bonuses and add-ons; an ended bonus no longer counts', function () {
    $user = Fx::user();
    St::plan($user, 2 * 1024 ** 3);
    $account = app(StorageAccount::class);
    StorageBonus::query()->create(['user_id' => $user->id, 'bytes' => 1024 ** 3, 'expires_at' => now()->addMonth(), 'reason' => 'Launch gift']);
    StorageBonus::query()->create(['user_id' => $user->id, 'bytes' => 512 * St::MB, 'expires_at' => null, 'reason' => 'Support']);
    StorageBonus::query()->create(['user_id' => $user->id, 'bytes' => 5 * 1024 ** 3, 'expires_at' => now()->subDay(), 'reason' => 'Over']);
    StorageBonus::query()->create(['user_id' => Fx::user()->id, 'bytes' => 9 * 1024 ** 3, 'reason' => 'Someone else']);

    expect($account->planBytes($user->id))->toBe(2 * 1024 ** 3)
        ->and($account->bonusBytes($user->id))->toBe(1024 ** 3 + 512 * St::MB)
        ->and($account->addonBytes($user->id))->toBe(0)
        ->and($account->totalBytes($user->id))->toBe(3 * 1024 ** 3 + 512 * St::MB);

    $this->travel(32)->days();
    expect($account->totalBytes($user->id))->toBe(2 * 1024 ** 3 + 512 * St::MB);
});

it('takes the biggest storage of the person\'s workspaces, and their own limit over any plan', function () {
    $member = Fx::user();
    St::plan($member, 2 * 1024 ** 3);
    $owner = Fx::user();
    $team = app(Workspaces::class)->createFor($owner, 'Team', Plan::query()->create(['key' => 'sto-team', 'name' => 'Team', 'storage_bytes' => 50 * 1024 ** 3]));
    $team->members()->attach($member->id, ['role' => WorkspaceRole::Member->value]);
    $account = app(StorageAccount::class);

    expect($account->totalBytes($member->id))->toBe(50 * 1024 ** 3)->and($account->plan($member->id)->key)->toBe('sto-team');

    $member->forceFill(['entitlement_overrides' => ['limits' => ['storage_bytes' => 1024 ** 3]]])->save();
    expect($account->totalBytes($member->id))->toBe(1024 ** 3);
    $member->forceFill(['entitlement_overrides' => ['limits' => ['storage_bytes' => null]]])->save();
    expect($account->totalBytes($member->id))->toBeNull();
});

it('answers 507 storage_full with a clear body at 100%, and when an upload does not fit', function () {
    $user = Fx::user();
    $device = Fx::device($user, ['app_version' => '1.7.0']);
    St::plan($user, 10 * St::MB, ['full_device_days' => 5]);
    St::recording($user, 9 * St::MB);
    $token = Fx::token($device);

    // 9 of 10 MB: a 2 MB recording does not fit.
    $this->api($token)->postJson('/api/sessions', Fx::sessionPayload(['artifacts' => [Fx::artifact(['size_bytes' => 2 * St::MB])]]))
        ->assertStatus(507)
        ->assertJson(['code' => 'storage_full', 'message' => StorageAccount::FULL_MESSAGE, 'limit' => 'storage_bytes', 'used_bytes' => 9 * St::MB,
            'total_bytes' => 10 * St::MB, 'incoming_bytes' => 2 * St::MB, 'full_device_days' => 5, 'actions' => ['free_up', 'get_more']]);
    // A small one still fits.
    $this->api($token)->postJson('/api/sessions', Fx::sessionPayload(['artifacts' => [Fx::artifact(['size_bytes' => 1000])]]))->assertCreated();

    // At 100 % nothing more is added: a recording, a screen moment, a project file.
    St::recording($user, St::MB);
    $session = Fx::session($user, $device);
    $this->api($token)->postJson('/api/sessions', Fx::sessionPayload(['artifacts' => [Fx::artifact(['size_bytes' => 10])]]))
        ->assertStatus(507)->assertJsonPath('level', 'full');
    $png = UploadedFile::fake()->image('s.png', 8, 8);
    $this->api($token)->post("/api/sessions/{$session->id}/screens", ['image' => $png, 'at_ms' => 0, 'width' => 8, 'height' => 8, 'trigger' => 'manual',
        'sha256' => hash_file('sha256', $png->getPathname())])->assertStatus(507)->assertJsonPath('code', 'storage_full');
    $client = Fx::client($user);
    $this->api($token)->post("/api/clients/{$client->id}/files", ['file' => UploadedFile::fake()->createWithContent('brief.txt', 'Hello')])
        ->assertStatus(507)->assertJsonPath('code', 'storage_full');
});

it('tells a refused recording at once, once per recording however often the device tries again', function () {
    $user = Fx::user();
    $device = Fx::device($user, ['app_version' => '1.7.0']);
    St::plan($user, St::MB);
    St::recording($user, St::MB);
    $session = Fx::session($user, $device);
    $token = Fx::token($device);

    foreach ([1, 2, 3] as $try) {
        $this->api($token)->postJson("/api/sessions/{$session->id}/recordings", Fx::artifact(['size_bytes' => 500]))->assertStatus(507);
    }

    $items = $user->notifications()->where('dedupe_key', 'storage_alert')->get();
    expect($items)->toHaveCount(1)
        ->and($items->first()->data['viewData']['level'])->toBe('refused')
        ->and((int) $items->first()->repeat_count)->toBe(1);
});

it('tells a recording refused on create or finish once, though the refusal rolls the rest back and retries make new sessions', function () {
    $user = Fx::user();
    $device = Fx::device($user, ['app_version' => '1.7.0']);
    St::plan($user, St::MB);
    St::recording($user, St::MB);
    $token = Fx::token($device);
    $artifact = Fx::artifact(['size_bytes' => 500, 'sha256' => str_repeat('b', 64)]);

    // A one-shot create: each retry is a new session (a new client_ref), the same file.
    foreach ([1, 2, 3] as $try) {
        $this->api($token)->postJson('/api/sessions', Fx::sessionPayload(['artifacts' => [$artifact]]))->assertStatus(507);
    }
    $items = $user->notifications()->where('dedupe_key', 'storage_alert')->get();
    expect($items)->toHaveCount(1)
        ->and($items->first()->data['viewData']['level'])->toBe('refused')
        ->and((int) $items->first()->repeat_count)->toBe(1);

    // A finish (its own transaction) of another file: told once more, then no more.
    $open = Fx::session($user, $device, ['status' => 'recording', 'ended_at' => null]);
    $other = Fx::artifact(['size_bytes' => 500, 'sha256' => str_repeat('c', 64)]);
    foreach ([1, 2] as $try) {
        $this->api($token)->postJson("/api/sessions/{$open->id}/finish", ['ended_at' => now()->toIso8601String(), 'duration_ms' => 1000, 'artifacts' => [$other]])
            ->assertStatus(507);
    }
    expect($open->refresh()->status->value)->toBe('recording');
    $items = $user->notifications()->where('dedupe_key', 'storage_alert')->get();
    expect($items)->toHaveCount(1)->and((int) $items->first()->repeat_count)->toBe(2);
});

it('counts uploads still under way, so several started near the limit cannot all get in', function () {
    $user = Fx::user();
    $device = Fx::device($user, ['app_version' => '1.7.0']);
    St::plan($user, 10 * St::MB);
    St::recording($user, 6 * St::MB);
    $token = Fx::token($device);
    $artifact = fn (string $sha) => Fx::artifact(['size_bytes' => 3 * St::MB, 'sha256' => str_repeat($sha, 64)]);

    // 6 of 10 MB: the first 3 MB upload starts, the second would pass 10 MB with it.
    $this->api($token)->postJson('/api/sessions', Fx::sessionPayload(['artifacts' => [$artifact('1')]]))->assertCreated();
    $this->api($token)->postJson('/api/sessions', Fx::sessionPayload(['artifacts' => [$artifact('2')]]))
        ->assertStatus(507)->assertJsonPath('used_bytes', 6 * St::MB);
    // One upload left a day ago is abandoned: it no longer holds the room.
    $this->travel(StorageAccount::UPLOADING_HOURS + 1)->hours();
    $this->api($token)->postJson('/api/sessions', Fx::sessionPayload(['artifacts' => [$artifact('3')]]))->assertCreated();
});

it('keeps reading, playing, searching, exporting, deleting and transcribing working when full', function () {
    $user = Fx::user();
    $device = Fx::device($user, ['app_version' => '1.7.0']);
    $session = Fx::session($user, $device, ['title' => 'Full account', 'status' => 'completed']);
    Fx::readyRecording($session, random_bytes(2 * St::MB));
    St::plan($user, St::MB);
    $transcript = Fx::transcript($session, 'Words still readable.');
    $other = Fx::session($user, $device, ['status' => 'completed']);
    expect(app(StorageAccount::class)->isFull($user->id))->toBeTrue();
    $token = Fx::token($device);

    $this->api($token)->getJson('/api/library')->assertOk();
    $playback = $this->api($token)->getJson("/api/sessions/{$session->id}")->assertOk()->json('playback_url');
    expect($playback)->toBeString();
    $this->api(null, false)->get($playback)->assertSuccessful();
    $this->api($token)->getJson("/api/transcripts/{$transcript->id}")->assertOk();
    $this->api($token)->getJson('/api/search?q=readable')->assertOk();
    $this->api($token)->getJson('/api/v1/storage')->assertOk()->assertJsonPath('data.level', 'full');
    $this->api($token)->get("/api/transcripts/{$transcript->id}/export?format=txt")->assertOk();
    $this->api($token)->postJson('/api/sessions/export', ['ids' => [$session->id], 'format' => 'txt'])->assertOk();
    // Transcribing stored audio adds (almost) nothing: never refused for storage.
    $retranscribe = $this->api($token)->postJson("/api/sessions/{$session->id}/retranscribe", []);
    expect($retranscribe->status())->not->toBe(507);
    $this->api($token)->deleteJson("/api/sessions/{$other->id}")->assertNoContent();
});

it('deletes nothing when the plan becomes smaller than what is used: the account is full', function () {
    $user = Fx::user();
    $plan = St::plan($user, 100 * St::MB);
    $sessions = collect([1, 2, 3])->map(fn () => St::recording($user, 30 * St::MB));
    expect(app(StorageAccount::class)->isFull($user->id))->toBeFalse();

    $plan->forceFill(['storage_bytes' => 50 * St::MB])->save();
    app(Entitlements::class)->forget();
    $this->artisan('storage:alerts')->assertSuccessful();

    expect(CaptureSession::acrossPeople()->whereIn('id', $sessions->pluck('id'))->count())->toBe(3)
        ->and((int) DB::table('recordings')->whereIn('capture_session_id', $sessions->pluck('id'))->whereNotNull('stored_path')->count())->toBe(3)
        ->and(app(StorageAccount::class)->isFull($user->id))->toBeTrue()
        ->and($user->fresh()->alert_level)->toBe('full');
    $this->api(Fx::token(Fx::device($user, ['app_version' => '1.7.0'])))->postJson('/api/sessions', Fx::sessionPayload())->assertStatus(507);
});
