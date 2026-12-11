<?php

declare(strict_types=1);

use App\Enums\WorkspaceRole;
use App\Filament\Resources\Clients\Pages\CreateClient;
use App\Filament\Resources\Clients\Pages\ListClients;
use App\Filament\Resources\Clients\Pages\ViewClient;
use App\Filament\Support\SharingActions;
use App\Livewire\Shell\Sidebar;
use App\Models\Client;
use App\Models\Workspace;
use App\Services\InterfaceFlags;
use App\Services\Projects\ProjectTree;
use App\Services\Workspaces\Workspaces;
use Filament\Facades\Filament;
use Livewire\Livewire;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

/*
 * UX-09 on the web console (docs/API.md "Archived projects"): Archive and Unarchive from the Projects panel's menu and
 * from the project's page, the panel's Archived folded last, no list or folder picker offering an archived project,
 * and the 409 project_archived words when a project would go into one anyway.
 */

beforeEach(function () {
    $this->owner = Fx::user();
    $this->ws = (int) $this->owner->current_workspace_id;
    Filament::setCurrentPanel('app');
    foreach (InterfaceFlags::UI_V2 as $flag) {
        app(InterfaceFlags::class)->set($flag, true, 0, [], [], 'everyone');
    }
    $this->actingAs($this->owner->fresh(), 'web');
});

function archiveConsoleProject(object $test, string $name, ?Client $parent = null, ?int $owner = null): Client
{
    return Client::query()->create(['workspace_id' => $test->ws, 'user_id' => $owner ?? $test->owner->id, 'name' => $name, 'parent_id' => $parent?->id]);
}

/** The panel's sidebar on [$url], with [$calls] made on it as its menu makes them. */
function archiveSidebarCall(object $test, array $calls, string $url = '/app/clients'): void
{
    app('auth')->forgetGuards();
    $html = (string) $test->actingAs($test->owner->fresh(), 'web')->get($url)->assertOk()->getContent();
    preg_match_all('/wire:snapshot="([^"]*)"[^>]*wire:name="([^"]*)"/s', $html, $found);
    $snapshot = null;
    foreach ($found[2] as $i => $name) {
        if ($name === Sidebar::class) {
            $snapshot = html_entity_decode($found[1][$i], ENT_QUOTES | ENT_HTML5);
        }
    }
    expect($snapshot)->not->toBeNull();
    $test->postJson(Livewire::getUpdateUri(), ['components' => [['snapshot' => $snapshot, 'updates' => [], 'calls' => $calls]]], ['X-Livewire' => 'true'])->assertOk();
}

function archiveMenuPick(string $id): array
{
    return ['path' => '', 'method' => 'objectAction', 'params' => ['project', 'project.archive', $id, null]];
}

it('archives a project from the panel\'s menu, lists it under Archived folded last, and brings it back', function () {
    $acme = archiveConsoleProject($this, 'Acme');
    $site = archiveConsoleProject($this, 'Website', $acme);
    archiveConsoleProject($this, 'Nova');

    $html = (string) $this->get('/app/clients')->assertOk()->getContent();
    expect($html)->not->toContain('data-projects-archived')->toContain('data-v2-object-archived="0"');
    preg_match('~<script type="application/json" data-v2-object-menus>(.*?)</script>~s', $html, $m);
    $menus = json_decode($m[1], true);
    expect($menus['runnable']['project'])->toContain('project.archive')
        ->and(collect($menus['actions'])->firstWhere('id', 'project.archive')['state'])->toBe(['key' => 'archived', 'on' => 'Unarchive']);

    archiveSidebarCall($this, [archiveMenuPick((string) $acme->id)]);
    expect($acme->fresh()->archived_at)->not->toBeNull()->and($site->fresh()->archived_at)->not->toBeNull();

    $html = (string) $this->get('/app/clients')->assertOk()->getContent();
    $archived = substr($html, (int) strpos($html, 'data-projects-archived'));
    // Folded (a closed <details>), with how many, each marked archived so its menu says Unarchive.
    expect($html)->toContain('data-projects-archived')
        ->and($archived)->toMatch('~<details class="v2-sb-fold">\s*<summary class="v2-sb-group-title">Archived&nbsp;<span class="v2-sb-subcount">2</span>~')
        ->toContain('data-v2-object-id="'.$acme->id.'" data-v2-object-pinned="0" data-v2-object-archived="1"')
        ->toContain('data-v2-object-id="'.$site->id.'" data-v2-object-pinned="0" data-v2-object-archived="1"')
        // The menu reads the state from the row.
        ->and($html)->toContain("archived: d.v2ObjectArchived === '1'");

    // Unarchive the subfolder: it comes back with the project above it.
    archiveSidebarCall($this, [archiveMenuPick((string) $site->id)]);
    expect($acme->fresh()->archived_at)->toBeNull()->and($site->fresh()->archived_at)->toBeNull()
        ->and((string) $this->get('/app/clients')->getContent())->not->toContain('data-projects-archived');
});

it('archives and unarchives from the project\'s page, and leaves archived projects out of the projects list', function () {
    $acme = archiveConsoleProject($this, 'Acme');
    archiveConsoleProject($this, 'Nova');

    Livewire::test(ViewClient::class, ['record' => $acme->getKey()])->assertActionVisible('archiveProject')
        ->assertActionHasLabel('archiveProject', 'Archive')->callAction('archiveProject')->assertNotified('Project archived');
    expect($acme->fresh()->archived_at)->not->toBeNull();
    Livewire::test(ListClients::class)->assertCanSeeTableRecords([Client::query()->where('name', 'Nova')->sole()])->assertCanNotSeeTableRecords([$acme]);

    Livewire::test(ViewClient::class, ['record' => $acme->getKey()])->assertActionHasLabel('archiveProject', 'Unarchive')
        ->callAction('archiveProject')->assertNotified('Project unarchived');
    expect($acme->fresh()->archived_at)->toBeNull();
});

it('never offers an archived project as a folder, and says why when one is chosen anyway', function () {
    $acme = archiveConsoleProject($this, 'Acme');
    $site = archiveConsoleProject($this, 'Website', $acme);
    $nova = archiveConsoleProject($this, 'Nova');
    app(ProjectTree::class)->archive($acme);

    expect(SharingActions::folderOptions())->toBe([(string) $nova->id => 'Nova'])
        // A project already inside one keeps it as its choice.
        ->and(array_keys(SharingActions::folderOptions($site->fresh())))->toContain((string) $acme->id)->not->toContain((string) $site->id);

    // Move offers no archived project, so picking one anyway is refused by the form.
    Livewire::test(ViewClient::class, ['record' => $nova->getKey()])
        ->callAction('moveProject', ['parent_id' => (string) $acme->id])->assertHasActionErrors(['parent_id']);
    expect($nova->fresh()->parent_id)->toBeNull();

    // A new subfolder asked for from an archived project's address: the server's words under the field.
    $form = Livewire::test(CreateClient::class)->fillForm(['name' => 'Ads', 'parent_id' => (string) $acme->id])->call('create')
        ->assertHasFormErrors(['parent_id']);
    expect(collect($form->errors()->get('data.parent_id'))->implode(' '))->toContain('That project is archived. Unarchive it first.')
        ->and(Client::query()->where('name', 'Ads')->exists())->toBeFalse();
});

it('changes nothing from a read-only console or on another person\'s project', function () {
    $other = Fx::user();
    $workspace = Workspace::query()->findOrFail($this->ws);
    app(Workspaces::class)->addMember($workspace, $other, WorkspaceRole::Member);
    $theirs = archiveConsoleProject($this, 'Theirs', owner: $other->id);
    archiveSidebarCall($this, [archiveMenuPick((string) $theirs->id)]);
    expect($theirs->fresh()->archived_at)->toBeNull();

    $viewer = Fx::user();
    app(Workspaces::class)->addMember($workspace, $viewer, WorkspaceRole::Viewer);
    $viewer->forceFill(['current_workspace_id' => $this->ws])->save();
    $own = archiveConsoleProject($this, 'Viewer\'s', owner: $viewer->id);
    $this->owner = $viewer;
    archiveSidebarCall($this, [archiveMenuPick((string) $own->id)], '/app/sessions');
    expect($own->fresh()->archived_at)->toBeNull();
});
