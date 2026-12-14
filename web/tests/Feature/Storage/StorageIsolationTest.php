<?php

declare(strict_types=1);

use App\Enums\WorkspaceRole;
use App\Filament\Admin\Pages\StorageAlertsSettings;
use App\Filament\Admin\Pages\StorageReports;
use App\Models\CaptureSession;
use App\Models\Plan;
use App\Services\Workspaces\Workspaces;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Mail;
use Tests\Feature\Security\Support\ApiClient;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;
use Tests\Feature\Storage\Support\StorageFixtures as St;

/*
| STO-B: tenant isolation on every storage endpoint. A person sees and frees their own storage only, also in a workspace
| they share; a viewer frees nothing; the admin pages are for staff only.
*/

uses(ApiClient::class);

beforeEach(function () {
    Fx::fakeRecordingsDisk();
    Filament::setCurrentPanel('app');
    Mail::fake();
});
afterEach(fn () => Fx::cleanupDisks());

/** An owner and a member of one team workspace, and someone else, each with their own recordings and Trash. */
function stoTeam(): array
{
    $owner = Fx::user();
    $team = app(Workspaces::class)->createFor($owner, 'Team', Plan::query()->create(['key' => 'sto-iso', 'name' => 'Team', 'storage_bytes' => 1024 ** 3]));
    $owner->forceFill(['current_workspace_id' => $team->id])->save();
    $member = Fx::user();
    app(Workspaces::class)->addMember($team, $member, WorkspaceRole::Member);
    $member->forceFill(['current_workspace_id' => $team->id])->save();
    $stranger = Fx::user();

    $mk = function ($user, int $mb, int $days): CaptureSession {
        return St::transcribed($user, $mb * St::MB, ['workspace_id' => $user->fresh()->current_workspace_id, 'started_at' => now()->subDays($days)]);
    };
    $ownerOld = $mk($owner, 30, 60);
    $memberOld = $mk($member, 20, 60);
    $strangerOld = $mk($stranger, 40, 60);
    $ownerBinned = $mk($owner, 5, 1);
    $ownerBinned->delete();

    return compact('team', 'owner', 'member', 'stranger', 'ownerOld', 'memberOld', 'strangerOld', 'ownerBinned');
}

it('gives each person their own storage only, in a shared workspace too', function () {
    $t = stoTeam();

    $mine = $this->api(Fx::token(Fx::device($t['member'], ['workspace_id' => $t['team']->id])))->getJson('/api/v1/storage')->assertOk()->json('data');
    expect($mine['used_bytes'])->toBe(20 * St::MB)->and($mine['breakdown'])->toBe(['audio' => 20 * St::MB, 'screens' => 0, 'files' => 0, 'trash' => 0])
        // Their own workspace is on Personal, which has no limit: the biggest storage of their workspaces wins.
        ->and($mine['total_bytes'])->toBeNull()->and($mine['level'])->toBe('ok');

    $owners = $this->api(Fx::token(Fx::device($t['owner'], ['workspace_id' => $t['team']->id])))->getJson('/api/v1/storage')->assertOk()->json('data');
    expect($owners['used_bytes'])->toBe(35 * St::MB)->and($owners['breakdown']['trash'])->toBe(5 * St::MB);

    $this->api()->getJson('/api/v1/storage')->assertUnauthorized();
    $this->api()->postJson('/api/v1/storage/free-up', ['preview' => true])->assertUnauthorized();
});

it('frees only the asking person\'s recordings and Trash, never a teammate\'s or anyone else\'s', function () {
    $t = stoTeam();
    $token = Fx::token(Fx::device($t['member'], ['workspace_id' => $t['team']->id]));

    $preview = $this->api($token)->postJson('/api/v1/storage/free-up', ['preview' => true, 'old_audio_days' => 30, 'empty_trash' => true])->assertOk()->json('data');
    expect($preview['items']['old_audio'])->toBe(['count' => 1, 'bytes' => 20 * St::MB, 'frees_now' => false, 'permanent' => false])
        ->and($preview['items']['empty_trash'])->toBe(['count' => 0, 'bytes' => 0, 'frees_now' => true, 'permanent' => true]);

    $this->api($token)->postJson('/api/v1/storage/free-up', ['preview' => false, 'old_audio_days' => 30, 'empty_trash' => true])->assertOk();

    expect($t['memberOld']->fresh()->audio_deleted_at)->not->toBeNull()
        ->and($t['ownerOld']->fresh()->audio_deleted_at)->toBeNull()
        ->and($t['strangerOld']->fresh()->audio_deleted_at)->toBeNull()
        ->and(CaptureSession::acrossPeople()->withTrashed()->find($t['ownerBinned']->id)->media_erased_at)->toBeNull();
});

it('lets a viewer read their storage but free nothing', function () {
    $t = stoTeam();
    $viewer = Fx::user();
    app(Workspaces::class)->addMember($t['team'], $viewer, WorkspaceRole::Viewer);
    $token = Fx::token(Fx::device($viewer, ['workspace_id' => $t['team']->id]));

    $this->api($token)->getJson('/api/v1/storage')->assertOk()->assertJsonPath('data.used_bytes', 0);
    $this->api($token)->postJson('/api/v1/storage/free-up', ['preview' => false, 'old_audio_days' => 0, 'empty_trash' => true])->assertForbidden();
    expect($t['ownerOld']->fresh()->audio_deleted_at)->toBeNull();
});

it('keeps the storage admin pages for staff', function () {
    $this->actingAs(Fx::user(), 'web');
    $this->get(StorageAlertsSettings::getUrl(panel: 'admin'))->assertForbidden();
    $this->get(StorageReports::getUrl(panel: 'admin'))->assertForbidden();

    $this->actingAs(Fx::superAdmin(), 'web');
    $this->get(StorageAlertsSettings::getUrl(panel: 'admin'))->assertOk()->assertSee('Quiet hours');
    $this->get(StorageReports::getUrl(panel: 'admin'))->assertOk()->assertSee('Server disk');
});
