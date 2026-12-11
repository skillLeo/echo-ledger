<?php

declare(strict_types=1);

use App\Enums\WorkspaceRole;
use App\Exceptions\ApiError;
use App\Filament\Resources\CaptureSessions\Pages\ListCaptureSessions;
use App\Filament\Resources\Clients\ClientResource;
use App\Filament\Resources\Clients\Pages\CreateClient;
use App\Filament\Resources\Clients\Pages\ListClients;
use App\Filament\Resources\Clients\Pages\ViewClient;
use App\Filament\Support\ProjectArchive;
use App\Filament\Support\SharingActions;
use App\Filament\Support\Shell;
use App\Livewire\Shell\Sidebar;
use App\Models\Client;
use App\Models\Workspace;
use App\Services\InterfaceFlags;
use App\Services\Projects\ProjectTree;
use App\Services\Workspaces\Workspaces;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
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
        ->and($archived)->toMatch('~<details class="v2-sb-fold"\s+x-effect="[^"]*">\s*<summary class="v2-sb-group-title">Archived&nbsp;<span class="v2-sb-subcount">2</span>~')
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

it('lists an archived subfolder under its archived parent when the project above them is not archived', function () {
    $acme = archiveConsoleProject($this, 'Acme');
    $site = archiveConsoleProject($this, 'Website', $acme);
    $launch = archiveConsoleProject($this, 'Launch', $site);
    app(ProjectTree::class)->archive($site);

    // Website is a top of Archived (its parent is not archived) with Launch under it, as the desktop's panel draws it.
    expect(array_map(fn (array $p): array => [$p['name'], $p['depth']], Shell::projects(archived: true)))->toBe([['Website', 0], ['Launch', 1]])
        ->and(array_column(Shell::projects(), 'name'))->toBe(['Acme']);
    $html = (string) $this->get('/app/clients')->assertOk()->getContent();
    $archived = substr($html, (int) strpos($html, 'data-projects-archived'));
    expect($archived)->toMatch('~<summary class="v2-sb-group-title">Archived&nbsp;<span class="v2-sb-subcount">2</span>~')
        ->toContain('data-v2-object-id="'.$site->id.'"')->toContain('data-v2-object-id="'.$launch->id.'"');
});

it('folds Archived with a chevron, opens it on one of its projects, finds archived projects too, and keeps names on the panel\'s side', function () {
    $acme = archiveConsoleProject($this, 'Acme');
    foreach (range(1, 9) as $n) {
        archiveConsoleProject($this, "Client {$n}");
    }
    $old = archiveConsoleProject($this, 'Old work');
    app(ProjectTree::class)->archive($old);

    $panel = fn (string $url): string => substr($html = (string) $this->get($url)->assertOk()->getContent(), (int) strpos($html, 'data-projects-archived'), 3000);
    // Folded on another page, with the fold's chevron.
    expect($panel('/app/clients/'.$acme->id))->toMatch('~<details class="v2-sb-fold"\s+x-effect~')
        ->toMatch('~<summary class="v2-sb-group-title">Archived&nbsp;<span class="v2-sb-subcount">1</span>\s*<svg[^>]*class="[^"]*v2-sb-caret~');
    // Open on the archived project's own page.
    expect($panel('/app/clients/'.$old->id))->toMatch('~<details class="v2-sb-fold"\s+open~');

    // Ten live projects and one archived: Find a project is there, and filters the archived row too.
    $html = (string) $this->get('/app/clients')->assertOk()->getContent();
    $projects = substr($html, (int) strpos($html, 'class="v2-sb-projects"'));
    expect($projects)->toContain('data-panel-find')
        ->and(substr($projects, (int) strpos($projects, 'data-projects-archived')))->toMatch('~<li x-bind:hidden="find !== \'\' && ! [^"]*old work[^"]*\.includes\(find\.toLowerCase\(\)\)">~')
        // Isolated on the <bdi> only: no dir="auto" on the label.
        ->and($projects)->toContain('<span class="v2-sb-label"><bdi>Old work</bdi></span>')->not->toContain('<span class="v2-sb-label" dir="auto">');
});

it('draws each menu\'s glyphs from its own set on the Library page', function () {
    $html = (string) $this->get('/app/sessions')->assertOk()->getContent();
    $set = fn (string $name): string => (string) preg_replace('~^.*?<div hidden data-v2-menu-icons="'.$name.'">(.*?)</div>.*$~s', '$1', $html);

    // Pin is the row's star in the recording menu's set, the pin in the objects' set; both on one page.
    expect(substr_count($html, 'data-v2-menu-icons="recording"'))->toBe(1)
        ->and(substr_count($html, 'data-v2-menu-icons="object"'))->toBeGreaterThanOrEqual(1)
        ->and($html)->not->toContain('data-v2-menu-icons>')
        ->and($set('recording'))->toContain('data-icon="PinIcon"')->and($set('object'))->toContain('data-icon="PinIcon"')
        ->and($html)->toContain("core.glyph(document, 'recording', name)")->toContain("core.glyph(host, 'object', name)")
        ->not->toContain("document.querySelector('[data-v2-menu-icons]");
    preg_match('~data-v2-menu-icons="recording">.*?<template data-icon="PinIcon">(.*?)</template>~s', $html, $row);
    preg_match('~data-v2-menu-icons="object">.*?<template data-icon="PinIcon">(.*?)</template>~s', $html, $object);
    expect($row[1] ?? '')->not->toBe($object[1] ?? '');
});

it('refreshes the panel after Archive on the project\'s page, and offers no New subfolder in an archived project', function () {
    $acme = archiveConsoleProject($this, 'Acme');

    Livewire::test(ViewClient::class, ['record' => $acme->getKey()])->assertActionVisible('newSubfolder')
        ->callAction('archiveProject')->assertDispatched('refresh-sidebar');
    Livewire::test(ViewClient::class, ['record' => $acme->getKey()])->assertActionHidden('newSubfolder')
        ->callAction('archiveProject')->assertDispatched('refresh-sidebar');
    expect($acme->fresh()->archived_at)->toBeNull();
});

it('says when a new project\'s name is an archived project\'s, and gives the server\'s words in the console\'s language', function () {
    $acme = archiveConsoleProject($this, 'Acme');
    $old = archiveConsoleProject($this, 'Old work');
    app(ProjectTree::class)->archive($old);

    $form = Livewire::test(CreateClient::class)->fillForm(['name' => 'old work'])->call('create')->assertHasFormErrors(['name']);
    expect(collect($form->errors()->get('data.name'))->implode(' '))->toContain('An archived project has this name. Unarchive it or pick another name.');

    app()->setLocale('ur');
    try {
        CreateClient::placed(fn (): Client => throw new ApiError(409, 'project_archived', 'That project is archived. Unarchive it first.'));
        $this->fail('no refusal');
    } catch (ValidationException $e) {
        expect($e->errors()['data.parent_id'][0])->toBe('وہ پروجیکٹ آرکائیو شدہ ہے۔ پہلے اسے آرکائیو سے نکالیں۔');
    } finally {
        app()->setLocale('en');
    }
    expect(__('An archived project has this name. Unarchive it or pick another name.', [], 'ur'))->not->toBe('An archived project has this name. Unarchive it or pick another name.')
        ->and(Client::query()->where('parent_id', $acme->id)->exists())->toBeFalse();
});

it('files a recording under no archived project but the one it is in, last and marked', function () {
    $acme = archiveConsoleProject($this, 'Acme');
    $old = archiveConsoleProject($this, 'Old work');
    $nova = archiveConsoleProject($this, 'Nova');
    $nova->update(['pinned' => true]);
    app(ProjectTree::class)->archive($old);

    expect(ProjectArchive::fileUnderOptions($this->ws, $this->owner->id))->toBe([(string) $nova->id => 'Nova', (string) $acme->id => 'Acme'])
        ->and(ProjectArchive::fileUnderOptions($this->ws, $this->owner->id, (string) $old->id))
        ->toBe([(string) $nova->id => 'Nova', (string) $acme->id => 'Acme', (string) $old->id => 'Old work · Archived'])
        ->and(array_column(ListCaptureSessions::uploaderConfig()['clients'], 'label'))->toBe(['Nova', 'Acme']);
    $menu = Livewire::test(ListCaptureSessions::class)->instance()->menuData();
    expect(array_column($menu['projects'], 'label'))->toBe(['Acme', 'Nova']);
});

it('counts the projects\' recordings once a request, for the projects and the archived ones', function () {
    $acme = archiveConsoleProject($this, 'Acme');
    app(ProjectTree::class)->archive(archiveConsoleProject($this, 'Old work'));
    $counts = 0;
    DB::listen(function ($query) use (&$counts): void {
        if (str_contains($query->sql, 'COUNT(*) as n') && str_contains($query->sql, 'capture_sessions')) {
            $counts++;
        }
    });

    $this->get('/app/clients/'.$acme->id)->assertOk();
    expect($counts)->toBe(1);
});

describe('without the panel', function () {
    beforeEach(function () {
        app(InterfaceFlags::class)->setClassic($this->owner, true);
        $this->actingAs($this->owner->fresh(), 'web');

        $this->acme = archiveConsoleProject($this, 'Acme');
        $this->site = archiveConsoleProject($this, 'Website', $this->acme);
        $this->launch = archiveConsoleProject($this, 'Launch', $this->site);
        $this->nova = archiveConsoleProject($this, 'Nova');
        app(ProjectTree::class)->archive($this->site);

        // Never anyone else's: a teammate's archived project in this workspace, and one in another workspace.
        $mate = Fx::user();
        app(Workspaces::class)->addMember(Workspace::query()->findOrFail($this->ws), $mate, WorkspaceRole::Member);
        $this->theirs = archiveConsoleProject($this, 'Launch plans', owner: $mate->id);
        app(ProjectTree::class)->archive($this->theirs);
        $stranger = Fx::user();
        $this->elsewhere = Client::query()->create(['workspace_id' => $stranger->current_workspace_id, 'user_id' => $stranger->id, 'name' => 'Launch party']);
        app(ProjectTree::class)->archive($this->elsewhere);
    });

    it('has an Archived (N) link on the projects list, with only the person\'s own archived projects counted', function () {
        $html = (string) $this->get('/app/clients')->assertOk()->getContent();
        expect($html)->not->toContain('data-projects-archived>')->toContain('data-projects-archived-link="2"')->toContain('Archived (2)')
            ->toContain(ClientResource::getUrl('index', ['show' => 'archived']));

        app(ProjectTree::class)->unarchive($this->site);
        expect((string) $this->get('/app/clients')->assertOk()->getContent())->not->toContain('data-projects-archived-link');
    });

    it('lists only the person\'s archived projects in the Archived view', function () {
        Livewire::withQueryParams(['show' => 'archived'])->test(ListClients::class)->assertSet('show', 'archived')
            ->assertCanSeeTableRecords([$this->site, $this->launch])
            ->assertCanNotSeeTableRecords([$this->acme, $this->nova])
            ->assertDontSee('Launch plans')->assertDontSee('Launch party');
        $html = (string) $this->get('/app/clients?show=archived')->assertOk()->getContent();
        expect($html)->toContain('Archived projects')->toContain('data-projects-archived-link="back"');
        Livewire::withQueryParams([]);
    });

    it('finds an archived project in a search of every project, marked archived', function () {
        Livewire::test(ListClients::class)->assertCanNotSeeTableRecords([$this->site, $this->launch])
            ->searchTable('Launch')->assertCanSeeTableRecords([$this->launch])->assertCanNotSeeTableRecords([$this->acme, $this->nova])
            ->assertSee('Archived')->assertDontSee('Launch plans')->assertDontSee('Launch party');
    });

    it('unarchives from the Archived view, with its subfolders', function () {
        Livewire::withQueryParams(['show' => 'archived'])->test(ListClients::class)
            ->assertTableActionHasLabel('archiveProject', 'Unarchive', $this->site)
            ->callTableAction('archiveProject', $this->site)->assertNotified('Project unarchived')
            ->assertCanNotSeeTableRecords([$this->site, $this->launch]);
        Livewire::withQueryParams([]);
        expect($this->site->fresh()->archived_at)->toBeNull()->and($this->launch->fresh()->archived_at)->toBeNull()
            ->and($this->theirs->fresh()->archived_at)->not->toBeNull()->and($this->elsewhere->fresh()->archived_at)->not->toBeNull();
    });
});
