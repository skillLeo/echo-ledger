<?php

declare(strict_types=1);

use App\Enums\WorkspaceRole;
use App\Filament\Auth\EditProfile;
use App\Filament\Pages\GetTheApps;
use App\Filament\Resources\CaptureSessions\Pages\ListCaptureSessions;
use App\Filament\Resources\Clients\Pages\ViewClient;
use App\Filament\Support\CommandPalette;
use App\Filament\Support\SettingsContext;
use App\Filament\Support\Shell;
use App\Livewire\Shell\Sidebar;
use App\Mail\EmailCodeMail;
use App\Models\CaptureSession;
use App\Models\Plan;
use App\Models\Workspace;
use App\Services\Workspaces\Workspaces;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Process;
use Livewire\Livewire;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

/*
 * The console's app shell (v1.6, P4.1): the desktop app's sidebar (brand, Find a page, Home · Library · Projects ·
 * Activity · Shared · Upload, then Help & shortcuts · Account · Collapse sidebar), its width, rail and style kept per
 * person, and recordings dropped on a project, the Inbox or Pinned. Every place is the person's own.
 */
beforeEach(function () {
    Filament::setCurrentPanel('app');
});

/** The labels of the sidebar's main navigation, in order. */
function shellNavLabels(string $html): array
{
    $nav = (string) preg_replace('/^.*?<nav class="el-sb-nav"|<\/nav>.*$/s', '', $html);
    preg_match_all('/<a href="[^"]*" class="el-sb-item[^"]*"[^>]*>.*?<span class="el-sb-label">\s*([^<]+?)\s*</s', $nav, $m);

    return $m[1];
}

describe('the sidebar', function () {
    it('lists Home, Library, Projects, Activity, Shared and Upload, then Help, Settings and Collapse at the bottom', function () {
        $this->actingAs(Fx::user(), 'web');
        $html = (string) $this->get('/app')->assertOk()->getContent();

        expect(shellNavLabels($html))->toBe(['Home', 'Library', 'Projects', 'Activity', 'Shared', 'Upload'])
            ->and($html)->toContain('placeholder="Find a page"')
            ->toContain('Help &amp; shortcuts')->toContain('Collapse sidebar')->toContain('<span class="el-sb-label">Settings</span>')
            ->toContain('role="separator"')->toContain('aria-label="Resize the sidebar"');
    });

    it('marks where you are with aria-current and a solid icon', function () {
        $this->actingAs(Fx::user(), 'web');
        $html = (string) $this->get('/app/sessions')->assertOk()->getContent();

        expect($html)->toMatch('/class="el-sb-item el-on"\s+aria-current="page"[^>]*>\s*(?:<!--.*?-->\s*)*<svg class="el-sb-icon"[^>]*fill="currentColor"/s');
        expect(substr_count($html, 'aria-current="page"'))->toBeGreaterThanOrEqual(1);
    });

    it('shows the smart folders with counts and the pinned projects, the person\'s own only', function () {
        $a = Fx::user();
        $b = Fx::user();
        $mine = Fx::client($a, 'Acme Holdings');
        $mine->forceFill(['pinned' => true])->save();
        $theirs = Fx::client($b, 'Rival Pinned Co');
        $theirs->forceFill(['pinned' => true])->save();
        Fx::session($a, null, ['source_app' => 'whatsapp', 'client_id' => $mine->id]);
        Fx::session($b, null, ['source_app' => 'zoom']);

        $this->actingAs($a, 'web');
        $html = (string) $this->get('/app')->assertOk()->getContent();

        expect($html)->toContain('aria-label="Smart folders"')->toContain('>WhatsApp<')->toContain('Acme Holdings')
            ->toContain('data-el-drop="project:'.$mine->id.'"')->toContain('data-el-drop="inbox"')->toContain('data-el-drop="pinned"')
            ->not->toContain('Rival Pinned Co')->not->toContain($theirs->id)->not->toContain('>Zoom<');
    });

    it('lists in Find a page only pages the person may open, and never the admin panel for a customer', function () {
        $this->actingAs(Fx::user(), 'web');
        $customer = collect(Shell::pages())->pluck('label')->all();
        expect($customer)->toContain('Home', 'Library', 'Settings', 'Devices', 'Appearance', 'Plan & usage', 'Privacy & data')->not->toContain('Admin panel');
        expect((string) $this->get('/app')->getContent())->not->toContain('"Admin panel"');

        $this->actingAs(Fx::superAdmin(), 'web');
        expect(collect(Shell::pages())->pluck('label')->all())->toContain('Admin panel');
    });

    it('puts the page whose name begins with the typed letters first, an Urdu name with a Latin first word too', function () {
        $result = Process::path(base_path())->timeout(60)->run(['node', '--test', 'tests/js/shell-find.test.mjs']);
        expect($result->exitCode())->toBe(0, $result->output().$result->errorOutput());
    })->skip(fn (): bool => trim((string) shell_exec('command -v node')) === '', 'Node is not installed here');

    it('gives the small console (a viewer) no Upload, no Projects and no drop targets', function () {
        $owner = Fx::user();
        $viewer = withoutWorkspace(Fx::user());
        app(Workspaces::class)->addMember(Workspace::query()->findOrFail($owner->current_workspace_id), $viewer, WorkspaceRole::Viewer);

        $this->actingAs($viewer->fresh(), 'web');
        $html = (string) $this->get('/app/sessions')->assertOk()->getContent();

        expect(shellNavLabels($html))->not->toContain('Upload')->not->toContain('Projects')
            ->and($html)->not->toContain('data-el-drop=');
    });
});

describe('the person\'s choices', function () {
    it('keeps the width (200–320), the rail, the open groups and the style, and refuses anything else', function () {
        $user = Fx::user();
        $this->actingAs($user, 'web');

        Livewire::test(Sidebar::class)
            ->call('rememberShell', 'width', 280)->assertReturned(true)
            ->call('rememberShell', 'collapsed', true)->assertReturned(true)
            ->call('rememberShell', 'open', ['library', 'nope'])->assertReturned(true)
            ->call('rememberShell', 'style', 'dark')->assertReturned(true)
            ->call('rememberShell', 'style', 'neon')->assertReturned(false)
            ->call('rememberShell', 'is_super_admin', true)->assertReturned(false);

        $prefs = Shell::preferences($user->fresh());
        expect($prefs)->toMatchArray(['width' => 280, 'collapsed' => true, 'open' => ['library'], 'style' => 'dark'])
            ->and($user->fresh()->is_super_admin)->toBeFalse();

        Livewire::test(Sidebar::class)->call('rememberShell', 'width', 9000);
        expect(Shell::preferences($user->fresh())['width'])->toBe(Shell::WIDTH_MAX);
        Livewire::test(Sidebar::class)->call('rememberShell', 'width', 10);
        expect(Shell::preferences($user->fresh())['width'])->toBe(Shell::WIDTH_MIN);
    });

    it('starts every page with the person\'s width, rail and style, and never another person\'s', function () {
        $a = Fx::user();
        $b = Fx::user();
        Shell::remember($a, 'width', 300);
        Shell::remember($a, 'collapsed', true);
        Shell::remember($a, 'style', 'soft');

        $this->actingAs($a->fresh(), 'web');
        $html = (string) $this->get('/app')->assertOk()->getContent();
        expect($html)->toContain('--sidebar-width: 300px')->toContain('--sidebar-collapsed-width: 64px')
            ->toContain("localStorage.setItem('filament:sidebar:desktop_open', 'false')")->toContain('data-style="soft"');

        $this->actingAs($b, 'web');
        $html = (string) $this->get('/app')->assertOk()->getContent();
        expect($html)->toContain('--sidebar-width: 240px')->toContain("localStorage.setItem('filament:sidebar:desktop_open', 'true')")
            ->toContain('data-style="light"');
    });

    it('keeps a guest out of the sidebar\'s choices', function () {
        Livewire::test(Sidebar::class)->call('rememberShell', 'width', 280)->assertForbidden();
    });
});

describe('recordings dropped on a place', function () {
    it('moves them to a project, to the Inbox, or pins them', function () {
        $a = Fx::user();
        $project = Fx::client($a, 'Acme Holdings');
        $one = Fx::session($a);
        $two = Fx::session($a, null, ['client_id' => $project->id]);
        $this->actingAs($a, 'web');

        Livewire::test(Sidebar::class)->call('dropRecordings', 'project:'.$project->id, [$one->id])->assertOk()->assertDispatched('el-library-changed');
        expect($one->fresh()->client_id)->toBe($project->id);

        Livewire::test(Sidebar::class)->call('dropRecordings', 'inbox', [$two->id]);
        expect($two->fresh()->client_id)->toBeNull();

        Livewire::test(Sidebar::class)->call('dropRecordings', 'pinned', [$one->id, $two->id]);
        expect($one->fresh()->pinned)->toBeTrue()->and($two->fresh()->pinned)->toBeTrue();
    });

    it('answers 404 when user B drops user A\'s recording, or onto user A\'s project', function () {
        $a = Fx::user();
        $b = Fx::user();
        $aProject = Fx::client($a, 'Acme Holdings');
        $aRecording = Fx::session($a);
        $bRecording = Fx::session($b);
        $this->actingAs($b, 'web');

        Livewire::test(Sidebar::class)->call('dropRecordings', 'pinned', [$aRecording->id])->assertNotFound();
        Livewire::test(Sidebar::class)->call('dropRecordings', 'project:'.$aProject->id, [$bRecording->id])->assertNotFound();
        Livewire::test(Sidebar::class)->call('dropRecordings', 'somewhere', [$bRecording->id])->assertNotFound();

        expect($aRecording->fresh()->pinned)->toBeFalse()->and($bRecording->fresh()->client_id)->toBeNull();
    });

    it('lets a viewer move nothing (403)', function () {
        $owner = Fx::user();
        $viewer = withoutWorkspace(Fx::user());
        app(Workspaces::class)->addMember(Workspace::query()->findOrFail($owner->current_workspace_id), $viewer, WorkspaceRole::Viewer);
        $session = CaptureSession::factory()->create(['user_id' => $viewer->id, 'workspace_id' => $owner->current_workspace_id]);
        $this->actingAs($viewer->fresh(), 'web');

        Livewire::test(Sidebar::class)->call('dropRecordings', 'pinned', [$session->id])->assertForbidden();
        expect($session->fresh()->pinned)->toBeFalse();
    });
});

describe('the nested column (P4.2)', function () {
    it('lists the Library\'s places with their counts and the person\'s projects beside the list', function () {
        $a = Fx::user();
        $b = Fx::user();
        $project = Fx::client($a, 'Acme Holdings');
        Fx::client($b, 'Rival Column Co');
        Fx::session($a, null, ['source_app' => 'whatsapp', 'client_id' => $project->id]);
        Fx::session($a, null, ['source_app' => 'voice_note']);
        $this->actingAs($a, 'web');

        $html = Livewire::test(ListCaptureSessions::class)->html();
        expect($html)->toContain('class="el-col"')->toContain('wire:click="openPlace(\'waiting\')"')->toContain('wire:click="openPlace(\'folder:whatsapp\')"')
            ->toContain('Acme Holdings')->toContain('New project')->toContain('data-el-drop="project:'.$project->id.'"')
            ->not->toContain('Rival Column Co');
    });

    it('opens a place: a view, a smart folder or every recording, and ignores anything else', function () {
        $a = Fx::user();
        $this->actingAs($a, 'web');

        Livewire::test(ListCaptureSessions::class)
            ->call('openPlace', 'waiting')->assertSet('activeTab', 'waiting')->assertSet('folder', null)->assertDispatched('el-place', place: 'waiting')
            ->call('openPlace', 'folder:zoom')->assertSet('folder', 'zoom')->assertSet('activeTab', 'all')
            ->call('openPlace', 'folder:../../etc')->assertSet('folder', 'zoom')
            ->call('openPlace', 'all')->assertSet('folder', null)->assertSet('activeTab', 'all');
    });

    it('moves a recording dropped on a project in the column, and answers 404 for user A\'s recording or project', function () {
        $a = Fx::user();
        $b = Fx::user();
        $aProject = Fx::client($a, 'Acme Holdings');
        $bProject = Fx::client($b, 'B Project');
        $aRecording = Fx::session($a);
        $bRecording = Fx::session($b);

        $this->actingAs($b, 'web');
        Livewire::test(ListCaptureSessions::class)->call('dropRecordings', 'project:'.$bProject->id, [$bRecording->id])->assertOk();
        expect($bRecording->fresh()->client_id)->toBe($bProject->id);

        Livewire::test(ListCaptureSessions::class)->call('dropRecordings', 'project:'.$bProject->id, [$aRecording->id])->assertNotFound();
        Livewire::test(ListCaptureSessions::class)->call('dropRecordings', 'project:'.$aProject->id, [$bRecording->id])->assertNotFound();
        Livewire::test(ViewClient::class, ['record' => $bProject->id])->call('dropRecordings', 'project:'.$aProject->id, [$bRecording->id])->assertNotFound();
        expect($aRecording->fresh()->client_id)->toBeNull()->and($bRecording->fresh()->client_id)->toBe($bProject->id);
    });

    it('puts the person\'s projects beside a project page, the open one marked, and no one else\'s', function () {
        $a = Fx::user();
        $b = Fx::user();
        $one = Fx::client($a, 'Acme Holdings');
        Fx::client($a, 'Nova Clinics');
        Fx::client($b, 'Rival Column Co');
        $this->actingAs($a, 'web');

        $html = Livewire::test(ViewClient::class, ['record' => $one->id])->html();
        expect($html)->toContain('class="el-col"')->toContain('Nova Clinics')->not->toContain('Rival Column Co')
            ->toMatch('/class="el-col-item el-col-project el-on"\s+aria-current="page"[^>]*title="Acme Holdings"/');
    });

    it('makes the rows draggable, except in the read-only console', function () {
        $a = Fx::user();
        Fx::session($a, null, ['title' => 'Drag me']);
        $this->actingAs($a, 'web');

        expect(Livewire::test(ListCaptureSessions::class)->html())->toMatch('/class="el-row" data-recording="[0-9A-Za-z]{26}"\s+draggable="true"/');
    });
});

describe('the top bar (P4.3)', function () {
    it('has the workspace with your role, search and commands, +, the bell, help and the avatar menu', function () {
        $this->actingAs(Fx::user(), 'web');
        $html = (string) $this->get('/app')->assertOk()->getContent();

        expect($html)->toContain('el-tb-workspace-name')->toContain('>Owner<')
            ->toContain('placeholder="Search"')
            ->toContain('aria-label="Create"')->toContain('data-create="upload"')->toContain('data-create="project"')->toContain('data-create="request"')
            ->toContain('fi-topbar-database-notifications-btn')->toContain('aria-label="Help &amp; shortcuts"')
            ->toContain('el-um-head')->toContain('Upgrade')->toContain('Settings')->toContain('Sign out')
            ->not->toContain('Admin panel');
    });

    it('gives staff the admin panel in the avatar menu, and the admin panel a way back', function () {
        $this->actingAs(Fx::superAdmin(), 'web');
        expect((string) $this->get('/app')->getContent())->toContain('Admin panel');
        Filament::setCurrentPanel('admin');
        $admin = (string) $this->get('/admin')->assertOk()->getContent();
        expect($admin)->toContain('Back to the app')->toContain('el-tb-admin-label')->not->toContain('el-tb-workspace-btn')->not->toContain('aria-label="Create"');
    });

    it('offers the read-only console no + menu', function () {
        $owner = Fx::user();
        $viewer = withoutWorkspace(Fx::user());
        app(Workspaces::class)->addMember(Workspace::query()->findOrFail($owner->current_workspace_id), $viewer, WorkspaceRole::Viewer);
        $this->actingAs($viewer->fresh(), 'web');

        expect((string) $this->get('/app/sessions')->assertOk()->getContent())->not->toContain('aria-label="Create"');
    });

    it('answers commands in Ctrl/⌘+K: Record now (the apps\' page without a device), Upload, New project, Invite', function () {
        $owner = Fx::user();
        $this->actingAs($owner, 'web');
        $palette = app(CommandPalette::class);

        $record = $palette->getResults('record')->getCategories()['Commands'][0];
        $title = fn ($result): string => strip_tags((string) (is_string($result->title) ? $result->title : $result->title->toHtml()));
        expect($title($record))->toStartWith('Record now ·')->and($record->url)->toBe(GetTheApps::getUrl(panel: 'app'));
        expect($title($palette->getResults('upload')->getCategories()['Commands'][0]))->toStartWith('Upload ·')
            ->and($title($palette->getResults('new project')->getCategories()['Commands'][0]))->toStartWith('New project ·')
            ->and(collect($palette->getResults('devices')->getCategories()['Go to'])->pluck('title')->all())->toContain('Devices')
            ->and(collect($palette->getResults('appearance')->getCategories()['Settings'])->map(fn ($r) => strip_tags((string) $r->title))->implode('|'))->toContain('Appearance');

        Fx::device($owner);
        expect(app(CommandPalette::class)->getResults('record')->getCategories()['Commands'][0]->url)->toContain('/app/upload?record=1');
    });

    it('offers a viewer no command that changes anything', function () {
        $owner = Fx::user();
        $viewer = withoutWorkspace(Fx::user());
        app(Workspaces::class)->addMember(Workspace::query()->findOrFail($owner->current_workspace_id), $viewer, WorkspaceRole::Viewer);
        $this->actingAs($viewer->fresh(), 'web');

        expect(CommandPalette::actions())->toBe([]);
    });

    it('shows Record a voice note on the Upload page, for a phone\'s own recorder', function () {
        $this->actingAs(Fx::user(), 'web');

        expect((string) $this->get('/app/upload?record=1')->assertOk()->getContent())
            ->toContain('data-record-here')->toContain('el-record-asked')->toContain('Record a voice note')->toContain('accept="audio/*" capture');
    });
});

describe('the page pattern (P4.4)', function () {
    it('puts the section above the title and a one-line subtitle, on the first load and after an update', function () {
        $a = Fx::user();
        Fx::session($a);
        $this->actingAs($a, 'web');

        $html = (string) $this->get('/app/sessions')->assertOk()->getContent();
        expect($html)->toContain('<nav class="el-crumbs" aria-label="Breadcrumbs">')->toContain('aria-current="page">Library</span>')
            ->toContain('1 recording from your phone, your computer and the web.');
        expect(Livewire::test(ListCaptureSessions::class)->call('openPlace', 'pinned')->html())->toContain('el-subtitle');

        $shared = (string) $this->get('/app/shared-with-me')->assertOk()->getContent();
        expect($shared)->toMatch('/class="el-crumbs-link">Shared<\/a>.*aria-current="page">With me</s');
    });

    it('switches the Library between List and Table, keeps the choice per person, and refuses anything else', function () {
        $a = Fx::user();
        $b = Fx::user();
        Fx::session($a, null, ['title' => 'Budget review']);
        $this->actingAs($a, 'web');

        $html = Livewire::test(ListCaptureSessions::class)->call('setLibraryLayout', 'table')->assertSet('libraryLayout', 'table')->html();
        expect($html)->toContain('el-library-table')->toContain('fi-ta-col-manager-dropdown')->toContain('Budget review');
        expect(Shell::preferences($a->fresh())['layout'])->toBe('table');
        Livewire::test(ListCaptureSessions::class)->assertSet('libraryLayout', 'table')->call('setLibraryLayout', 'grid')->assertSet('libraryLayout', 'table');

        $this->actingAs($b, 'web');
        Livewire::test(ListCaptureSessions::class)->assertSet('libraryLayout', 'list');
    });

    it('sends to WhatsApp from the drawer only the person\'s own recording (404 for user A\'s)', function () {
        $a = Fx::user();
        $b = Fx::user();
        $theirs = Fx::session($a, null, ['title' => 'A private call']);
        $this->actingAs($b, 'web');

        Livewire::test(ListCaptureSessions::class)->set('selected', $theirs->id)->call('mountAction', 'drawerWhatsapp')->assertNotFound();
    });

    it('copies the whole transcript from the drawer, the person\'s own only', function () {
        $a = Fx::user();
        $session = Fx::session($a, null, ['title' => 'Budget review']);
        Fx::transcript($session, 'The budget is final for the quarter.');
        $this->actingAs($a, 'web');

        $html = Livewire::test(ListCaptureSessions::class)->call('selectRecording', $session->id)->html();
        expect($html)->toContain('Copy text')->toContain('The budget is final for the quarter.');
    });

    it('counts the project\'s recordings, files and rules on its tabs', function () {
        $a = Fx::user();
        $project = Fx::client($a, 'Acme Holdings');
        Fx::session($a, null, ['client_id' => $project->id]);
        Fx::session($a, null, ['client_id' => $project->id]);
        $this->actingAs($a, 'web');

        expect(Livewire::test(ViewClient::class, ['record' => $project->id])->html())->toMatch('/Recordings(?:<!--.*?-->)*<span class="el-tab-count" aria-label=", 2">2<\/span>/s');
    });

    it('has the Library\'s keys, J and K, Enter, X and Esc, never while typing', function () {
        $this->actingAs(Fx::user(), 'web');
        $html = (string) $this->get('/app/sessions')->assertOk()->getContent();

        expect($html)->toContain("key === 'j' || key === 'k'")->toContain("key === 'x'")->toContain('window.elTyping(e.target)')->toContain('el-kb-row');
    });
});

describe('Settings (v1.7, the account page before)', function () {
    it('has the sections and their pages instead of tabs', function () {
        $this->actingAs(Fx::user(), 'web');
        $html = (string) $this->get('/app/settings')->assertOk()->getContent();

        expect($html)->not->toContain('fi-tabs-item-label')->toContain('<h1 class="el-set-h1">Settings</h1>')
            ->toContain('data-nav="profile"')->toContain('data-nav="security"')->toContain('data-nav="devices"')->toContain('data-nav="notifications"')
            ->toContain('data-nav="appearance"')->toContain('data-nav="plan"')->toContain('data-nav="privacy"');
        expect((string) $this->get('/app/settings/privacy')->assertOk()->getContent())->toContain('Support access')->toContain('Export my data');
    });

    it('shows the Transcription key page on the Free plan only (or while a key is saved)', function () {
        // Free as it was before the launch's values: the plan that needs the person's own key.
        freeOnOwnKey();
        $user = Fx::user();
        $this->actingAs($user, 'web');
        expect((string) $this->get('/app/settings')->getContent())->not->toContain('data-nav="transcription-key"');

        Workspace::query()->whereKey($user->current_workspace_id)->update(['plan_id' => Plan::free()->id]);
        SettingsContext::forget();
        expect((string) $this->get('/app/settings')->getContent())->toContain('data-nav="transcription-key"');
    });

    it('saves a preference at once, refuses anything else, and leaves other people\'s alone', function () {
        $a = Fx::user();
        $b = Fx::user();
        $this->actingAs($a, 'web');

        Livewire::test(EditProfile::class, ['subpage' => 'appearance'])->call('setPreference', 'clock', '24h')->assertReturned(true)
            ->call('setPreference', 'density', 'compact')->call('setPreference', 'language', 'ur')
            ->call('setPreference', 'is_super_admin', '1')->assertReturned(false)->call('setPreference', 'style', 'purple');
        $prefs = Shell::preferences($a->fresh());
        expect($prefs)->toMatchArray(['clock' => '24h', 'density' => 'compact', 'language' => 'ur', 'style' => 'light'])
            ->and($a->fresh()->is_super_admin)->toBeFalse()
            ->and(Shell::preferences($b->fresh())['clock'])->toBe('12h');
        expect(Shell::timeFormat())->toBe('H:i');
    });

    it('lets an account made with a code set its first password, and asks for the current one when there is one', function () {
        $codeOnly = Fx::user();
        $codeOnly->forceFill(['has_password' => false])->save();
        $this->actingAs($codeOnly->fresh(), 'web');
        // Since QA-H03 with the code emailed as the dialog opens (Accounts/WebAccountProofTest).
        Mail::fake();
        $page = Livewire::test(EditProfile::class, ['subpage' => 'security'])->mountAction('changePassword');
        $code = '';
        Mail::assertQueued(EmailCodeMail::class, function (EmailCodeMail $mail) use (&$code): bool {
            $code = $mail->code;

            return true;
        });
        $page->setActionData(['password' => 'a-first-long-password-1', 'passwordConfirmation' => 'a-first-long-password-1', 'proof' => $code])
            ->callMountedAction()->assertHasNoActionErrors();
        expect(Hash::check('a-first-long-password-1', (string) $codeOnly->fresh()->password))->toBeTrue()->and($codeOnly->fresh()->has_password)->toBeTrue();

        Livewire::test(EditProfile::class, ['subpage' => 'security'])
            ->callAction('changePassword', ['password' => 'another-long-password-2', 'passwordConfirmation' => 'another-long-password-2'])
            ->assertHasActionErrors(['currentPassword' => 'required']);
    });
});

describe('the phone\'s bottom tabs (P4.6)', function () {
    /** The labels of the bottom tabs. */
    function bottomTabs(string $html): array
    {
        preg_match('/<nav class="el-bottom-nav".*?<\/nav>/s', $html, $nav);
        preg_match_all('/<\/span>\s*([A-Z][a-z]+)\s*(?:<|$)/', $nav[0] ?? '', $m);

        return $m[1];
    }

    it('are Home, Library, Record, Activity and More, Record opening the phone\'s recorder on the Upload page', function () {
        $this->actingAs(Fx::user(), 'web');
        $html = (string) $this->get('/app')->assertOk()->getContent();

        expect(bottomTabs($html))->toBe(['Home', 'Library', 'Record', 'Activity', 'More'])
            ->and($html)->toContain('href="'.e(url('/app/upload?record=1')).'"');
    });

    it('are Home, Library, Shared and More in the small console, with nothing that records or uploads', function () {
        $owner = Fx::user();
        $viewer = withoutWorkspace(Fx::user());
        app(Workspaces::class)->addMember(Workspace::query()->findOrFail($owner->current_workspace_id), $viewer, WorkspaceRole::Viewer);
        $this->actingAs($viewer->fresh(), 'web');

        expect(bottomTabs((string) $this->get('/app/sessions')->assertOk()->getContent()))->toBe(['Home', 'Library', 'Shared', 'More']);
        $this->get('/app/upload?record=1')->assertForbidden();
    });
});
