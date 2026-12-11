<?php

declare(strict_types=1);

use App\Enums\WorkspaceRole;
use App\Models\CaptureSession;
use App\Models\Client;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Workspaces\Workspaces;
use Tests\Feature\Api\Support\InteractsWithDeviceApi;

uses(InteractsWithDeviceApi::class);

require_once __DIR__.'/../Accounts/Support/account_helpers.php';

/*
 * docs/API.md "Archived projects (since 2.0.0-ae)" (UX-09): a project leaves the default list with its subprojects and
 * comes back with them; nothing in it changes, nothing new goes into it, and only the person who made it does either.
 */

beforeEach(function () {
    [$this->device, $this->token] = $this->enroll(platform: 'android');
    $this->asToken($this->token);
});

function archiveProject(object $test, string $name, ?Client $parent = null): Client
{
    return Client::factory()->create(['user_id' => $test->device->user_id, 'name' => $name, 'parent_id' => $parent?->id]);
}

/** @return list<string> the names GET /api/clients lists, with ?archived=1 when [$archived] */
function listedProjects(object $test, bool $archived = false): array
{
    return collect($test->getJson('/api/clients'.($archived ? '?archived=1' : ''))->assertOk()->json('data'))->pluck('name')->sort()->values()->all();
}

describe('archive', function () {
    it('archives a project with every subproject in it and leaves it out of the default list', function () {
        $acme = archiveProject($this, 'Acme');
        $web = archiveProject($this, 'Website', $acme);
        $launch = archiveProject($this, 'Launch', $web);
        archiveProject($this, 'Nova');
        $call = CaptureSession::factory()->create(['user_id' => $this->device->user_id, 'device_id' => $this->device->id, 'client_id' => $web->id]);
        expect($this->getJson('/api/clients')->json('data.0'))->toHaveKey('archived_at', null);

        $this->travel(1)->minutes();
        $data = $this->postJson("/api/clients/{$acme->id}/archive")->assertOk()->json('data');

        expect($data['id'])->toBe($acme->id)->and($data['archived_at'])->toBe(now()->toAtomString())
            ->and($web->fresh()->archived_at?->toAtomString())->toBe($data['archived_at'])
            ->and($launch->fresh()->archived_at?->toAtomString())->toBe($data['archived_at'])
            // Devices pick it up on their next sync.
            ->and($launch->fresh()->updated_at->toAtomString())->toBe($data['archived_at'])
            ->and(listedProjects($this))->toBe(['Nova'])
            ->and(listedProjects($this, archived: true))->toBe(['Acme', 'Launch', 'Nova', 'Website'])
            // Nothing in it changes: its recordings stay where they are.
            ->and($call->fresh()->client_id)->toBe($web->id);
        $archived = collect($this->getJson('/api/clients?archived=1')->json('data'))->keyBy('name');
        expect($archived['Website']['archived_at'])->toBe($data['archived_at'])->and($archived['Nova']['archived_at'])->toBeNull()
            ->and($archived['Website']['path'])->toBe([['id' => $acme->id, 'name' => 'Acme']]);
    });

    it('is idempotent and keeps when each one was archived', function () {
        $acme = archiveProject($this, 'Acme');
        $web = archiveProject($this, 'Website', $acme);
        $first = $this->postJson("/api/clients/{$web->id}/archive")->assertOk()->json('data.archived_at');

        $this->travel(1)->hours();
        $this->postJson("/api/clients/{$web->id}/archive")->assertOk()->assertJsonPath('data.archived_at', $first);
        $second = $this->postJson("/api/clients/{$acme->id}/archive")->assertOk()->json('data.archived_at');

        expect($second)->not->toBe($first)->and($web->fresh()->archived_at?->toAtomString())->toBe($first);
    });
});

describe('unarchive', function () {
    it('brings the project back with its subprojects and every archived project above it', function () {
        $acme = archiveProject($this, 'Acme');
        $web = archiveProject($this, 'Website', $acme);
        $launch = archiveProject($this, 'Launch', $web);
        $design = archiveProject($this, 'Design', $acme);
        $this->postJson("/api/clients/{$acme->id}/archive")->assertOk();

        $this->postJson("/api/clients/{$web->id}/unarchive")->assertOk()->assertJsonPath('data.archived_at', null);

        // Website is never left inside an archived Acme; Design, archived with Acme, stays archived.
        expect(listedProjects($this))->toBe(['Acme', 'Launch', 'Website'])
            ->and($launch->fresh()->archived_at)->toBeNull()
            ->and($design->fresh()->archived_at)->not->toBeNull();
        $acmeRow = collect($this->getJson('/api/clients')->json('data'))->firstWhere('name', 'Acme');
        expect($acmeRow['children_count'])->toBe(1);
    });

    it('answers 200 and changes nothing for a project that is not archived', function () {
        $acme = archiveProject($this, 'Acme');
        $updated = $acme->updated_at->toAtomString();
        $this->travel(1)->minutes();

        $this->postJson("/api/clients/{$acme->id}/unarchive")->assertOk()->assertJsonPath('data.archived_at', null);
        expect($acme->fresh()->updated_at->toAtomString())->toBe($updated);
    });
});

describe('counts', function () {
    it('counts every recording below a project, archived subfolders too, and only the subfolders listed under it', function () {
        $acme = archiveProject($this, 'Acme');
        $web = archiveProject($this, 'Website', $acme);
        $launch = archiveProject($this, 'Launch', $web);
        archiveProject($this, 'Design', $acme);
        foreach ([$acme, $web, $launch, $launch] as $project) {
            CaptureSession::factory()->create(['user_id' => $this->device->user_id, 'device_id' => $this->device->id, 'client_id' => $project->id]);
        }
        $this->postJson("/api/clients/{$web->id}/archive")->assertOk();

        // The library lists all four for Acme with its subfolders; Acme's count says the same.
        $this->getJson("/api/library?client_id={$acme->id}&include_subfolders=1")->assertOk()->assertJsonCount(4, 'data');
        $live = collect($this->getJson('/api/clients')->json('data'))->keyBy('name');
        expect($live['Acme']['nested_session_count'])->toBe(4)->and($live['Acme']['session_count'])->toBe(1)
            ->and($live['Acme']['children_count'])->toBe(1);

        // With the archived ones listed too: Website sits under Archived, not under Acme, and counts its own Launch.
        $all = collect($this->getJson('/api/clients?archived=1')->json('data'))->keyBy('name');
        expect($all['Acme']['children_count'])->toBe(1)->and($all['Acme']['nested_session_count'])->toBe(4)
            ->and($all['Website']['children_count'])->toBe(1)->and($all['Website']['nested_session_count'])->toBe(3);
        $this->patchJson("/api/clients/{$acme->id}", ['pinned' => true])->assertOk()
            ->assertJsonPath('data.children_count', 1)->assertJsonPath('data.nested_session_count', 4);
    });
});

describe('names', function () {
    it('says when the name in the folder is an archived project\'s', function () {
        $acme = archiveProject($this, 'Acme');
        $web = archiveProject($this, 'Website', $acme);
        archiveProject($this, 'Design', $acme);
        $this->postJson("/api/clients/{$web->id}/archive")->assertOk();

        $this->postJson('/api/clients', ['name' => 'website', 'parent_id' => $acme->id])->assertStatus(422)
            ->assertJsonPath('code', 'validation_failed')
            ->assertJsonPath('errors.name.0', 'An archived project has this name. Unarchive it or pick another name.');
        // A project that is not archived keeps the usual words.
        $this->postJson('/api/clients', ['name' => 'Design', 'parent_id' => $acme->id])->assertStatus(422)
            ->assertJsonPath('errors.name.0', 'A project with this name is already in this folder.');
        expect(Client::query()->where('parent_id', $acme->id)->count())->toBe(2);
    });
});

describe('what goes into an archived project', function () {
    it('refuses a new or moved project inside it, and keeps one already there through a rename', function () {
        $acme = archiveProject($this, 'Acme');
        $web = archiveProject($this, 'Website', $acme);
        $nova = archiveProject($this, 'Nova');
        $this->postJson("/api/clients/{$acme->id}/archive")->assertOk();

        $this->postJson('/api/clients', ['name' => 'Ads', 'parent_id' => $acme->id])->assertStatus(409)
            ->assertJsonPath('code', 'project_archived')->assertJsonPath('message', 'That project is archived. Unarchive it first.');
        $this->patchJson("/api/clients/{$nova->id}", ['parent_id' => $web->id])->assertStatus(409)->assertJsonPath('code', 'project_archived');
        expect($nova->fresh()->parent_id)->toBeNull()->and(Client::query()->where('name', 'Ads')->exists())->toBeFalse();

        $this->patchJson("/api/clients/{$web->id}", ['name' => 'Site', 'parent_id' => $acme->id, 'pinned' => true])->assertOk()
            ->assertJsonPath('data.name', 'Site')->assertJsonPath('data.pinned', true);
        // Moved out to the top, it stays archived.
        $this->patchJson("/api/clients/{$web->id}", ['parent_id' => null])->assertOk()->assertJsonPath('data.parent_id', null);
        expect($web->fresh()->archived_at)->not->toBeNull()->and(listedProjects($this))->toBe(['Nova']);
    });
});

describe('who', function () {
    it('is the person who made the project: 404 for anyone else\'s, 403 for a viewer', function () {
        $mate = withoutWorkspace(User::factory()->create());
        $team = Workspace::query()->findOrFail($this->device->workspace_id);
        app(Workspaces::class)->addMember($team, $mate, WorkspaceRole::Member);
        $theirs = Client::factory()->create(['user_id' => $mate->id, 'workspace_id' => $team->id, 'name' => 'Theirs']);
        $mine = archiveProject($this, 'Mine');

        foreach (['archive', 'unarchive'] as $action) {
            $this->postJson("/api/clients/{$theirs->id}/{$action}")->assertNotFound()->assertJsonPath('code', 'client_not_found');
        }
        expect($theirs->fresh()->archived_at)->toBeNull();

        $viewer = withoutWorkspace(User::factory()->create());
        app(Workspaces::class)->addMember($team, $viewer, WorkspaceRole::Viewer);
        [, $viewerToken] = $this->enroll($viewer->fresh());
        $this->asToken($viewerToken)->postJson("/api/clients/{$mine->id}/archive")->assertForbidden()->assertJsonPath('code', 'not_allowed');
        expect($mine->fresh()->archived_at)->toBeNull();
    });
});
