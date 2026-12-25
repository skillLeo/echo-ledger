<?php

declare(strict_types=1);

use App\Enums\WorkspaceRole;
use App\Filament\Admin\Pages\Plans;
use App\Filament\Admin\Pages\ServerUsage;
use App\Filament\Admin\Pages\Settings;
use App\Filament\Auth\EditProfile;
use App\Filament\Pages\Activity;
use App\Filament\Pages\RecentlyDeleted;
use App\Filament\Pages\RequestLinksPage;
use App\Filament\Pages\Search;
use App\Filament\Pages\Security;
use App\Filament\Pages\SentByMe;
use App\Filament\Pages\SharedWithMe;
use App\Filament\Pages\Shares;
use App\Filament\Pages\Upload;
use App\Filament\Pages\Usage;
use App\Filament\Pages\WorkspaceSettings;
use App\Filament\Resources\CaptureSessions\CaptureSessionResource;
use App\Filament\Resources\CaptureSessions\Pages\ListCaptureSessions;
use App\Filament\Resources\CaptureSessions\Pages\ViewCaptureSession;
use App\Filament\Resources\Clients\ClientResource;
use App\Filament\Resources\Devices\DeviceResource;
use App\Filament\Support\CommandPalette;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Accounts\WebProof;
use App\Services\InterfaceFlags;
use App\Services\SettingsRepository;
use App\Services\Workspaces\ConsoleAccess;
use App\Services\Workspaces\Workspaces;
use Filament\Actions\DeleteAction;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Livewire\Livewire;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

/*
| Console access (since v1.5): the super admin every page, owners and admins their workspace's, members and viewers a
| small read-only console (their library, Shared with me and, in the new frame, Sent to people, profile and devices,
| the Workspace page, a member's usage) while Settings → "Members can use the console" is on, else a page that points
| to the apps. Each page is checked in classic and in the new frame.
*/

beforeEach(function () {
    Fx::fakeRecordingsDisk();
    Filament::setCurrentPanel('app');
});
afterEach(fn () => Fx::cleanupDisks());

/** @return array{ws: Workspace, owner: User, admin: User, member: User, viewer: User} */
function consoleTeam(): array
{
    $owner = Fx::user();
    $ws = Workspace::query()->findOrFail($owner->current_workspace_id);
    $people = ['ws' => $ws, 'owner' => $owner];
    foreach ([WorkspaceRole::Admin, WorkspaceRole::Member, WorkspaceRole::Viewer] as $role) {
        $person = withoutWorkspace(Fx::user());
        app(Workspaces::class)->addMember($ws, $person, $role);
        $people[$role->value] = $person->fresh();
    }

    return $people;
}

/** The pages of the whole console, with whether a small-console member and viewer may open them. */
const SMALL_CONSOLE = [
    // url resolver => [member, viewer]
    'library' => [true, true],
    'shared' => [true, true],
    'sent' => [true, true],
    'workspace' => [true, true],
    'usage' => [true, false],
    'profile' => [true, true],
    'projects' => [false, false],
    'devices' => [false, false],
    'upload' => [false, false],
    'search' => [false, false],
    'activity' => [false, false],
    'shares' => [false, false],
    'requests' => [false, false],
    'deleted' => [false, false],
    'security' => [false, false],
    'settings' => [false, false],
    'plans' => [false, false],
    'server-usage' => [false, false],
];

function consoleUrl(string $page): string
{
    return match ($page) {
        'library' => CaptureSessionResource::getUrl('index', panel: 'app'),
        'shared' => SharedWithMe::getUrl(panel: 'app'),
        'sent' => SentByMe::getUrl(panel: 'app'),
        'workspace' => WorkspaceSettings::getUrl(panel: 'app'),
        'usage' => Usage::getUrl(panel: 'app'),
        'profile' => (string) Filament::getPanel('app')->getProfileUrl(),
        'projects' => ClientResource::getUrl('index', panel: 'app'),
        'devices' => DeviceResource::getUrl('index', panel: 'app'),
        'upload' => Upload::getUrl(panel: 'app'),
        'search' => Search::getUrl(panel: 'app'),
        'activity' => Activity::getUrl(panel: 'app'),
        'shares' => Shares::getUrl(panel: 'app'),
        'requests' => RequestLinksPage::getUrl(panel: 'app'),
        'deleted' => RecentlyDeleted::getUrl(panel: 'app'),
        'security' => Security::getUrl(panel: 'app'),
        'settings' => Settings::getUrl(panel: 'admin'),
        'plans' => Plans::getUrl(panel: 'admin'),
        'server-usage' => ServerUsage::getUrl(panel: 'admin'),
    };
}

/** Pages only the new frame has (Sent to people is reached from Shared's tabs, UX-05): classic answers 403. */
const NEW_FRAME_ONLY = ['sent'];

/** The new frame (every ui_v2 switch) on or off for everyone. */
function consoleFrame(bool $on): void
{
    foreach (InterfaceFlags::UI_V2 as $flag) {
        app(InterfaceFlags::class)->set($flag, $on, 0, [], [], $on ? 'everyone' : 'off');
    }
}

/** Whether [$page] opens for someone the matrix lets in ([$allowed]), in the new frame or in classic. */
function consoleOpens(string $page, bool $allowed, bool $frame): bool
{
    return $allowed && ($frame || ! in_array($page, NEW_FRAME_ONLY, true));
}

it('opens the small console to members and viewers, and nothing else of it', function () {
    $t = consoleTeam();
    $failures = [];
    foreach ([false, true] as $frame) {
        consoleFrame($frame);
        foreach (['member' => 0, 'viewer' => 1] as $who => $column) {
            $this->actingAs($t[$who], 'web');
            foreach (SMALL_CONSOLE as $page => $allowed) {
                $status = $this->get(consoleUrl($page))->status();
                if (($status === 200) !== consoleOpens($page, $allowed[$column], $frame)) {
                    $failures[] = ($frame ? 'new frame' : 'classic')." {$who} {$page}: {$status}";
                }
            }
        }
    }

    expect($failures)->toBe([]);
});

it('gives owners and admins their workspace\'s pages, and the server pages only to the super admin', function () {
    $t = consoleTeam();
    $serverPages = ['settings', 'plans', 'server-usage'];
    $staff = Fx::superAdmin();
    foreach ([false, true] as $frame) {
        consoleFrame($frame);
        $console = $frame ? 'new frame' : 'classic';
        foreach (['owner', 'admin'] as $who) {
            $this->actingAs($t[$who], 'web');
            foreach (array_keys(SMALL_CONSOLE) as $page) {
                $opens = ! in_array($page, $serverPages, true) && consoleOpens($page, true, $frame);
                expect($this->get(consoleUrl($page))->status())->toBe($opens ? 200 : 403, "{$console} {$who} {$page}");
            }
        }
        $this->actingAs($staff, 'web');
        foreach (array_keys(SMALL_CONSOLE) as $page) {
            expect($this->get(consoleUrl($page))->status())->toBe(consoleOpens($page, true, $frame) ? 200 : 403, "{$console} super admin {$page}");
        }
    }
});

it('lets a member open and play their recording, and change nothing of it in the console', function () {
    $t = consoleTeam();
    $session = Fx::session($t['member'], Fx::device($t['member']), ['title' => 'Member call', 'workspace_id' => $t['ws']->id]);
    $recording = Fx::readyRecording($session, 'member audio');
    $this->actingAs($t['member'], 'web');

    $this->get(CaptureSessionResource::getUrl('view', ['record' => $session]))->assertOk()->assertSee('Member call');
    $this->get(route('admin.recordings.stream', $recording))->assertOk();
    Livewire::test(ListCaptureSessions::class)
        ->assertCanSeeTableRecords([$session])
        ->assertActionDoesNotExist(TestAction::make(DeleteAction::class)->table($session))
        ->assertActionDoesNotExist('upload');
    $page = Livewire::test(ViewCaptureSession::class, ['record' => $session->id]);
    $page->call('togglePin')->assertForbidden();
    $page = Livewire::test(ViewCaptureSession::class, ['record' => $session->id]);
    $page->call('saveSegment', 0, 'hijacked')->assertForbidden();
    expect($session->fresh()->pinned)->toBeFalse();
    // No console upload either.
    $this->postJson(route('admin.uploads.store'), ['name' => 'x.wav', 'size' => 4096, 'sha256' => str_repeat('a', 64)])->assertForbidden();
});

it('sends members and viewers with an empty library to a page they can open to sign in a device', function () {
    $t = consoleTeam();
    foreach ([false, true] as $frame) {
        consoleFrame($frame);
        foreach (['member', 'viewer', 'owner'] as $who) {
            $this->actingAs($t[$who], 'web');
            $expected = $who === 'owner' ? DeviceResource::getUrl('index', panel: 'app') : EditProfile::settingsUrl('devices', 'devices.pair');
            Livewire::test(ListCaptureSessions::class)
                ->assertActionVisible(TestAction::make('pairDevice')->table())
                ->assertActionHasUrl(TestAction::make('pairDevice')->table(), $expected);
            expect($this->get($expected)->status())->toBe(200, ($frame ? 'new frame ' : 'classic ').$who);
        }
    }
});

it('keeps editing in the console for owners and admins', function () {
    $t = consoleTeam();
    $session = Fx::session($t['admin'], Fx::device($t['admin']), ['title' => 'Admin call', 'workspace_id' => $t['ws']->id]);
    $this->actingAs($t['admin'], 'web');

    Livewire::test(ListCaptureSessions::class)->assertActionVisible(TestAction::make(DeleteAction::class)->table($session));
    Livewire::test(ViewCaptureSession::class, ['record' => $session->id])->call('togglePin');
    expect($session->fresh()->pinned)->toBeTrue();
});

it('points members and viewers to the apps when Settings closes the console to them', function () {
    $t = consoleTeam();
    app(SettingsRepository::class)->set(ConsoleAccess::SETTING, false);
    $session = Fx::session($t['member'], null, ['workspace_id' => $t['ws']->id]);
    $recording = Fx::readyRecording($session, 'member audio');

    foreach (['member', 'viewer'] as $who) {
        $this->actingAs($t[$who], 'web');
        $this->get('/app')->assertOk()->assertSee('Use the EchoLedger apps')->assertSee(route('downloads'));
        foreach (array_keys(SMALL_CONSOLE) as $page) {
            expect($this->get(consoleUrl($page))->status())->toBe($page === 'profile' ? 200 : 403, "{$who} {$page}");
        }
    }
    $this->actingAs($t['member'], 'web');
    $this->get(route('admin.recordings.stream', $recording))->assertForbidden();

    // Owners and admins keep the console.
    $this->actingAs($t['admin'], 'web');
    $this->get('/app')->assertOk()->assertDontSee('Use the EchoLedger apps');
    $this->get(ClientResource::getUrl('index'))->assertOk();
});

it('has the switch on Settings, on by default', function () {
    expect(app(ConsoleAccess::class)->membersMayUse())->toBeTrue();
    $this->actingAs(Fx::superAdmin(), 'web');
    WebProof::remember(); // Settings asks Confirm it's you (Admin/AdminChangesProofTest)

    Livewire::test(Settings::class)->set('activeTab', 'privacy')->assertSee('Members can use the console')
        ->set('data.console_members', false)->call('save');

    expect(app(SettingsRepository::class)->get(ConsoleAccess::SETTING))->toBeFalse();
});

it('offers members only the pages they may open in the command palette and the bottom bar', function () {
    $t = consoleTeam();
    $this->actingAs($t['member'], 'web');

    $titles = collect(app(CommandPalette::class)->getResults('s')?->getCategories()->get('Go to'))->map(fn ($r) => $r->title)->all();
    expect($titles)->not->toContain('Settings', 'Projects', 'Devices', 'Search recordings');
    $html = (string) $this->get(CaptureSessionResource::getUrl('index'))->getContent();
    expect($html)->toContain('el-bottom-nav')->not->toContain(Upload::getUrl());
});
